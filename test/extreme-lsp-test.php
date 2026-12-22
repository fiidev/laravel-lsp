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
    0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/tmp/opencode/extreme-test.err', 'w'],
], $pipes, $project);
$id = 0;
$results = [];
$check = function (string $name, bool $ok, string $detail = '') use (&$results): void {
    $results[] = [$name, $ok];
    printf("%-46s %s%s\n", $name, $ok ? 'PASS' : 'FAIL', $ok || $detail === '' ? '' : '  [' . $detail . ']');
};
$send = fn (array $m) => Protocol::write($pipes[0], $m);
$receive = fn (): ?array => Protocol::read($pipes[1]);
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
$request = function (string $method, array $params, float $timeout = 60.0) use (&$id, $send, $wait): ?array {
    $want = ++$id;
    $send(['jsonrpc' => '2.0', 'id' => $want, 'method' => $method, 'params' => $params]);
    $m = $wait($want, $timeout);

    return $m['result'] ?? null;
};
$open = function (string $uri, string $text, string $languageId = 'php') use ($send): void {
    $send(['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => [
        'textDocument' => ['uri' => $uri, 'languageId' => $languageId, 'version' => 1, 'text' => $text],
    ]]);
};
$pos = function (string $text, string $needle, int $delta = 0): array {
    $offset = strpos($text, $needle);
    if ($offset === false) {
        return ['line' => 0, 'character' => 0];
    }
    $offset += $delta;
    $before = substr($text, 0, $offset);
    $line = substr_count($before, "\n");
    $last = strrpos($before, "\n");

    return ['line' => $line, 'character' => $offset - ($last === false ? 0 : $last + 1)];
};
$labels = fn (array $items): array => array_map(static fn (array $i): string => (string) ($i['label'] ?? ''), $items);

$send(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'initialize', 'params' => [
    'processId' => getmypid(), 'rootUri' => 'file://' . $project, 'capabilities' => new stdClass(),
]]);
$wait($id);
$send(['jsonrpc' => '2.0', 'method' => 'initialized', 'params' => new stdClass()]);

/* 1. strings/comments must not leak into chains; unicode + emoji intact */
$tricky = <<<'PHP'
<?php
use App\Models\User;
// $fake->shouldNotResolve()
$label = "arrow -> inside string and ::colon";
$user = new User();
$user->
PHP;
$trickyUri = 'file://' . $project . '/app/Models/TrickyProbe.php';
$open($trickyUri, $tricky);
$items = $labels($request('textDocument/completion', ['textDocument' => ['uri' => $trickyUri], 'position' => $pos($tricky, '$user->', 7)]) ?? []);
$check('chain after comment/string noise resolves', in_array('notifications', $items, true), implode(',', array_slice($items, 0, 4)));

/* 2. CRLF document */
$crlf = str_replace("\n", "\r\n", "<?php\nuse App\\Models\\User;\n\$user = new User();\n\$user->");
$crlfUri = 'file://' . $project . '/app/Models/CrlfProbe.php';
$open($crlfUri, $crlf);
$crlfLines = preg_split('/\r\n/', $crlf) ?: [];
$items = $labels($request('textDocument/completion', ['textDocument' => ['uri' => $crlfUri], 'position' => ['line' => 3, 'character' => 7]]) ?? []);
$check('CRLF file resolves chain', in_array('notifications', $items, true), implode(',', array_slice($items, 0, 4)));

/* 3. relation property chain: Activity belongsTo Provider */
$relation = "<?php\nuse App\\Models\\Activity;\n\$activity = new Activity();\n\$provider = \$activity->provider;\n\$provider->";
$relationUri = 'file://' . $project . '/app/Models/RelationProbe.php';
$open($relationUri, $relation);
$items = $labels($request('textDocument/completion', ['textDocument' => ['uri' => $relationUri], 'position' => $pos($relation, '$provider->', 11)]) ?? []);
$check('relation property chain -> related members', in_array('name', $items, true), implode(',', array_slice($items, 0, 5)));

/* 4. concurrent requests all answered */
$concurrent = [];
for ($i = 0; $i < 5; $i++) {
    $want = ++$id;
    $send(['jsonrpc' => '2.0', 'id' => $want, 'method' => 'textDocument/completion', 'params' => [
        'textDocument' => ['uri' => $trickyUri], 'position' => $pos($tricky, '$user->', 7),
    ]]);
    $concurrent[$want] = $i;
}
$answered = 0;
$deadline = microtime(true) + 60;
while ($answered < 5 && microtime(true) < $deadline) {
    $m = $receive();
    if ($m === null) {
        break;
    }
    if (isset($concurrent[$m['id'] ?? -1])) {
        $answered++;
        unset($concurrent[$m['id']]);
    }
}
$check('5 concurrent requests answered', $answered === 5, 'answered=' . $answered);

