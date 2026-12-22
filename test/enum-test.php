<?php

declare(strict_types=1);

require __DIR__ . '/../src/Protocol.php';

use LaravelLsp\Protocol;

$symbolsFile = sys_get_temp_dir() . '/laravel-lsp-enum-symbols.json';
file_put_contents($symbolsFile, json_encode([
    'project' => '/tmp/fake',
    'models' => [
        'App\\Models\\User' => [
            'table' => 'users',
            'file' => null,
            'line' => 1,
            'columns' => ['status'],
            'columnTypes' => ['status' => 'varchar'],
            'casts' => ['status' => 'App\\Enums\\Status'],
            'enumCasts' => [
                'status' => [
                    'class' => 'App\\Enums\\Status',
                    'cases' => [
                        ['name' => 'Active', 'value' => 'active'],
                        ['name' => 'Banned', 'value' => 'banned'],
                    ],
                ],
            ],
            'relations' => [],
            'accessors' => [],
            'methods' => [],
        ],
    ],
    'facades' => [], 'routes' => [], 'endpoints' => [], 'config' => [], 'views' => [],
    'env' => [], 'requests' => [], 'formRequests' => [], 'translations' => [],
    'policies' => [], 'controllers' => [],
    'enums' => [
        'App\\Enums\\Status' => [
            'file' => null,
            'cases' => [
                ['name' => 'Active', 'value' => 'active'],
                ['name' => 'Banned', 'value' => 'banned'],
            ],
        ],
    ],
    'factories' => [
        'App\\Models\\User' => [
            'class' => 'Database\\Factories\\UserFactory',
            'file' => null,
            'methods' => [
                ['name' => 'admin', 'signature' => 'admin(): static', 'declaring' => 'Database\\Factories\\UserFactory', 'summary' => 'Admin state', 'file' => null, 'line' => null],
            ],
        ],
    ],
]));

$process = proc_open([PHP_BINARY, __DIR__ . '/../bin/laravel-lsp', '--symbols=' . $symbolsFile], [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes);
[$in, $out] = [$pipes[0], $pipes[1]];
$send = static fn (array $message) => Protocol::write($in, $message);
$read = static fn (): ?array => Protocol::read($out);

$send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
    'processId' => getmypid(),
    'rootUri' => null,
    'capabilities' => new stdClass(),
]]);
$read();

$text = "<?php\nuse App\\Models\\User;\n/** @var User \$user */\n\$user->status->A\n\$user->status->Active\n\\App\\Enums\\Status::A\nUser::where('status', 'a\nUser::factory()->ad\n";
$uri = 'file:///tmp/fake/test.php';
$send(['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => [
    'textDocument' => ['uri' => $uri, 'languageId' => 'php', 'version' => 1, 'text' => $text],
]]);

$send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'textDocument/completion', 'params' => [
    'textDocument' => ['uri' => $uri],
    'position' => ['line' => 3, 'character' => 16],
]]);
$completion = [];
while (($message = $read()) !== null) {
    if (($message['id'] ?? null) === 2) {
        $completion = array_column($message['result'] ?? [], 'label');
        break;
    }
}

$send(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'textDocument/hover', 'params' => [
    'textDocument' => ['uri' => $uri],
    'position' => ['line' => 4, 'character' => 18],
]]);
$hover = null;
while (($message = $read()) !== null) {
    if (($message['id'] ?? null) === 3) {
        $hover = $message['result']['contents']['value'] ?? null;
        break;
    }
}

$enumClass = [];
$send(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'textDocument/completion', 'params' => [
    'textDocument' => ['uri' => $uri],
    'position' => ['line' => 5, 'character' => 20],
]]);
while (($message = $read()) !== null) {
    if (($message['id'] ?? null) === 4) {
        $enumClass = array_column($message['result'] ?? [], 'label');
        break;
    }
}

$enumValue = [];
$send(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'textDocument/completion', 'params' => [
    'textDocument' => ['uri' => $uri],
    'position' => ['line' => 6, 'character' => 24],
]]);
while (($message = $read()) !== null) {
    if (($message['id'] ?? null) === 5) {
        $enumValue = array_column($message['result'] ?? [], 'label');
        break;
    }
}

$factoryStates = [];
$send(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'textDocument/completion', 'params' => [
    'textDocument' => ['uri' => $uri],
    'position' => ['line' => 7, 'character' => 19],
]]);
while (($message = $read()) !== null) {
    if (($message['id'] ?? null) === 6) {
        $factoryStates = array_column($message['result'] ?? [], 'label');
        break;
    }
}

echo 'enum completion -> ', implode(', ', $completion), "\n";
echo 'enum hover      -> ', $hover ?? 'null', "\n";
echo 'enum class      -> ', implode(', ', $enumClass), "\n";
echo 'enum value      -> ', implode(', ', $enumValue), "\n";
echo 'factory state   -> ', implode(', ', $factoryStates), "\n";

$send(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'shutdown']);
$read();
$send(['jsonrpc' => '2.0', 'method' => 'exit']);
proc_terminate($process);
@unlink($symbolsFile);

$ok = $completion === ['Active', 'Banned']
    && is_string($hover) && str_contains($hover, 'App\\Enums\\Status::Active')
    && $enumClass === ['Active', 'Banned']
    && $enumValue === ['active']
    && $factoryStates === ['admin'];
echo $ok ? "all good\n" : "failed\n";
exit($ok ? 0 : 1);
