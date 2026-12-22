<?php

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

require __DIR__ . '/../src/Proxy.php';

use LaravelLsp\Proxy;

$tmpDir = '/tmp/opencode';
if (!is_dir($tmpDir)) {
    @mkdir($tmpDir, 0777, true);
}

$failures = [];
$phpErrors = [];

set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$phpErrors): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    $phpErrors[] = $message . ' at ' . $file . ':' . $line;

    return true;
});

function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures[] = $message;
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
    }
}

function checkSame(mixed $expected, mixed $actual, string $message): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures[] = $message;
        fwrite(
            STDERR,
            'FAIL: ' . $message . "\n  expected: " . var_export($expected, true)
            . "\n  actual:   " . var_export($actual, true) . "\n"
        );
    }
}

function restoreEnv(string $name, string|false $value): void
{
    if ($value === false) {
        putenv($name);
    } else {
        putenv($name . '=' . $value);
    }
}

function logEntries(string $logFile): array
{
    if (!is_file($logFile)) {
        return [];
    }
    $raw = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($raw)) {
        return [];
    }
    $entries = [];
    foreach ($raw as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $entries[] = $decoded;
        }
    }

    return $entries;
}

$fakeSource = <<<'PHP'
<?php
declare(strict_types=1);
error_reporting(E_ALL);

$logPath = __LOG_PATH__;
$notifications = [];

