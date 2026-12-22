<?php

declare(strict_types=1);

require __DIR__ . '/../src/Protocol.php';

use LaravelLsp\Protocol;

$project = $argv[1] ?? getcwd();
$project = rtrim(realpath($project) ?: $project, '/');

$command = [PHP_BINARY, getenv('LARAVEL_LSP_BIN') ?: __DIR__ . '/../bin/laravel-lsp'];
$process = proc_open($command, [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes);
if (!is_resource($process)) {
    fwrite(STDERR, "could not start server\n");
    exit(1);
}
[$stdin, $stdout] = [$pipes[0], $pipes[1]];

$send = static function (array $message) use ($stdin): void {
    Protocol::write($stdin, $message);
};
$receive = static function () use ($stdout): ?array {
    return Protocol::read($stdout);
};
$request = static function (array $payload) use ($send, $receive): ?array {
    $id = ++$GLOBALS['id'];
    $payload['id'] = $id;
    $send($payload);
    for ($i = 0; $i < 40; $i++) {
        $message = $receive();
        if ($message === null) {
            return null;
        }
        if (($message['id'] ?? null) === $id) {
            return $message;
        }
    }

    return null;
};
$GLOBALS['id'] = 10;

$root = 'file://' . $project;
$send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
    'processId' => getmypid(),
    'rootUri' => $root,
    'capabilities' => new stdClass(),
]]);
$init = $receive();
echo "initialize: ", json_encode($init['result']['serverInfo'] ?? null), "\n";

$send(['jsonrpc' => '2.0', 'method' => 'initialized', 'params' => new stdClass()]);

$text = <<<'PHP'
<?php

use App\Models\User;
use Illuminate\Support\Facades\Cache;