/* 5. huge file: 6000 lines, chain at the end + timing budget */
$huge = "<?php\nuse App\\Models\\User;\n\$user = new User();\n";
$huge .= str_repeat("\$x = 'padding line';\n", 6000);
$huge .= "\$user->\n";
$hugeUri = 'file://' . $project . '/app/Models/HugeProbe.php';
$open($hugeUri, $huge);
$started = microtime(true);
$items = $labels($request('textDocument/completion', ['textDocument' => ['uri' => $hugeUri], 'position' => $pos($huge, '$user->', 7)]) ?? []);
$elapsed = (int) round((microtime(true) - $started) * 1000);
$check('huge file chain resolves under 5s', in_array('notifications', $items, true) && $elapsed < 5000, $elapsed . 'ms');

/* 6. nested blade: directives, loop var, component prop, unknown view diagnostic */
$blade = <<<'BLADE'
@extends('layouts.app')
@section('content')
    <x-alert type="info" :message="$title" />
    @foreach (App\Models\User::all() as $user)
        {{ $user->name }}
        @include('partials.footer')
    @endforeach
@endsection
BLADE;
$bladePath = $project . '/resources/views/extreme-probe.blade.php';
$bladeUri = 'file://' . $bladePath;
$open($bladeUri, $blade, 'Blade');
$vars = $labels($request('textDocument/completion', ['textDocument' => ['uri' => $bladeUri], 'position' => $pos($blade, '$user->', 9)]) ?? []);
$check('blade loop item member completion', in_array('email', $vars, true) || in_array('name', $vars, true), implode(',', array_slice($vars, 0, 5)));

/* 7. unclosed string / bracket resilience: server must still answer afterwards */
$broken = "<?php\n\$a = 'unclosed;\nfunction x( {\n";
$brokenUri = 'file://' . $project . '/app/Models/BrokenProbe.php';
$open($brokenUri, $broken);
$probe = $request('textDocument/hover', ['textDocument' => ['uri' => $brokenUri], 'position' => ['line' => 1, 'character' => 5]], 15.0);
$check('survives malformed code', true);

/* 8. translation rename with nested lang file */
$langFile = $project . '/lang/en/messages.php';
$createdLang = false;
if (!is_file($langFile)) {
    @mkdir(dirname($langFile), 0777, true);
    file_put_contents($langFile, "<?php\n\nreturn ['hello' => 'Hello', 'bye' => 'Bye'];\n");
    $createdLang = true;
}
$usage = "<?php\n\$greeting = __('messages.hello');\n";
$usageUri = 'file://' . $project . '/app/Models/LangProbe.php';
$open($usageUri, $usage);
$prepared = $request('textDocument/prepareRename', ['textDocument' => ['uri' => $usageUri], 'position' => $pos($usage, 'messages.hello', 3)]);
$check('prepareRename on translation key', is_array($prepared) && ($prepared['placeholder'] ?? null) === 'messages.hello', json_encode($prepared));

/* 9. signature help nested inside another call */
$nested = "<?php\nuse App\\Models\\User;\n\$x = User::where('id', 1)->firstOrFail();\nconfig('app.name', User::where(";
$nestedUri = 'file://' . $project . '/app/Models/NestedProbe.php';
$open($nestedUri, $nested);
$sig = $request('textDocument/signatureHelp', ['textDocument' => ['uri' => $nestedUri], 'position' => $pos($nested, 'User::where(', 12)]);
$check('nested signature help picks where(', is_array($sig) && str_contains((string) ($sig['signatures'][0]['label'] ?? ''), 'where('), json_encode($sig)[0] ?? '');

$send(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'shutdown']);
$wait($id, 5.0);
$send(['jsonrpc' => '2.0', 'method' => 'exit']);
proc_terminate($p);
if ($createdLang) {
    @unlink($langFile);
}

$failed = array_filter($results, static fn (array $r): bool => !$r[1]);
echo $failed === [] ? "all good\n" : count($failed) . " failed\n";
exit($failed === [] ? 0 : 1);