function fakeLog(string $path, array $data): void
{
    @file_put_contents(
        $path,
        json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

function fakeRead($in): ?array
{
    $length = null;
    while (($line = fgets($in)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($line === '') {
            break;
        }
        $parts = explode(':', $line, 2);
        if (count($parts) === 2 && strtolower(trim($parts[0])) === 'content-length') {
            $length = (int) trim($parts[1]);
        }
    }
    if ($length === null) {
        return null;
    }
    $body = '';
    while (strlen($body) < $length) {
        $chunk = fread($in, $length - strlen($body));
        if ($chunk === false || $chunk === '') {
            return null;
        }
        $body .= $chunk;
    }
    $decoded = json_decode($body, true);

    return is_array($decoded) ? $decoded : null;
}

function fakeWrite($out, array $msg): void
{
    $json = json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    fwrite($out, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
    fflush($out);
}

function fakeWriteSlow($out, array $msg): void
{
    $json = json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $frame = 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json;
    $len = strlen($frame);
    for ($offset = 0; $offset < $len; $offset += 4096) {
        fwrite($out, substr($frame, $offset, 4096));
        fflush($out);
        usleep(1000);
    }
}

function fakeWriteSplitHeader($out, array $msg): void
{
    $json = json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    fwrite($out, 'Content-Length: ' . strlen($json) . "\r\n\r\n");
    fflush($out);
    usleep(40000);
    fwrite($out, $json);
    fflush($out);
}

function fakeRequestClient($in, $out, array $msg, string $logPath): ?array
{
    fakeLog($logPath, ['event' => 'server_request_sent', 'id' => $msg['id'], 'method' => $msg['method']]);
    fakeWrite($out, $msg);
    $id = $msg['id'];
    while (($reply = fakeRead($in)) !== null) {
        fakeLog($logPath, ['event' => 'recv', 'message' => $reply]);
        if (($reply['method'] ?? null) === null && ($reply['id'] ?? null) === $id) {
            return $reply;
        }
    }

    return null;
}

fakeLog($logPath, ['event' => 'pid', 'pid' => getmypid()]);

while (($msg = fakeRead(STDIN)) !== null) {
    fakeLog($logPath, ['event' => 'recv', 'message' => $msg]);
    $method = $msg['method'] ?? null;
    $id = $msg['id'] ?? null;
    $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

    if ($method === null) {
        continue;
    }

    if ($id === null) {
        $notifications[] = ['method' => $method, 'params' => $params];
        if ($method === 'exit') {
            fakeLog($logPath, ['event' => 'exit']);
            exit(0);
        }
        continue;
    }

    switch ($method) {
        case 'initialize':
            fakeWrite(STDOUT, [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => ['capabilities' => ['hoverProvider' => true]],
            ]);
            break;
        case 'shutdown':
            fakeWrite(STDOUT, ['jsonrpc' => '2.0', 'id' => $id, 'result' => null]);
            break;
        case 'test/ping':
            fakeWrite(STDOUT, [
                'jsonrpc' => '2.0',
                'method' => 'window/logMessage',
                'params' => ['type' => 4, 'message' => 'noisy log'],
            ]);
            fakeWrite(STDOUT, [
                'jsonrpc' => '2.0',
                'method' => '$/progress',
                'params' => ['token' => 'tok', 'value' => ['kind' => 'begin']],
            ]);
            fakeWrite(STDOUT, [
                'jsonrpc' => '2.0',
                'method' => 'window/showMessage',
                'params' => ['type' => 3, 'message' => 'useful message'],
            ]);
            fakeWrite(STDOUT, ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['pong' => true, 'echo' => $params]]);
            break;
        case 'test/echo':
            fakeWrite(STDOUT, [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => ['params' => $params, 'notifications' => $notifications],
            ]);
            break;
        case 'test/triggerConfig':
            $config = fakeRequestClient(STDIN, STDOUT, [
                'jsonrpc' => '2.0',
                'id' => 'cfg-1',
                'method' => 'workspace/configuration',
                'params' => ['items' => [['section' => 'a'], ['section' => 'b'], ['section' => 'c']]],
            ], $logPath);
            $register = fakeRequestClient(STDIN, STDOUT, [
                'jsonrpc' => '2.0',
                'id' => 'reg-1',
                'method' => 'client/registerCapability',
                'params' => ['registrations' => []],
            ], $logPath);
            $edit = fakeRequestClient(STDIN, STDOUT, [
                'jsonrpc' => '2.0',
                'id' => 'edit-1',
                'method' => 'workspace/applyEdit',
                'params' => ['edit' => []],
            ], $logPath);
            $other = fakeRequestClient(STDIN, STDOUT, [
                'jsonrpc' => '2.0',
                'id' => 'other-1',
                'method' => 'custom/ask',
                'params' => [],
            ], $logPath);
            fakeWrite(STDOUT, [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'config' => $config,
                    'register' => $register,
                    'edit' => $edit,
                    'other' => $other,
                ],
            ]);
            break;
        case 'test/triggerDiag':
            $count = isset($params['count']) && is_int($params['count']) ? $params['count'] : 2;
            $diagnostics = [];
            for ($i = 0; $i < $count; $i++) {
                $diagnostics[] = [
                    'range' => [
                        'start' => ['line' => $i, 'character' => 0],
                        'end' => ['line' => $i, 'character' => 2],
                    ],
                    'message' => 'fake diag ' . ($i + 1),
                    'severity' => 2,
                    'source' => 'phpactor',
                ];
            }
            fakeWrite(STDOUT, [
                'jsonrpc' => '2.0',
                'method' => 'textDocument/publishDiagnostics',
                'params' => ['uri' => 'file:///tmp/fake-diag.php', 'diagnostics' => $diagnostics],
            ]);
            fakeWrite(STDOUT, ['jsonrpc' => '2.0', 'id' => $id, 'result' => true]);
            break;
        case 'test/partial':
            fakeWriteSplitHeader(STDOUT, ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['split' => true]]);
            break;
        case 'test/large':
            $unit = "héllo-日本語-🙂";
            $text = str_repeat($unit, 14000);
            fakeWriteSlow(STDOUT, [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => ['text' => $text, 'size' => strlen($text)],
            ]);
            break;
        case 'test/exit':
            if (($params['respond'] ?? false) === true) {
                fakeWrite(STDOUT, ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['bye' => true]]);
            }
            fakeLog($logPath, ['event' => 'exiting']);
            exit(0);
        default:
            fakeWrite(STDOUT, ['jsonrpc' => '2.0', 'id' => $id, 'result' => null]);
    }
}

fakeLog($logPath, ['event' => 'stdin_eof']);
exit(0);
PHP;

$fakeFile = tempnam($tmpDir, 'fake-phpactor-');
if ($fakeFile === false) {
    fwrite(STDERR, "cannot create fake phpactor file\n");
    exit(1);
}
$logFile = $fakeFile . '.log';
@unlink($logFile);
file_put_contents($fakeFile, str_replace('__LOG_PATH__', var_export($logFile, true), $fakeSource));
chmod($fakeFile, 0755);