$user = new User();
User::cre
User::create([]);
$user->notifications
Cache::ge
config('app.na
User::where('nope', 1);
validate(['email' => 'requi
use App\Models\
__('hel
$this->authorize('upd
PHP;

$uri = 'file://' . $project . '/test.php';
$send(['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => [
    'textDocument' => ['uri' => $uri, 'languageId' => 'php', 'version' => 1, 'text' => $text],
]]);

$published = null;
for ($i = 0; $i < 20; $i++) {
    $message = $receive();
    if ($message === null) {
        break;
    }
    if (($message['method'] ?? '') === 'textDocument/publishDiagnostics' && ($message['params']['uri'] ?? '') === $uri) {
        $published = $message;
        break;
    }
}
$diagnostics = $published['params']['diagnostics'] ?? [];
echo "diagnostics      -> ", count($diagnostics), ': ',
    implode(' | ', array_map(static fn (array $d): string => ($d['code'] ?? '?') . ' ' . $d['message'], $diagnostics)), "\n";

$completion = static function (int $line, int $character) use ($request, $uri): array {
    $response = $request(['jsonrpc' => '2.0', 'method' => 'textDocument/completion', 'params' => [
        'textDocument' => ['uri' => $uri],
        'position' => ['line' => $line, 'character' => $character],
    ]]);
    $items = $response['result'] ?? [];

    return array_map(static fn (array $item): string => $item['label'], $items);
};

$hover = static function (int $line, int $character) use ($request, $uri): ?array {
    $response = $request(['jsonrpc' => '2.0', 'method' => 'textDocument/hover', 'params' => [
        'textDocument' => ['uri' => $uri],
        'position' => ['line' => $line, 'character' => $character],
    ]]);

    return $response['result'] ?? null;
};

$show = static function (string $label, array $items): void {
    echo str_pad($label, 18), '-> ', count($items), ': ', implode(', ', array_slice($items, 0, 5)), "\n";
};
$show('User::cre', $completion(6, 9));
$show('$user->notif', $completion(8, 20));
$show('Cache::ge', $completion(9, 9));
$show("config('app.na", $completion(10, 14));
$show("rules 'requi", $completion(12, 27));
$show('use App\\Models\\', $completion(13, 15));
$show('translation', $completion(14, 7));
$show('policy ability', $completion(15, 21));
$h = $hover(7, 8);
echo "hover User::create -> ", isset($h['contents']['value']) ? str_replace("\n", ' | ', $h['contents']['value']) : 'null', "\n";

$definition = $request(['jsonrpc' => '2.0', 'method' => 'textDocument/definition', 'params' => [
    'textDocument' => ['uri' => $uri],
    'position' => ['line' => 7, 'character' => 8],
]]);
$location = $definition['result'] ?? null;
echo "definition User::create -> ", $location ? ($location['uri'] . ':' . ($location['range']['start']['line'] + 1)) : 'null', "\n";

$relation = $request(['jsonrpc' => '2.0', 'method' => 'textDocument/definition', 'params' => [
    'textDocument' => ['uri' => $uri],
    'position' => ['line' => 8, 'character' => 13],
]]);
$relationLocation = $relation['result'] ?? null;
echo "definition relation  -> ", $relationLocation ? ($relationLocation['uri'] . ':' . ($relationLocation['range']['start']['line'] + 1)) : 'null', "\n";

$modelPath = $project . '/app/Models/User.php';
if (is_file($modelPath)) {
    $modelUri = 'file://' . $modelPath;
    $send(['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => [
        'textDocument' => ['uri' => $modelUri, 'languageId' => 'php', 'version' => 1, 'text' => file_get_contents($modelPath)],
    ]]);
    $send(['jsonrpc' => '2.0', 'id' => 50, 'method' => 'textDocument/codeAction', 'params' => [
        'textDocument' => ['uri' => $modelUri],
        'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => 0]],
        'context' => ['diagnostics' => []],
    ]]);
    $response = null;
    for ($i = 0; $i < 12; $i++) {
        $message = $receive();
        if (($message['id'] ?? null) === 50) {
            $response = $message;
            break;
        }
    }
    $titles = array_map(static fn (array $action): string => $action['title'], $response['result'] ?? []);
    echo "code action      -> ", implode(', ', $titles), "\n";
}

$cacheHome = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') . '/.cache');
$cache = $cacheHome . '/laravel-lsp/' . md5($project) . '.json';
$symbols = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
$route = null;
foreach ($symbols['endpoints'] ?? [] as $candidate) {
    $action = (string) ($candidate['action'] ?? '');
    if (!str_contains($action, '@')) {
        continue;
    }
    [$candidateClass] = explode('@', $action, 2);
    if (isset($symbols['controllers'][$candidateClass])) {
        $route = $candidate;
        break;
    }
}
if ($route !== null) {
    $routeData = $route;
    [$controllerClass, $controllerMethod] = explode('@', (string) $routeData['action'], 2);
    $controllerPath = $symbols['controllers'][$controllerClass]['file'] ?? null;
    if ($controllerPath !== null && is_file($controllerPath)) {
        $controllerText = (string) file_get_contents($controllerPath);
        $controllerUri = 'file://' . $controllerPath;
        $send(['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => [
            'textDocument' => ['uri' => $controllerUri, 'languageId' => 'php', 'version' => 1, 'text' => $controllerText],
        ]]);
        $lines = preg_split('/\R/', $controllerText) ?: [];
        $methodLine = null;
        foreach ($lines as $i => $candidateLine) {
            if (preg_match('/function\s+' . preg_quote($controllerMethod, '/') . '\s*\(/', $candidateLine)) {
                $methodLine = $i;
                break;
            }
        }
        if ($methodLine !== null) {
            $character = (int) strpos($lines[$methodLine], $controllerMethod) + 2;
            $waitFor = static function (int $id) use ($receive): ?array {
                for ($i = 0; $i < 20; $i++) {
                    $message = $receive();
                    if ($message === null) {
                        return null;
                    }
                    if (($message['id'] ?? null) === $id) {
                        return $message;
                    }
                }

                return null;
            };

            $send(['jsonrpc' => '2.0', 'id' => 60, 'method' => 'textDocument/inlayHint', 'params' => [
                'textDocument' => ['uri' => $controllerUri],
                'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 9999, 'character' => 0]],
            ]]);
            $hints = $waitFor(60)['result'] ?? [];
            echo "inlay hints -> ", count($hints), ': ', implode(' / ', array_slice(array_column($hints, 'label'), 0, 3)), "\n";

            $send(['jsonrpc' => '2.0', 'id' => 61, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => $controllerUri],
                'position' => ['line' => $methodLine, 'character' => $character],
            ]]);
            $controllerHover = $waitFor(61)['result'] ?? null;
            echo "hover controller -> ", isset($controllerHover['contents']['value']) ? str_replace("\n", ' | ', $controllerHover['contents']['value']) : 'null', "\n";

            $send(['jsonrpc' => '2.0', 'id' => 62, 'method' => 'textDocument/definition', 'params' => [
                'textDocument' => ['uri' => $controllerUri],
                'position' => ['line' => $methodLine, 'character' => $character],
            ]]);
            $controllerDefinition = $waitFor(62)['result'] ?? null;
            echo "definition controller -> ", $controllerDefinition ? ($controllerDefinition['uri'] . ':' . ($controllerDefinition['range']['start']['line'] + 1)) : 'null', "\n";

            $requestLine = null;
            $requestCharacter = 0;
            foreach ($lines as $i => $candidateLine) {
                if (preg_match('/\$request->(?:input|get|post|has|filled|string|integer|boolean|date|array)\(\s*\'([^\']*)/', $candidateLine, $requestMatch, PREG_OFFSET_CAPTURE)) {
                    $requestLine = $i;
                    $requestCharacter = $requestMatch[1][1] + strlen($requestMatch[1][0]);
                    break;
                }
                if (preg_match('/\$request->([A-Za-z0-9_]+)(?![\w(])/', $candidateLine, $requestMatch, PREG_OFFSET_CAPTURE)) {
                    $requestLine = $i;
                    $requestCharacter = $requestMatch[1][1] + strlen($requestMatch[1][0]);
                    break;
                }
            }
            if ($requestLine !== null) {
                $send(['jsonrpc' => '2.0', 'id' => 63, 'method' => 'textDocument/completion', 'params' => [
                    'textDocument' => ['uri' => $controllerUri],
                    'position' => ['line' => $requestLine, 'character' => $requestCharacter],
                ]]);
                $requestCompletion = $waitFor(63)['result'] ?? [];
                echo "request fields -> ", implode(', ', array_slice(array_column($requestCompletion, 'label'), 0, 6)), "\n";
            }
        }
    }
}

$bladeUri = 'file://' . $project . '/probe.blade.php';
$send(['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => [
    'textDocument' => ['uri' => $bladeUri, 'languageId' => 'Blade', 'version' => 1, 'text' => "@fo\n"],
]]);
$blade = $request(['jsonrpc' => '2.0', 'method' => 'textDocument/completion', 'params' => [
    'textDocument' => ['uri' => $bladeUri],
    'position' => ['line' => 0, 'character' => 3],
]]);
$bladeLabels = array_column($blade['result'] ?? [], 'label');
echo "blade @fo        -> ", count($bladeLabels), ': ', implode(', ', array_slice($bladeLabels, 0, 5)), "\n";

$send(['jsonrpc' => '2.0', 'id' => 99, 'method' => 'shutdown']);
$receive();
$send(['jsonrpc' => '2.0', 'method' => 'exit']);

proc_terminate($process);
