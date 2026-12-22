<?php

declare(strict_types=1);

require __DIR__ . '/../src/Protocol.php';

use LaravelLsp\Protocol;

$symbolsFile = sys_get_temp_dir() . '/laravel-lsp-eloquent-symbols.json';
file_put_contents($symbolsFile, json_encode([
    'project' => '/tmp/fake',
    'models' => [
        'App\\Models\\User' => [
            'table' => 'users', 'file' => null, 'line' => 1,
            'columns' => ['id', 'name'], 'columnTypes' => ['id' => 'integer', 'name' => 'varchar'],
            'casts' => [], 'enumCasts' => [],
            'relations' => ['posts' => ['type' => 'HasMany', 'related' => 'App\\Models\\Post']],
            'accessors' => [],
            'methods' => [
                ['name' => 'all', 'signature' => 'all($columns = [\'*\']): \\Illuminate\\Database\\Eloquent\\Collection', 'declaring' => 'Illuminate\\Database\\Eloquent\\Builder', 'summary' => ''],
                ['name' => 'first', 'signature' => 'first($columns = [\'*\']): \\App\\Models\\User', 'declaring' => 'Illuminate\\Database\\Eloquent\\Builder', 'summary' => ''],
            ],
        ],
        'App\\Models\\Post' => [
            'table' => 'posts', 'file' => null, 'line' => 1,
            'columns' => ['id', 'title'], 'columnTypes' => ['id' => 'integer', 'title' => 'varchar'],
            'casts' => [], 'enumCasts' => [],
            'relations' => ['user' => ['type' => 'BelongsTo', 'related' => 'App\\Models\\User']],
            'accessors' => [], 'methods' => [],
        ],
    ],
    'facades' => [], 'routes' => [], 'endpoints' => [], 'config' => [], 'views' => [],
    'env' => [], 'requests' => [], 'formRequests' => [], 'translations' => [],
    'policies' => [], 'controllers' => [],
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

$text = <<<'PHP'
<?php
use App\Models\User;
/** @var User $user */
$users = User::all();
foreach ($users as $u) {
    $u->
}
$posts = $user->posts;
$posts->
$first = $user->posts()->first();
$first->
$users2 = User::all();
foreach ($users2 as $u2) {
    $u2->posts;
}
PHP;

$uri = 'file:///tmp/fake/eloquent.php';
$send(['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => [
    'textDocument' => ['uri' => $uri, 'languageId' => 'php', 'version' => 1, 'text' => $text],
]]);

$published = $read();
$n1 = array_filter(
    $published['params']['diagnostics'] ?? [],
    static fn (array $diagnostic): bool => ($diagnostic['code'] ?? '') === 'laravel.n1'
);
echo 'n1 diagnostic -> ', count($n1), "\n";

$labelsAt = static function (int $id, int $line, int $character) use ($send, $read, $uri): array {
    $send(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'textDocument/completion', 'params' => [
        'textDocument' => ['uri' => $uri],
        'position' => ['line' => $line, 'character' => $character],
    ]]);
    while (($message = $read()) !== null) {
        if (($message['id'] ?? null) === $id) {
            return array_column($message['result'] ?? [], 'label');
        }
    }

    return [];
};

$foreachItem = $labelsAt(2, 5, 9);
$relation = $labelsAt(3, 8, 8);
$chain = $labelsAt(4, 10, 9);

echo 'foreach item -> ', implode(', ', array_slice($foreachItem, 0, 6)), "\n";
echo 'relation     -> ', implode(', ', array_slice($relation, 0, 6)), "\n";
echo 'chain first  -> ', implode(', ', array_slice($chain, 0, 6)), "\n";

$send(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'shutdown']);
$read();
$send(['jsonrpc' => '2.0', 'method' => 'exit']);
proc_terminate($process);
@unlink($symbolsFile);

$ok = in_array('name', $foreachItem, true)
    && in_array('first', $relation, true)
    && in_array('title', $chain, true)
    && count($n1) === 1;
echo $ok ? "all good\n" : "failed\n";
exit($ok ? 0 : 1);
