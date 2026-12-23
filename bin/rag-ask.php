<?php

declare(strict_types=1);

require __DIR__ . '/../src/ContextPack.php';
require __DIR__ . '/../src/Symbols.php';

use LaravelLsp\ContextPack;
use LaravelLsp\Symbols;

/**
 * Ask the local model with RAG context, validate the answer and retry once
 * with the validator's findings.
 *
 * Usage:
 *   php bin/rag-ask.php <project> "<question>" [--file=path] [--line=N]
 *
 * Env: RAG_LIMIT, RAG_MAX_TOKENS, RAG_RETRY (default 1), LARAVEL_LSP_MODEL_URL.
 */
$project = rtrim(realpath($argv[1] ?? getcwd()) ?: (string) ($argv[1] ?? getcwd()), '/');
$rest = array_slice($argv, 2);
$file = null;
$line = null;
$questionParts = [];
foreach ($rest as $arg) {
    if (str_starts_with($arg, '--file=')) {
        $file = substr($arg, 7);
    } elseif (str_starts_with($arg, '--line=')) {
        $line = (int) substr($arg, 7);
    } else {
        $questionParts[] = $arg;
    }
}
$question = implode(' ', $questionParts);
if ($question === '') {
    fwrite(STDERR, "usage: php bin/rag-ask.php <project> \"<question>\" [--file=path] [--line=N]\n");
    exit(1);
}

$cacheHome = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') . '/.cache');
$symbolsFile = rtrim((string) $cacheHome, '/') . '/laravel-lsp/' . md5($project) . '.json';
$symbols = is_file($symbolsFile) ? new Symbols($symbolsFile) : null;

$pack = new ContextPack($project);
$contextParts = [];
$packed = $pack->pack($question, (int) (getenv('RAG_LIMIT') ?: 6));
if ($packed !== '') {
    $contextParts[] = $packed;
}

// The open file around the caret.
if ($file !== null && is_file($file)) {
    $source = (string) file_get_contents($file);
    $lines = preg_split('/\R/', $source) ?: [];
    $from = $line !== null ? max(0, $line - 40) : 0;
    $slice = array_slice($lines, $from, 120);
    $contextParts[] = 'Current file ' . $file . ($line !== null ? " (around line {$line})" : '') . ":\n```php\n" . implode("\n", $slice) . "\n```";
}

// Exact schema of every model named in the question or the open file.
if ($symbols !== null) {
    $haystack = $question . ' ' . ($file !== null && is_file($file) ? (string) file_get_contents($file) : '');
    $schemas = [];
    foreach ($symbols->models() as $fqcn => $model) {
        $short = Symbols::short((string) $fqcn);
        if (!preg_match('/\b' . preg_quote($short, '/') . '\b/', $haystack)) {
            continue;
        }
        $columns = implode(', ', $model['columns'] ?? []);
        $casts = [];
        foreach ((array) ($model['casts'] ?? []) as $column => $cast) {
            $casts[] = $column . ':' . $cast;
        }
        foreach ((array) ($model['enumCasts'] ?? []) as $column => $enum) {
            $casts[] = $column . ':' . (string) ($enum['class'] ?? $enum);
        }
        $relations = implode(', ', array_keys((array) ($model['relations'] ?? [])));
        $schemas[] = "- {$fqcn} (table {$model['table']}): columns [" . $columns . ']'
            . ($casts !== [] ? ' casts [' . implode(', ', $casts) . ']' : '')
            . ($relations !== '' ? ' relations [' . $relations . ']' : '');
        $schemas = array_slice($schemas, 0, 6);
    }
    if ($schemas !== []) {
        $contextParts[] = "Models in scope (authoritative, from the running app):\n" . implode("\n", $schemas);
    }
}
$context = implode("\n\n", $contextParts);

$system = 'You are a Laravel and PHP expert. Prefer the provided project context over your memory. '
    . 'Use only columns, methods and classes that exist in the context when it lists them. '
    . 'If the context does not contain the answer, say so instead of inventing APIs. '
    . 'Answer concisely with working PHP code. '
    . 'When the answer is a model or class, return the complete file (the whole class with every existing member preserved), never a lone method. '
    . 'Target Laravel 13 idioms: use the protected function casts(): array method instead of the $casts property, '
    . 'typed scope signatures (Builder $query, string $role): Builder with @param docblocks, '
    . 'attribute-based model configuration (#[Fillable], #[Guarded], #[Hidden]) when the file already uses it, '
    . 'constructor promotion and readonly where natural, and strict_types declarations. '
    . 'Example of an acceptable answer: "```php\n<?php\n\nnamespace App\\Models;\n\nclass Note extends Model\n{\n    // every existing member...\n\n    public function scopeActive(Builder $query): Builder\n    {\n        return $query->where(\'active\', true);\n    }\n}\n```".';