$originalPhpactor = getenv('LARAVEL_LSP_PHPACTOR');
$originalProxy = getenv('LARAVEL_LSP_PROXY');
$originalHome = getenv('HOME');
$originalPath = getenv('PATH');

putenv('LARAVEL_LSP_PROXY=1');
putenv('LARAVEL_LSP_PHPACTOR=' . $fakeFile);

checkSame($fakeFile, Proxy::findBinary(), 'findBinary uses LARAVEL_LSP_PHPACTOR');

// Fallback chain returns null when nothing exists.
putenv('LARAVEL_LSP_PHPACTOR=/nonexistent/phpactor');
putenv('HOME=/nonexistent-home-' . getmypid());
putenv('PATH=/nonexistent-bin');
checkSame(null, Proxy::findBinary(), 'findBinary returns null when no binary found');
restoreEnv('LARAVEL_LSP_PHPACTOR', $originalPhpactor);
restoreEnv('HOME', $originalHome);
restoreEnv('PATH', $originalPath);
putenv('LARAVEL_LSP_PHPACTOR=' . $fakeFile);

// Disabled proxy.
putenv('LARAVEL_LSP_PROXY=0');
$disabledProxy = new Proxy(static function (array $message): void {}, static function (string $uri, array $diagnostics): void {});
$disabledStart = $disabledProxy->start(['capabilities' => []]);
check($disabledStart === false, 'start returns false when LARAVEL_LSP_PROXY=0');
check(!$disabledProxy->isReady(), 'disabled proxy is not ready');
check($disabledProxy->stream() === null, 'disabled proxy has no stream');
$disabledProxy->stop();
putenv('LARAVEL_LSP_PROXY=1');

$clientMessages = [];
$diagCalls = [];
$proxy = new Proxy(
    static function (array $message) use (&$clientMessages): void {
        $clientMessages[] = $message;
    },
    static function (string $uri, array $diagnostics) use (&$diagCalls): void {
        $diagCalls[] = [$uri, $diagnostics];
    }
);

$findClient = static function (callable $predicate) use (&$clientMessages): ?array {
    foreach ($clientMessages as $message) {
        if ($predicate($message)) {
            return $message;
        }
    }

    return null;
};
$pump = static function (callable $done, float $timeout = 5.0) use ($proxy): bool {
    $deadline = microtime(true) + $timeout;
    do {
        $proxy->drain();
        if ($done()) {
            return true;
        }
        usleep(2000);
    } while (microtime(true) < $deadline);

    return $done();
};

check($proxy->start(['processId' => getmypid(), 'capabilities' => []]) === true, 'start returns true');
check($proxy->isReady(), 'proxy is ready after start');
check(is_resource($proxy->stream()), 'stream returns a resource when ready');

// Forwarded request keeps its id and its response goes to the client callback.
check($proxy->request(101, 'test/ping', ['x' => 1]) === true, 'forwarded request accepted');
$gotPing = $pump(static function () use ($findClient): bool {
    return $findClient(static fn (array $m): bool => ($m['id'] ?? null) === 101) !== null;
});
check($gotPing, 'forwarded request response reached client callback');
$pingResponse = $findClient(static fn (array $m): bool => ($m['id'] ?? null) === 101);
check(is_array($pingResponse), 'forwarded response is an array');
checkSame(true, $pingResponse['result']['pong'] ?? null, 'forwarded ping result');
checkSame(['x' => 1], $pingResponse['result']['echo'] ?? null, 'forwarded ping params echoed');
checkSame('2.0', $pingResponse['jsonrpc'] ?? null, 'forwarded response has jsonrpc');

// String ids work too.
check($proxy->request('str-id-1', 'test/ping', []) === true, 'string id request accepted');
$gotStringPing = $pump(static function () use ($findClient): bool {
    return $findClient(static fn (array $m): bool => ($m['id'] ?? null) === 'str-id-1') !== null;
});
check($gotStringPing, 'string id response reached client callback');

