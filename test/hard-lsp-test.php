<?php

declare(strict_types=1);

require __DIR__ . '/../src/Protocol.php';

use LaravelLsp\Protocol;

$project = getenv('LSP_PROJECT') ?: ($argv[1] ?? '');
$project = rtrim(realpath($project) ?: $project, '/');
if ($project === '' || !is_file($project . '/vendor/autoload.php')) {
    echo "skipped (no laravel project)\n";
    exit(0);
}
putenv('LARAVEL_LSP_PROXY=0');
$p = proc_open([PHP_BINARY, __DIR__ . '/../bin/laravel-lsp', '--project', $project], [
    0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/tmp/opencode/hard-test.err', 'w'],
], $pipes, $project);
$id = 0;
$send = fn (array $m) => Protocol::write($pipes[0], $m);
$receive = function () use ($pipes): ?array {
    return Protocol::read($pipes[1]);
};
$wait = function (int $want, float $timeout = 60.0) use ($receive): ?array {
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $m = $receive();
        if ($m === null) {
            return null;
        }
        if (($m['id'] ?? null) === $want) {
            return $m;
        }
    }

    return null;
};
$request = function (string $method, array $params) use (&$id, $send, $wait): ?array {
    $want = ++$id;
    $send(['jsonrpc' => '2.0', 'id' => $want, 'method' => $method, 'params' => $params]);
    $m = $wait($want);

    return $m['result'] ?? null;
};
$open = function (string $uri, string $text, string $languageId = 'php') use ($send): void {
    $send(['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => [
        'textDocument' => ['uri' => $uri, 'languageId' => $languageId, 'version' => 1, 'text' => $text],
    ]]);
};

$send(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'initialize', 'params' => [
    'processId' => getmypid(), 'rootUri' => 'file://' . $project, 'capabilities' => new stdClass(),
]]);
$wait($id);
$send(['jsonrpc' => '2.0', 'method' => 'initialized', 'params' => new stdClass()]);

$results = [];
$check = function (string $name, bool $ok, string $detail = '') use (&$results): void {
    $results[] = [$name, $ok, $detail];
    printf("%-42s %s%s\n", $name, $ok ? 'PASS' : 'FAIL', $ok || $detail === '' ? '' : '  [' . $detail . ']');
};
$pos = function (string $text, string $needle, int $delta = 0): array {
    $offset = strpos($text, $needle);
    if ($offset === false) {
        return ['line' => 0, 'character' => 0];
    }
    $offset += $delta;
    $before = substr($text, 0, $offset);

    return ['line' => substr_count($before, "\n"), 'character' => $offset - (strrpos($before, "\n") === false ? 0 : strrpos($before, "\n") + 1)];
};
$labels = fn (array $items): array => array_map(static fn (array $i): string => (string) ($i['label'] ?? ''), $items);

/* ---------------------------------------------------- 1. multi-line chain */
$chain = <<<'PHP'
<?php
use App\Models\User;

$user = User::query()
    ->where('email', 'a@b.c')
    ->with('tokens')
    ->first();
$user->
$users = User::all();
foreach ($users as $u) {
    $u->
}
PHP;
$chainUri = 'file://' . $project . '/app/Models/ChainProbe.php';
$open($chainUri, $chain);
$chainLabels = $labels($request('textDocument/completion', ['textDocument' => ['uri' => $chainUri], 'position' => $pos($chain, '$user->', 7)]) ?? []);
$check('chain first() -> model members', in_array('notifications', $chainLabels, true), implode(',', array_slice($chainLabels, 0, 5)));
$loopLabels = $labels($request('textDocument/completion', ['textDocument' => ['uri' => $chainUri], 'position' => $pos($chain, '$u->', 4)]) ?? []);
$check('foreach collection -> item members', in_array('notifications', $loopLabels, true), implode(',', array_slice($loopLabels, 0, 5)));

/* ------------------------------------------- 2. signature help + references */
$sigText = "<?php\nconfig(";
$sigUri = 'file://' . $project . '/app/Models/SigProbe.php';
$open($sigUri, $sigText);
$sig = $request('textDocument/signatureHelp', ['textDocument' => ['uri' => $sigUri], 'position' => ['line' => 1, 'character' => 7]]);
$check('signature help config(', is_array($sig) && str_contains((string) ($sig['signatures'][0]['label'] ?? ''), 'config('), json_encode($sig)[0] ?? '');

