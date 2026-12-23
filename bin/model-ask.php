<?php

declare(strict_types=1);

require __DIR__ . '/../src/ContextPack.php';

use LaravelLsp\ContextPack;

/**
 * Best of both: db-modeler generates the model from the real database schema,
 * then the local model adds the requested logic on top of that exact file,
 * and the answer is validated before it is printed (optionally written).
 *
 * Usage: php bin/model-ask.php <laravel-project> <table> "<request>" [-w]
 */
$project = rtrim(realpath($argv[1] ?? getcwd()) ?: (string) ($argv[1] ?? getcwd()), '/');
$table = (string) ($argv[2] ?? '');
$request = (string) ($argv[3] ?? '');
$write = in_array('-w', $argv, true);
if ($project === '' || $table === '' || $request === '' || !is_file($project . '/artisan')) {
    fwrite(STDERR, "usage: php bin/model-ask.php <laravel-project> <table> \"<request>\" [-w]\n");
    exit(1);
}

$findModeler = static function (): ?string {
    $env = getenv('LARAVEL_LSP_DB_MODELER');
    $candidates = [];
    if (is_string($env) && $env !== '') {
        $candidates[] = $env;
    }
    $candidates[] = dirname(__DIR__, 2) . '/db-modeler/bin/modeler.php';
    $home = getenv('HOME');
    if (is_string($home) && $home !== '') {
        $candidates[] = $home . '/.local/share/db-modeler/bin/modeler.php';
    }
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
};
$modeler = $findModeler();
if ($modeler === null) {
    fwrite(STDERR, "db-modeler not found (set LARAVEL_LSP_DB_MODELER)\n");
    exit(1);
}

/* 1. Deterministic model from the database. */
$tmp = sys_get_temp_dir() . '/laravel-lsp-model-ask-' . getmypid();
exec('rm -rf ' . escapeshellarg($tmp));
exec('mkdir -p ' . escapeshellarg($tmp));
$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($modeler) . ' '
    . escapeshellarg($project) . ' -o ' . escapeshellarg($tmp) . ' --only=' . escapeshellarg($table) . ' 2>&1';
$output = [];
$code = 0;
exec($command, $output, $code);
$modelFiles = glob($tmp . '/models/*.php') ?: [];
if ($code !== 0 || $modelFiles === []) {
    fwrite(STDERR, "db-modeler produced no model for {$table}:\n" . implode("\n", $output) . "\n");
    exit(1);
}
$modelFile = $modelFiles[0];
$modelClass = basename($modelFile, '.php');
$modelCode = (string) file_get_contents($modelFile);
fwrite(STDERR, "db-modeler: {$modelClass} from table {$table}\n");

/* 2. Retrieval context. */
$pack = new ContextPack($project);
$context = $pack->pack($request . ' ' . $table, 4);

/* 3. Local model adds the requested logic to the exact generated file. */
$system = 'You are a Laravel 13 and PHP expert. The given model was generated from the real database schema and is already in Laravel 13 style. '
    . 'Keep its style (#[Guarded] attribute, casts() method, $table) and every column. '
    . 'Add the requested logic with typed signatures (Builder $query): Builder and '
    . 'import Illuminate\\Database\\Eloquent\\Builder; when used. '
    . 'Never add #[Hidden] or other attributes the user did not ask for. Never invent columns. '
    . 'Return the complete file.';
$user = "Model generated from the database:\n```php\n{$modelCode}\n```\n"
    . ($context !== '' ? "\nContext from this machine:\n{$context}\n" : '')
    . "\nRequest: {$request}\nReturn the complete model file.";

$ask = static function (string $prompt) use ($system): ?array {
    $url = getenv('LARAVEL_LSP_MODEL_URL') ?: 'http://127.0.0.1:8080';
    $ch = curl_init(rtrim($url, '/') . '/v1/chat/completions');
    if ($ch === false) {
        return null;
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 300,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => 'local',
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $prompt],
            ],
            'max_tokens' => (int) (getenv('RAG_MAX_TOKENS') ?: 512),
            'temperature' => 0.2,
        ]),
    ]);
    $started = microtime(true);
    $response = curl_exec($ch);
    curl_close($ch);
    $decoded = is_string($response) ? json_decode($response, true) : null;
    $content = $decoded['choices'][0]['message']['content'] ?? null;
    if (!is_string($content)) {
        return null;
    }

    return ['content' => $content, 'seconds' => round(microtime(true) - $started, 1)];
};