// Noisy notifications are dropped, useful ones are forwarded.
check(
    $findClient(static fn (array $m): bool => in_array($m['method'] ?? null, ['window/logMessage', '$/progress'], true)) === null,
    'logMessage and progress notifications are not forwarded'
);
$showMessage = $findClient(static fn (array $m): bool => ($m['method'] ?? null) === 'window/showMessage');
check($showMessage !== null, 'window/showMessage notification is forwarded');
checkSame('useful message', $showMessage['params']['message'] ?? null, 'showMessage payload intact');

// Internal request response is buffered and never sent to client.
check($proxy->requestInternal(424242, 'test/ping', ['internal' => true]) === true, 'internal request accepted');
$internal = $proxy->waitFor(424242, 5.0);
check(is_array($internal), 'waitFor returned internal response');
checkSame(424242, $internal['id'] ?? null, 'internal response id preserved');
checkSame('2.0', $internal['jsonrpc'] ?? null, 'internal response has jsonrpc');
checkSame(true, $internal['result']['pong'] ?? null, 'internal ping result');
checkSame(['internal' => true], $internal['result']['echo'] ?? null, 'internal ping params');
checkSame($internal, $proxy->waitFor(424242, 0.1), 'waitFor returns buffered response again');

check($proxy->requestInternal(424243, 'test/ping', []) === true, 'second internal request accepted');
$internal2 = $proxy->waitFor(424243, 5.0);
check(is_array($internal2) && ($internal2['id'] ?? null) === 424243, 'second internal response buffered');
checkSame([], $internal2['result']['echo'] ?? null, 'empty params internal request works');

$pump(static fn (): bool => false, 0.05);
$leakedInternal = false;
foreach ($clientMessages as $message) {
    if (in_array($message['id'] ?? null, [424242, 424243], true)) {
        $leakedInternal = true;
    }
}
check(!$leakedInternal, 'internal responses are not sent to client');

// waitFor times out in a bounded way for an unknown id.
$t0 = microtime(true);
$unknown = $proxy->waitFor(999999, 0.15);
$unknownElapsed = microtime(true) - $t0;
check($unknown === null, 'waitFor unknown id returns null');
check($unknownElapsed >= 0.12 && $unknownElapsed < 1.0, 'waitFor timeout is bounded');

// Client notifications are forwarded to phpactor.
$proxy->notify('textDocument/didOpen', [
    'textDocument' => [
        'uri' => 'file:///tmp/a.php',
        'languageId' => 'php',
        'version' => 1,
        'text' => "<?php\n",
    ],
]);
$proxy->notify('test/custom', ['a' => 1]);
check($proxy->requestInternal(424244, 'test/echo', ['tag' => 'hello']) === true, 'echo request accepted');
$echo = $proxy->waitFor(424244, 5.0);
check(is_array($echo), 'echo response arrived');
checkSame(['tag' => 'hello'], $echo['result']['params'] ?? null, 'echo response params');
$seenNotifications = $echo['result']['notifications'] ?? [];
$seenInitialized = false;
$seenDidOpen = false;
$seenCustom = false;
if (is_array($seenNotifications)) {
    foreach ($seenNotifications as $notification) {
        $m = $notification['method'] ?? '';
        if ($m === 'initialized') {
            $seenInitialized = true;
        }
        if ($m === 'textDocument/didOpen'
            && ($notification['params']['textDocument']['uri'] ?? '') === 'file:///tmp/a.php'
            && ($notification['params']['textDocument']['languageId'] ?? '') === 'php'
        ) {
            $seenDidOpen = true;
        }
        if ($m === 'test/custom' && ($notification['params']['a'] ?? null) === 1) {
            $seenCustom = true;
        }
    }
}
check($seenInitialized, 'initialized notification reached phpactor');
check($seenDidOpen, 'didOpen notification forwarded to phpactor');
check($seenCustom, 'custom notification forwarded to phpactor');