/**
 * @return array{content: string, seconds: float, tokens: int}|null
 */
$ask = function (string $user) use ($system): ?array {
    $url = getenv('LARAVEL_LSP_MODEL_URL') ?: 'http://127.0.0.1:8080';
    $payload = [
        'model' => 'local',
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ],
        'max_tokens' => (int) (getenv('RAG_MAX_TOKENS') ?: 512),
        'temperature' => 0.2,
    ];
    $ch = curl_init(rtrim($url, '/') . '/v1/chat/completions');
    if ($ch === false) {
        return null;
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ]);
    $started = microtime(true);
    $response = curl_exec($ch);
    curl_close($ch);
    $decoded = is_string($response) ? json_decode($response, true) : null;
    $content = $decoded['choices'][0]['message']['content'] ?? null;
    if (!is_string($content)) {
        return null;
    }

    return [
        'content' => $content,
        'seconds' => round(microtime(true) - $started, 1),
        'tokens' => (int) ($decoded['usage']['completion_tokens'] ?? 0),
    ];
};

/**
 * Syntax and symbol checks for every PHP fence in the answer.
 *
 * @return list<string>
 */
$validate = function (string $answer) use ($symbols, $file): array {
    $problems = [];
    // A truncated answer can leave the last fence unclosed; validate it too.
    if (substr_count($answer, '```') % 2 !== 0) {
        $answer .= "\n```";
    }
    if (!preg_match_all('/```(?:php)?\n(.*?)```/s', $answer, $fences)) {
        return $problems;
    }
    foreach ($fences[1] as $index => $code) {
        $code = trim($code);
        if ($code === '' || !str_contains($code, '<?php') && !str_contains($code, 'function ') && !str_contains($code, '::')) {
            continue;
        }
        if (str_contains($code, '<?php')) {
            $wrapped = $code;
        } elseif (preg_match('/^\s*(?:public|protected|private|static|final|abstract|function|#\[)/m', $code)) {
            // A bare method/property snippet is only valid inside a class.
            $wrapped = "<?php\nclass __Snippet {\n" . $code . "\n}";
        } else {
            $wrapped = "<?php\n" . $code;
        }
        try {
            token_get_all($wrapped, TOKEN_PARSE);
        } catch (\Throwable $error) {
            $problems[] = 'fence ' . ($index + 1) . ' has a PHP syntax error: ' . $error->getMessage();
            continue;
        }
        if ($symbols === null) {
            continue;
        }
        // Column checks against the model in scope.
        $model = null;
        if (preg_match('/class\s+([A-Za-z_][A-Za-z0-9_]*)\s+extends\s+Model/', $code, $cm)) {
            $model = $symbols->modelFor($cm[1]);
        } elseif ($file !== null) {
            $model = $symbols->modelByFile($file);
        }
        if (is_array($model) && ($model['columns'] ?? []) !== []) {
            $columns = array_map('strval', (array) $model['columns']);
            if (preg_match_all("/->(?:where|whereDate|whereIn|orderBy|pluck|select|groupBy|whereNull|whereNotNull|find|value)\\s*\\(\\s*['\"]([A-Za-z_][A-Za-z0-9_]*)['\"]/", $code, $columnCalls)) {
                foreach (array_unique($columnCalls[1]) as $column) {
                    if (!in_array($column, $columns, true)) {
                        $problems[] = "fence " . ($index + 1) . " uses column '{$column}' which does not exist on table '"
                            . (string) ($model['table'] ?? '?') . "' (columns: " . implode(', ', $columns) . ")";
                    }
                }
            }
        }
        // Class names used in the file must be imported or declared locally.
        $builtin = array_fill_keys(['DateTime', 'DateTimeImmutable', 'DateTimeInterface', 'DateTimeZone', 'Closure', 'Generator', 'ArrayAccess', 'Countable', 'IteratorAggregate', 'JsonSerializable', 'Throwable', 'Exception', 'InvalidArgumentException', 'RuntimeException', 'LogicException', 'stdClass', 'self', 'static', 'parent'], true);
        $imported = [];
        if (preg_match_all('/^use\s+([^;]+);/m', $code, $imports)) {
            foreach ($imports[1] as $import) {
                $import = trim($import);
                if (preg_match('/^(.+?)\s+as\s+([A-Za-z_][A-Za-z0-9_]*)$/i', $import, $alias)) {
                    $imported[strtolower($alias[2])] = true;
                    continue;
                }
                $slash = strrpos($import, '\\');
                $imported[strtolower($slash === false ? $import : substr($import, $slash + 1))] = true;
            }
        }
        $declared = [];
        if (preg_match_all('/\b(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/', $code, $decl)) {
            foreach ($decl[1] as $name) {
                $declared[strtolower($name)] = true;
            }
        }
        $used = [];
        foreach ([
            '/\b([A-Z][A-Za-z0-9_]*)\s+\$[A-Za-z_]/',
            '/\)\s*:\s*\??([A-Z][A-Za-z0-9_]*)/',
            '/\bextends\s+([A-Z][A-Za-z0-9_]*)/',
            '/\bnew\s+([A-Z][A-Za-z0-9_]*)/',
            '/\b([A-Z][A-Za-z0-9_]*)::/',
        ] as $pattern) {
            if (preg_match_all($pattern, $code, $usedMatches)) {
                foreach ($usedMatches[1] as $name) {
                    $used[$name] = true;
                }
            }
        }
        foreach (array_keys($used) as $name) {
            $lower = strtolower($name);
            if (isset($builtin[$name]) || isset($imported[$lower]) || isset($declared[$lower])) {
                continue;
            }
            $problems[] = 'fence ' . ($index + 1) . " uses class {$name} which is not imported (add a use statement)";
        }
        if (preg_match_all('/([A-Z][A-Za-z0-9_\\\\]*)::([a-z][A-Za-z0-9_]*)\s*\(/', $code, $calls, PREG_SET_ORDER)) {
            foreach ($calls as $call) {
                [$full, $class, $method] = $call;
                if (in_array($method, ['class', 'cases', 'from', 'tryFrom'], true)) {
                    continue;
                }
                $methods = $symbols->methodsFor($class);
                if ($methods === []) {
                    continue;
                }
                $found = false;
                foreach ($methods as $entry) {
                    if (($entry['name'] ?? '') === $method) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    $problems[] = "fence " . ($index + 1) . " calls undefined {$class}::{$method}()";
                }
            }
        }
    }

    return array_values(array_unique($problems));
};