/* 4. Validation. */
$validate = static function (string $answer, string $modelClass, string $modelCode): array {
    $problems = [];
    if (substr_count($answer, '```') % 2 !== 0) {
        $answer .= "\n```";
    }
    if (!preg_match_all('/```(?:php)?\n(.*?)```/s', $answer, $fences)) {
        return ['no complete PHP fence found'];
    }
    $code = trim($fences[1][0]);
    if (!str_contains($code, '<?php')) {
        $problems[] = 'answer is not a complete PHP file';
    }
    try {
        token_get_all($code, TOKEN_PARSE);
    } catch (\Throwable $error) {
        $problems[] = 'PHP syntax error: ' . $error->getMessage();
    }
    if (!str_contains($code, 'class ' . $modelClass)) {
        $problems[] = "class {$modelClass} is missing from the answer";
    }
    if (preg_match('/protected \\$table/', $modelCode) && !preg_match('/protected \\$table/', $code)) {
        $problems[] = 'the $table member from the generated model was dropped';
    }
    if (preg_match('/protected \\$guarded/', $modelCode) && !preg_match('/protected \\$guarded|#\\[Guarded/', $code)) {
        $problems[] = 'the mass-assignment guard from the generated model was dropped';
    }
    $imported = [];
    if (preg_match_all('/^use\\s+([^;]+);/m', $code, $imports)) {
        foreach ($imports[1] as $import) {
            if (preg_match('/^(.+?)\\s+as\\s+([A-Za-z_][A-Za-z0-9_]*)$/i', trim($import), $alias)) {
                $imported[strtolower($alias[2])] = true;
            } else {
                $slash = strrpos(trim($import), '\\');
                $imported[strtolower($slash === false ? trim($import) : substr(trim($import), $slash + 1))] = true;
            }
        }
    }
    $builtin = array_fill_keys(['DateTime', 'DateTimeImmutable', 'DateTimeInterface', 'Closure', 'Generator', 'ArrayAccess', 'Countable', 'IteratorAggregate', 'JsonSerializable', 'Throwable', 'Exception', 'stdClass', 'self', 'static', 'parent'], true);
    if (preg_match_all('/\\b([A-Z][A-Za-z0-9_]*)\\s+\\$[A-Za-z_]/', $code, $used)) {
        foreach (array_unique($used[1]) as $name) {
            if (!isset($builtin[$name]) && !isset($imported[strtolower($name)]) && $name !== $modelClass) {
                $problems[] = "class {$name} is used but not imported";
            }
        }
    }

    return $problems;
};

$answer = $ask($user);
if ($answer === null) {
    fwrite(STDERR, "model request failed\n");
    exit(1);
}
$problems = $validate($answer['content'], $modelClass, $modelCode);
$attempts = 1;
if ($problems !== [] && getenv('RAG_RETRY') !== '0') {
    fwrite(STDERR, "validation found " . count($problems) . " problem(s), retrying:\n  - " . implode("\n  - ", $problems) . "\n");
    $retry = $ask($user . "\n\nYour previous answer had these problems:\n- " . implode("\n- ", $problems) . "\nFix them and return the complete file.");
    if ($retry !== null) {
        $answer = $retry;
        $problems = $validate($answer['content'], $modelClass, $modelCode);
        $attempts = 2;
    }
}

fwrite(STDERR, sprintf("model: %.1fs, attempts: %d, validation: %s\n", $answer["seconds"], $attempts, $problems === [] ? "clean" : count($problems) . " remaining issue(s)"));

$finalCode = $answer['content'];
if (preg_match('/```(?:php)?\n(.*?)```/s', $finalCode . (substr_count($finalCode, '```') % 2 !== 0 ? "\n```" : ''), $fence)) {
    $finalCode = trim($fence[1]);
}

if ($write && $problems === []) {
    $target = $project . '/app/Models/' . $modelClass . '.php';
    if (is_file($target)) {
        copy($target, $target . '.bak');
    }
    file_put_contents($target, $finalCode . "\n");
    fwrite(STDERR, "written: {$target}\n");
}

if ($problems !== []) {
    echo "⚠ Validation found " . count($problems) . " issue(s):\n";
    foreach ($problems as $problem) {
        echo "  - {$problem}\n";
    }
    echo "Review before using.\n\n";
}
echo $finalCode, "\n";
exec('rm -rf ' . escapeshellarg($tmp));
