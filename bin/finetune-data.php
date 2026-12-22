<?php

declare(strict_types=1);

require __DIR__ . '/../src/Symbols.php';

use LaravelLsp\Symbols;

/**
 * Builds a JSONL fine-tuning dataset from a Laravel project: each sample asks
 * for one real method and gives the class context plus the model schema.
 *
 * Usage: php bin/finetune-data.php <project> [output.jsonl] [--max=N]
 */
$project = rtrim(realpath($argv[1] ?? getcwd()) ?: (string) ($argv[1] ?? getcwd()), '/');
$output = $argv[2] ?? (getcwd() . '/finetune-data.jsonl');
$max = 200;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--max=')) {
        $max = (int) substr($arg, 6);
    }
}
$cacheHome = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') . '/.cache');
$symbolsFile = rtrim((string) $cacheHome, '/') . '/laravel-lsp/' . md5($project) . '.json';
$symbols = is_file($symbolsFile) ? new Symbols($symbolsFile) : null;

$system = 'You are a Laravel 13 and PHP expert. Follow the project conventions, use only APIs and columns that exist, and answer with code only.';

$schemaFor = static function (string $class) use ($symbols): string {
    if ($symbols === null) {
        return '';
    }
    foreach ($symbols->models() as $fqcn => $model) {
        if (strcasecmp(Symbols::short((string) $fqcn), Symbols::short($class)) !== 0 && strcasecmp((string) $fqcn, $class) !== 0) {
            continue;
        }
        $columns = implode(', ', $model['columns'] ?? []);
        $relations = implode(', ', array_keys((array) ($model['relations'] ?? [])));

        return 'Model ' . $fqcn . ' (table ' . ($model['table'] ?? '?') . ') columns: ' . $columns
            . ($relations !== '' ? '; relations: ' . $relations : '');
    }

    return '';
};

$samples = [];
$files = array_merge(
    glob($project . '/app/Models/*.php') ?: [],
    glob($project . '/app/Http/Controllers/*.php') ?: [],
    glob($project . '/app/Http/Controllers/*/*.php') ?: []
);
sort($files);
foreach ($files as $file) {
    if (count($samples) >= $max) {
        break;
    }
    $source = (string) @file_get_contents($file);
    if ($source === '' || !preg_match('/\bclass\s+([A-Za-z_][A-Za-z0-9_]*)/', $source, $classMatch)) {
        continue;
    }
    $class = $classMatch[1];
    $lines = preg_split('/\R/', $source) ?: [];
    if (!preg_match_all('/^\s*(?:public|protected|private)\s+(?:static\s+)?function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/m', $source, $methods, PREG_OFFSET_CAPTURE)) {
        continue;
    }
    foreach ($methods[1] as $index => $method) {
        if (count($samples) >= $max) {
            break;
        }
        $name = $method[0];
        if (in_array($name, ['__construct', '__invoke'], true) && $index === 0) {
            // keep __invoke, skip only the constructor
        }
        if ($name === '__construct') {
            continue;
        }
        $offset = $methods[0][$index][1];
        $startLine = substr_count(substr($source, 0, $offset), "\n");
        $brace = strpos($source, '{', $offset);
        if ($brace === false) {
            continue;
        }
        $depth = 0;
        $end = null;
        $length = strlen($source);
        for ($i = $brace; $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    $end = $i + 1;
                    break;
                }
            }
        }
        if ($end === null) {
            continue;
        }
        $methodCode = substr($source, $offset, $end - $offset);
        if (strlen($methodCode) < 40 || strlen($methodCode) > 3000) {
            continue;
        }
        $before = substr($source, 0, $offset);
        $schema = $schemaFor($class);
        $user = ($schema !== '' ? $schema . "\n\n" : '')
            . "File: " . basename($file) . " (class {$class})\n"
            . "Existing code:\n```php\n" . trim($before) . "\n```\n\n"
            . "Implement the method `{$name}`. Return only the method code.";
        $samples[] = [
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
                ['role' => 'assistant', 'content' => $methodCode],
            ],
        ];
    }
}

$handle = fopen($output, 'w');
if ($handle === false) {
    fwrite(STDERR, "cannot write {$output}\n");
    exit(1);
}
foreach ($samples as $sample) {
    fwrite($handle, json_encode($sample, JSON_UNESCAPED_SLASHES) . "\n");
}
fclose($handle);
printf("wrote %d samples to %s (%d KB)\n", count($samples), $output, (int) round(filesize($output) / 1024));