$user = ($context !== '' ? "Context from this machine:\n\n{$context}\n\n" : '') . 'Question: ' . $question;
$answer = $ask($user);
if ($answer === null) {
    fwrite(STDERR, "model request failed\n");
    exit(1);
}
$attempts = 1;
$retryEnv = getenv('RAG_RETRY');
$retries = $retryEnv === false ? 1 : (int) $retryEnv;
$problems = $validate($answer['content']);
while ($problems !== [] && $attempts <= $retries) {
    $attempts++;
    fwrite(STDERR, "validation found " . count($problems) . " problem(s), retrying:\n  - " . implode("\n  - ", $problems) . "\n");
    $retryPrompt = $user . "\n\nYour previous answer had these problems:\n- " . implode("\n- ", $problems)
        . "\n\nFix them. Return the complete corrected file. "
        . "If a requested column, method or class does not exist, say so plainly and do not invent it.";
    $forbiddenColumns = [];
    $forbiddenMethods = [];
    foreach ($problems as $problem) {
        if (preg_match("/column '([^']+)'/", $problem, $cm)) {
            $forbiddenColumns[] = $cm[1];
        }
        if (preg_match('/undefined ([A-Za-z0-9_\\\\]+)::([A-Za-z0-9_]+)/', $problem, $mm)) {
            $forbiddenMethods[] = $mm[1] . '::' . $mm[2];
        }
    }
    if ($forbiddenColumns !== []) {
        $retryPrompt .= "\nDo NOT use these columns, they do not exist: " . implode(', ', array_unique($forbiddenColumns)) . '.';
    }
    if ($forbiddenMethods !== []) {
        $retryPrompt .= "\nDo NOT call these methods, they do not exist: " . implode(', ', array_unique($forbiddenMethods)) . '.';
    }
    $retry = $ask($retryPrompt);
    if ($retry === null) {
        break;
    }
    $answer = $retry;
    $problems = $validate($answer['content']);
}
fwrite(STDERR, sprintf(
    "context: %d chars, %d tokens out, %.1fs, attempts: %d, validation: %s\n",
    strlen($context),
    $answer['tokens'],
    $answer['seconds'],
    $attempts,
    $problems === [] ? 'clean' : count($problems) . ' remaining issue(s)'
));
if ($problems !== []) {
    echo "⚠ Validation found " . count($problems) . " issue(s) in this suggestion:\n";
    foreach ($problems as $problem) {
        echo "  - {$problem}\n";
    }
    echo "Review before using.\n\n";
}
echo $answer['content'], "\n";