// phpactor -> client requests are answered inside the proxy and never leaked.
check($proxy->requestInternal(424245, 'test/triggerConfig', []) === true, 'triggerConfig request accepted');
$configResponse = $proxy->waitFor(424245, 5.0);
check(is_array($configResponse), 'triggerConfig response arrived');
$configResult = $configResponse['result'] ?? [];
$configReply = $configResult['config'] ?? null;
$registerReply = $configResult['register'] ?? null;
$editReply = $configResult['edit'] ?? null;
$otherReply = $configResult['other'] ?? null;
check(is_array($configReply) && array_key_exists('result', $configReply), 'configuration request was answered');
checkSame([null, null, null], $configReply['result'] ?? null, 'workspace/configuration returns nulls per item');
checkSame('2.0', $configReply['jsonrpc'] ?? null, 'configuration response has jsonrpc');
checkSame('cfg-1', $configReply['id'] ?? null, 'configuration response keeps id');
check(is_array($registerReply) && array_key_exists('result', $registerReply), 'registerCapability request was answered');
checkSame(null, $registerReply['result'] ?? null, 'registerCapability answered with null');
check(is_array($editReply) && array_key_exists('result', $editReply), 'applyEdit request was answered');
checkSame(null, $editReply['result'] ?? null, 'applyEdit answered with null');
check(is_array($otherReply) && array_key_exists('result', $otherReply), 'unknown server request was answered');
checkSame(null, $otherReply['result'] ?? null, 'unknown server request answered with null');
foreach (['cfg-1', 'reg-1', 'edit-1', 'other-1'] as $serverId) {
    $leaked = $findClient(static fn (array $m): bool => ($m['id'] ?? null) === $serverId);
    check($leaked === null, 'server request ' . $serverId . ' not leaked to client');
}
foreach ($clientMessages as $message) {
    $method = $message['method'] ?? null;
    check(
        !in_array($method, ['workspace/configuration', 'client/registerCapability', 'workspace/applyEdit', 'custom/ask'], true),
        'server request method not forwarded to client: ' . (string) $method
    );
}

// Diagnostics are stored per uri and delivered to the callback.
check($proxy->requestInternal(424246, 'test/triggerDiag', []) === true, 'triggerDiag accepted');
$diagResponse = $proxy->waitFor(424246, 5.0);
check(is_array($diagResponse) && ($diagResponse['result'] ?? null) === true, 'triggerDiag response arrived');
$storedDiagnostics = $proxy->diagnostics('file:///tmp/fake-diag.php');
checkSame(2, count($storedDiagnostics), 'diagnostics stored for uri');
checkSame('fake diag 1', $storedDiagnostics[0]['message'] ?? null, 'stored diagnostic content');
checkSame([], $proxy->diagnostics('file:///tmp/none.php'), 'unknown uri has empty diagnostics');
check(count($diagCalls) >= 1, 'diagnostics callback called');
$lastDiagCall = end($diagCalls);
checkSame('file:///tmp/fake-diag.php', $lastDiagCall[0] ?? null, 'diagnostics callback uri');
checkSame(2, count($lastDiagCall[1] ?? []), 'diagnostics callback list');
checkSame('fake diag 2', $lastDiagCall[1][1]['message'] ?? null, 'diagnostics callback content');

// Latest diagnostics replace previous ones for the same uri.
check($proxy->requestInternal(424247, 'test/triggerDiag', ['count' => 1]) === true, 'second triggerDiag accepted');
$diagResponse2 = $proxy->waitFor(424247, 5.0);
check(is_array($diagResponse2), 'second triggerDiag response arrived');
checkSame(1, count($proxy->diagnostics('file:///tmp/fake-diag.php')), 'diagnostics replaced with latest list');
checkSame(1, count($diagCalls[count($diagCalls) - 1][1] ?? []), 'callback got latest list');

// Partial frame (header and body split by a delay).
check($proxy->requestInternal(424248, 'test/partial', []) === true, 'partial request accepted');
$partial = $proxy->waitFor(424248, 5.0);
check(is_array($partial), 'partial frame response arrived');
checkSame(true, $partial['result']['split'] ?? null, 'partial frame parsed');

// Large message (multi-byte UTF-8, hundreds of KB, written in chunks).
check($proxy->requestInternal(424249, 'test/large', []) === true, 'large request accepted');
$large = $proxy->waitFor(424249, 10.0);
check(is_array($large), 'large response arrived');
$largeText = $large['result']['text'] ?? '';
check(is_string($largeText), 'large text is a string');
checkSame((int) ($large['result']['size'] ?? -1), strlen($largeText), 'large text byte size matches');
check(strlen($largeText) > 250000, 'large text is actually large');
check(str_contains($largeText, '日本語-🙂'), 'multi-byte UTF-8 preserved in large message');

