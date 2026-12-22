<?php

declare(strict_types=1);

require __DIR__ . '/../src/Protocol.php';

use LaravelLsp\Protocol;

$symbolsFile = sys_get_temp_dir() . '/laravel-lsp-quickfix-symbols.json';
file_put_contents($symbolsFile, json_encode([
    'project' => '/tmp/fake',
    'models' => [
        'App\\Models\\User' => [
            'table' => 'users', 'file' => null, 'line' => 1,
            'columns' => ['id', 'email'], 'columnTypes' => ['id' => 'integer', 'email' => 'varchar'],
            'casts' => [], 'enumCasts' => [], 'relations' => [], 'accessors' => [], 'methods' => [],
        ],
    ],
    'facades' => [], 'endpoints' => [], 'controllers' => [], 'requests' => [], 'formRequests' => [],
    'config' => ['app.name' => ['file' => null, 'leaf' => true], 'filesystems.disks.local' => ['file' => null, 'leaf' => false]],
    'views' => ['home.index' => '/tmp/fake/home.blade.php'],
    'routes' => ['users.index' => ['uri' => 'users', 'methods' => ['GET'], 'action' => 'Closure', 'file' => null, 'line' => null]],
    'translations' => ['hello' => '/tmp/fake/lang/en/messages.php'],
    'policies' => [
        'App\\Policies\\UserPolicy' => [
            'file' => null,
            'model' => null,
            'methods' => [
                ['name' => 'view', 'signature' => 'view(): bool', 'declaring' => 'App\\Policies\\UserPolicy', 'summary' => ''],
                ['name' => 'update', 'signature' => 'update(): bool', 'declaring' => 'App\\Policies\\UserPolicy', 'summary' => ''],
            ],
        ],
    ], 'enums' => [], 'factories' => [], 'env' => [],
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
    'processId' => getmypid(), 'rootUri' => null, 'capabilities' => new stdClass(),
]]);
$read();

$text = <<<'PHP'
<?php
use App\Models\User;
User::where('emali', 1);
config('app.nam');
route('users.indx');
view('home.indx');
__('helo');
$this->authorize('updte');
Storage::disk('lokl');
PHP;

$uri = 'file:///tmp/fake/quickfix.php';
$send(['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => [
    'textDocument' => ['uri' => $uri, 'languageId' => 'php', 'version' => 1, 'text' => $text],
]]);

$diagnostics = [];
while (($message = $read()) !== null) {
    if (($message['method'] ?? '') === 'textDocument/publishDiagnostics') {
        $diagnostics = $message['params']['diagnostics'] ?? [];
        break;
    }
}

$send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'textDocument/codeAction', 'params' => [
    'textDocument' => ['uri' => $uri],
    'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => 0]],
    'context' => ['diagnostics' => $diagnostics],
]]);

$titles = [];
while (($message = $read()) !== null) {
    if (($message['id'] ?? null) === 2) {
        $titles = array_column($message['result'] ?? [], 'title');
        break;
    }
}

echo 'diagnostics -> ', count($diagnostics), "\n";
foreach ($titles as $title) {
    echo '  ', $title, "\n";
}

$send(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'shutdown']);
$read();
$send(['jsonrpc' => '2.0', 'method' => 'exit']);
proc_terminate($process);
@unlink($symbolsFile);

$expected = [
    'Replace "emali" with "email"',
    'Replace "app.nam" with "app.name"',
    'Replace "users.indx" with "users.index"',
    'Replace "home.indx" with "home.index"',
    'Replace "helo" with "hello"',
    'Replace "updte" with "update"',
    'Replace "lokl" with "local"',
];
$ok = count($titles) === count($expected);
foreach ($expected as $title) {
    $ok = $ok && in_array($title, $titles, true);
}
echo $ok ? "all good\n" : "failed\n";
exit($ok ? 0 : 1);