$refText = "<?php\n\$name = config('app.name');\n";
$refUri = 'file://' . $project . '/app/Models/RefProbe.php';
$open($refUri, $refText);
$refs = $request('textDocument/references', ['textDocument' => ['uri' => $refUri], 'position' => $pos($refText, 'app.name'), 'context' => ['includeDeclaration' => true]]);
$refUris = array_map(static fn (array $r): string => (string) ($r['uri'] ?? ''), is_array($refs) ? $refs : []);
$check('references config key finds declaration', (bool) array_filter($refUris, static fn (string $u): bool => str_contains($u, '/config/')), implode(' ', array_slice($refUris, 0, 3)));
$prepare = $request('textDocument/prepareRename', ['textDocument' => ['uri' => $refUri], 'position' => $pos($refText, 'app.name')]);
$check('prepareRename on config key', is_array($prepare) && ($prepare['placeholder'] ?? null) === 'app.name', json_encode($prepare));
$rename = $request('textDocument/rename', ['textDocument' => ['uri' => $refUri], 'position' => $pos($refText, 'app.name'), 'newName' => 'app.title']);
$renameUris = array_keys(is_array($rename) ? ($rename['changes'] ?? []) : []);
$check('rename config key edits usages + declaration', in_array($refUri, $renameUris, true) && (bool) array_filter($renameUris, static fn (string $u): bool => str_contains($u, '/config/')), implode(' ', $renameUris));