// drain() is fast when idle (never blocks).
$t0 = microtime(true);
for ($i = 0; $i < 20; $i++) {
    $proxy->drain();
}
$idleDrain = microtime(true) - $t0;
check($idleDrain < 0.1, 'idle drain is fast (' . round($idleDrain * 1000, 2) . 'ms for 20 calls)');

// stop() shuts down, cleans up, and is idempotent.
$t0 = microtime(true);
$proxy->stop();
$stopElapsed = microtime(true) - $t0;
check($stopElapsed < 4.0, 'stop is bounded (' . round($stopElapsed, 2) . 's)');
check(!$proxy->isReady(), 'not ready after stop');
check($proxy->stream() === null, 'stream is null after stop');
check($proxy->request(102, 'test/ping', []) === false, 'request returns false after stop');
$proxy->notify('test/afterStop', []);
check($proxy->waitFor(424242, 0.1) === null, 'waitFor returns null after stop');
$proxy->stop();
check(!$proxy->isReady(), 'second stop is safe');

$log = logEntries($logFile);
$shutdownSeen = false;
$pid = null;
foreach ($log as $entry) {
    if (($entry['event'] ?? '') === 'pid' && is_int($entry['pid'] ?? null)) {
        $pid = $entry['pid'];
    }
    if (($entry['event'] ?? '') === 'recv' && (($entry['message']['method'] ?? '') === 'shutdown')) {
        $shutdownSeen = true;
    }
}
check($shutdownSeen, 'shutdown request was sent to phpactor');
if (is_int($pid) && is_dir('/proc')) {
    check(!file_exists('/proc/' . $pid), 'phpactor process was cleaned up');
}

// Crash path: pending waitFor returns null, isReady becomes false, no warnings.
file_put_contents($logFile, '');
$client2 = [];
$proxy2 = new Proxy(
    static function (array $message) use (&$client2): void {
        $client2[] = $message;
    },
    static function (string $uri, array $diagnostics): void {}
);
check($proxy2->start(['capabilities' => []]) === true, 'second session starts');
check($proxy2->requestInternal(555, 'test/exit', ['respond' => false]) === true, 'exit request accepted');
$t0 = microtime(true);
$crashWait = $proxy2->waitFor(555, 2.0);
$crashElapsed = microtime(true) - $t0;
check($crashWait === null, 'pending waitFor returns null when phpactor exits');
check($crashElapsed < 1.5, 'crash detected promptly (' . round($crashElapsed, 3) . 's)');
check(!$proxy2->isReady(), 'not ready after crash');
check($proxy2->stream() === null, 'stream null after crash');
check($proxy2->request(556, 'test/ping', []) === false, 'request false after crash');
$proxy2->notify('probe/afterCrash', ['x' => 1]);
check($proxy2->waitFor(557, 0.05) === null, 'waitFor null after crash');
$proxy2->stop();
check(!$proxy2->isReady(), 'stop after crash is safe');

// Broken pipe while still marked ready: write fails cleanly without warnings.
file_put_contents($logFile, '');
$client3 = [];
$proxy3 = new Proxy(
    static function (array $message) use (&$client3): void {
        $client3[] = $message;
    },
    static function (string $uri, array $diagnostics): void {}
);
check($proxy3->start(['capabilities' => []]) === true, 'third session starts');
check($proxy3->requestInternal(777, 'test/exit', ['respond' => false]) === true, 'exit request accepted for broken pipe');
$deadline = microtime(true) + 3.0;
while (microtime(true) < $deadline) {
    $rawLog = (string) @file_get_contents($logFile);
    if (str_contains($rawLog, '"exiting"')) {
        break;
    }
    usleep(5000);
}
usleep(150000);
check($proxy3->isReady(), 'proxy still marked ready before drain notices exit');
$t0 = microtime(true);
$sentOnDeadPipe = $proxy3->request(888, 'test/ping', ['probe' => true]);
$pipeElapsed = microtime(true) - $t0;
check($sentOnDeadPipe === false, 'request returns false when pipe is broken');
check($pipeElapsed < 0.5, 'broken pipe write is detected quickly');
check(!$proxy3->isReady(), 'not ready after broken pipe');
check($proxy3->request(889, 'test/ping', []) === false, 'later request returns false');
$proxy3->notify('probe/afterBrokenPipe', ['a' => 1]);
$proxy3->stop();