/* -------------------------------- 3. real controller: code action + hints */
$controllerPath = $project . '/app/Http/Controllers/Api/ProviderController.php';
$controllerText = (string) file_get_contents($controllerPath);
$controllerUri = 'file://' . $controllerPath;
$open($controllerUri, $controllerText);
$storePos = $pos($controllerText, 'public function store');
$actions = $request('textDocument/codeAction', [
    'textDocument' => ['uri' => $controllerUri],
    'range' => ['start' => $storePos, 'end' => $storePos],
    'context' => ['diagnostics' => []],
]);
$titles = array_map(static fn (array $a): string => (string) ($a['title'] ?? ''), is_array($actions) ? $actions : []);
$generated = array_values(array_filter($titles, static fn (string $t): bool => str_contains($t, 'validation')));
$check('validation code action on real controller', $generated !== [], implode(' | ', array_slice($titles, 0, 4)));
$hints = $request('textDocument/inlayHint', ['textDocument' => ['uri' => $controllerUri], 'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 9999, 'character' => 0]]]);
$hintLines = array_map(static fn (array $h): int => (int) ($h['position']['line'] ?? -1), is_array($hints) ? $hints : []);
$check('inlay hint on blank line above store()', in_array($storePos['line'] - 1, $hintLines, true), implode(',', $hintLines));

/* -------------------------------------------------------- 4. hard diagnostics */
$hard = <<<'PHP'
<?php
use App\Models\User;
use Illuminate\Support\Facades\Storage;

User::where('nope', 1);
view('nope');
config('app.nope');
route('nope');
__('nope');
Storage::disk('nope');
env('SOMETHING');
$this->middleware('nope');
validate(['email' => 'required|strng']);
PHP;
$hardUri = 'file://' . $project . '/app/Models/HardProbe.php';
$open($hardUri, $hard);
$diagMessage = null;
$deadline = microtime(true) + 60;
while (microtime(true) < $deadline) {
    $m = $receive();
    if ($m === null) {
        break;
    }
    if (($m['method'] ?? '') === 'textDocument/publishDiagnostics' && ($m['params']['uri'] ?? '') === $hardUri) {
        $diagMessage = $m;
        break;
    }
}
$codes = array_map(static fn (array $d): string => (string) ($d['code'] ?? ''), $diagMessage['params']['diagnostics'] ?? []);
$cacheHome = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') . '/.cache');
$cacheFile = (glob($cacheHome . '/laravel-lsp/*.json') ?: [])[0] ?? '';
$cacheData = $cacheFile !== '' ? (json_decode((string) file_get_contents($cacheFile), true) ?: []) : [];
$expectedCodes = ['laravel.unknown_column', 'laravel.unknown_view', 'laravel.unknown_config', 'laravel.unknown_route', 'laravel.unknown_disk', 'laravel.env_outside_config', 'laravel.unknown_middleware', 'laravel.unknown_validation_rule'];
if (($cacheData['translations'] ?? []) !== []) {
    $expectedCodes[] = 'laravel.unknown_translation';
}
foreach ($expectedCodes as $expected) {
    $check('diagnostic ' . $expected, in_array($expected, $codes, true), implode(',', $codes));
}

/* ------------------------------------------------------------ 5. Blade hard */
$bladePath = $project . '/resources/views/probe.blade.php';
$blade = "@fo\n@include('nope')\n<x-slot name=\"x\">";
$open('file://' . $bladePath, $blade, 'Blade');
$dirLabels = $labels($request('textDocument/completion', ['textDocument' => ['uri' => 'file://' . $bladePath], 'position' => ['line' => 0, 'character' => 3]]) ?? []);
$check('blade @fo -> for/foreach/forelse', $dirLabels === ['@for', '@foreach', '@forelse'], implode(',', $dirLabels));

/* ------------------------------------------------ 6. inlay hints v2 */
$hintText = "<?php\nuse App\\Models\\User;\n\$users = User::all();\n\$user = new User();\n";
$hintUri = 'file://' . $project . '/app/Models/HintProbe.php';
$open($hintUri, $hintText);
$typeHints = $request('textDocument/inlayHint', ['textDocument' => ['uri' => $hintUri], 'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 99, 'character' => 0]]]) ?? [];
$hintLabels = array_map(static fn (array $h): string => (string) ($h['label'] ?? ''), is_array($typeHints) ? $typeHints : []);
$check('inlay type hint for collection', in_array(': Collection<User>', $hintLabels, true), implode(' | ', $hintLabels));
$check('inlay type hint for model', in_array(': User', $hintLabels, true), implode(' | ', $hintLabels));

/* ------------------------------------------------ 7. artisan runtime command */
$send(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'workspace/executeCommand', 'params' => [
    'command' => 'laravel.artisan',
    'arguments' => [['command' => 'route:list']],
]]);
$execId = $id;
$showDocument = null;
$execResponse = null;
$deadline = microtime(true) + 60;
while (microtime(true) < $deadline) {
    $m = $receive();
    if ($m === null) {
        break;
    }
    if (($m['method'] ?? '') === 'window/showDocument') {
        $showDocument = $m;
        continue;
    }
    if (($m['id'] ?? null) === $execId) {
        $execResponse = $m;
        break;
    }
}
$check('executeCommand answers', is_array($execResponse), json_encode($execResponse)[0] ?? '');
$check('executeCommand opens a document', is_array($showDocument) && str_ends_with((string) ($showDocument['params']['uri'] ?? ''), '.md'), (string) ($showDocument['params']['uri'] ?? ''));
$artisanFile = rawurldecode((string) parse_url((string) ($showDocument['params']['uri'] ?? ''), PHP_URL_PATH));
$artisanText = is_file($artisanFile) ? (string) file_get_contents($artisanFile) : '';
$check('artisan output contains routes', str_contains($artisanText, 'api/provider') || str_contains($artisanText, 'POST'), substr($artisanText, 0, 60));

/* ------------------------------------------------ 8. db-modeler command */
$send(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'workspace/executeCommand', 'params' => [
    'command' => 'laravel.dbModeler',
    'arguments' => [['write' => false]],
]]);
$modelerId = $id;
$modelerDoc = null;
$modelerResponse = null;
$deadline = microtime(true) + 120;
while (microtime(true) < $deadline) {
    $m = $receive();
    if ($m === null) {
        break;
    }
    if (($m['method'] ?? '') === 'window/showDocument') {
        $modelerDoc = $m;
        continue;
    }
    if (($m['id'] ?? null) === $modelerId) {
        $modelerResponse = $m;
        break;
    }
}
$check('db-modeler command answers', is_array($modelerResponse), json_encode($modelerResponse)[0] ?? '');
$modelerFile = rawurldecode((string) parse_url((string) ($modelerDoc['params']['uri'] ?? ''), PHP_URL_PATH));
$modelerText = is_file($modelerFile) ? (string) file_get_contents($modelerFile) : '';
$check('db-modeler opens the ERD report', $modelerDoc !== null && str_contains($modelerText, 'erDiagram'), substr($modelerText, 0, 60));

$send(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'shutdown']);
$wait($id, 5.0);
$send(['jsonrpc' => '2.0', 'method' => 'exit']);
proc_terminate($p);

$failed = array_values(array_filter($results, static fn (array $r): bool => !$r[1]));
echo $failed === [] ? "all good\n" : count($failed) . " failed\n";
exit($failed === [] ? 0 : 1);