// Optional quick check against the real phpactor, if installed.
$realPhar = (getenv('HOME') ?: '') . '/.local/share/zed/extensions/work/php/phpactor-2026.11.22.0/phpactor.phar';
$runReal = getenv('PROXY_TEST_REAL') !== '0';
if ($runReal && is_file($realPhar) && class_exists('Phar')) {
    putenv('LARAVEL_LSP_PHPACTOR=' . $realPhar);
    $realProject = $tmpDir . '/proxy-real-' . getmypid() . '-' . bin2hex(random_bytes(3));
    @mkdir($realProject, 0777, true);
    file_put_contents($realProject . '/composer.json', '{"name":"proxy/test","autoload":{"psr-4":{"App\\\\":"app/"}}}');
    @mkdir($realProject . '/app', 0777, true);
    $realClient = [];
    $realDiag = [];
    $realProxy = new Proxy(
        static function (array $message) use (&$realClient): void {
            $realClient[] = $message;
        },
        static function (string $uri, array $diagnostics) use (&$realDiag): void {
            $realDiag[] = [$uri, $diagnostics];
        },
        $realProject
    );
    $t0 = microtime(true);
    $realStarted = $realProxy->start([
        'processId' => getmypid(),
        'rootUri' => 'file://' . $realProject,
        'capabilities' => [],
        'workspaceFolders' => [['uri' => 'file://' . $realProject, 'name' => 'proxy-real']],
    ]);
    $realStartElapsed = microtime(true) - $t0;
    if ($realStarted) {
        check($realProxy->isReady(), 'real phpactor proxy ready');
        $realProxy->notify('textDocument/didOpen', [
            'textDocument' => [
                'uri' => 'file://' . $realProject . '/app/Hello.php',
                'languageId' => 'php',
                'version' => 1,
                'text' => "<?php\n\nnamespace App;\n\nclass Hello\n{\n    public function world(): string\n    {\n        return 'hi';\n    }\n}\n",
            ],
        ]);
        $realProxy->requestInternal(31337, 'textDocument/documentSymbol', [
            'textDocument' => ['uri' => 'file://' . $realProject . '/app/Hello.php'],
        ]);
        $symbolResp = $realProxy->waitFor(31337, 6.0);
        fwrite(STDOUT, 'real phpactor: started in ' . round($realStartElapsed, 2) . 's, documentSymbol '
            . ($symbolResp !== null ? 'ok' : 'timed out') . "\n");
        $realStop = microtime(true);
        $realProxy->stop();
        if (microtime(true) - $realStop > 4.5) {
            fwrite(STDOUT, "real phpactor stop was slow\n");
        }
    } else {
        fwrite(STDOUT, 'real phpactor: start failed/skipped after ' . round($realStartElapsed, 2) . "s\n");
    }
    foreach (glob($realProject . '/*') ?: [] as $entry) {
        if (is_file($entry)) {
            @unlink($entry);
        }
    }
    @rmdir($realProject . '/app');
    @rmdir($realProject);
    putenv('LARAVEL_LSP_PHPACTOR=' . $fakeFile);
} elseif (!$runReal) {
    fwrite(STDOUT, "real phpactor check skipped (PROXY_TEST_REAL=0)\n");
} else {
    fwrite(STDOUT, "real phpactor check skipped (not installed)\n");
}

restoreEnv('LARAVEL_LSP_PHPACTOR', $originalPhpactor);
restoreEnv('LARAVEL_LSP_PROXY', $originalProxy);
restoreEnv('HOME', $originalHome);
restoreEnv('PATH', $originalPath);

@unlink($logFile);
@unlink($fakeFile);

foreach ($phpErrors as $phpError) {
    $failures[] = 'PHP warning/notice: ' . $phpError;
    fwrite(STDERR, 'FAIL: PHP warning/notice: ' . $phpError . "\n");
}

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " proxy test failure(s)\n");
    exit(1);
}

fwrite(STDOUT, "all good\n");
exit(0);
