<?php

declare(strict_types=1);

namespace LaravelLsp;

/**
 * Standalone JSON-RPC proxy in front of phpactor.
 *
 * Owns the phpactor process, performs the LSP handshake, forwards requests and
 * notifications from the editor, answers phpactor -> client requests itself,
 * buffers internal requests for bounded synchronous waits, and keeps the latest
 * diagnostics published by phpactor.
 */
final class Proxy
{
    private const MAX_HEADER_BYTES = 65536;
    private const MAX_BODY_BYTES = 134217728;

    /** @var callable(array):void */
    private $sendToClient;

    /** @var callable(string, array):void */
    private $onForeignDiagnostics;

    private ?string $project;

    /** @var list<string>|null explicit server command, overriding phpactor discovery */
    private ?array $command;

    /** @var resource|null */
    private $process = null;

    /** @var resource|null */
    private $stdin = null;

    /** @var resource|null */
    private $stdout = null;

    private bool $ready = false;
    private bool $dead = false;
    private bool $eof = false;
    private string $buffer = '';
    private int $nextInternalId = 1000000000;

    /** @var array<string, true> */
    private array $forwarded = [];

    /** @var array<string, true> */
    private array $internalPending = [];

    /** @var array<string, array> */
    private array $internalResponses = [];

    /** @var array<string, array> */
    private array $diagnostics = [];

    /**
     * @param callable(array):void $sendToClient
     * @param callable(string, array):void $onForeignDiagnostics
     * @param list<string>|null $command run this server command instead of phpactor
     */
    public function __construct(callable $sendToClient, callable $onForeignDiagnostics, ?string $project = null, ?array $command = null)
    {
        $this->sendToClient = $sendToClient;
        $this->onForeignDiagnostics = $onForeignDiagnostics;
        $this->command = $command === [] ? null : $command;

        if ($project !== null && $project !== '') {
            $trimmed = rtrim($project, '/\\');
            $this->project = $trimmed === '' ? $project : $trimmed;
        } else {
            $this->project = null;
        }
    }

    public static function findBinary(?string $project = null): ?string
    {
        $env = getenv('LARAVEL_LSP_PHPACTOR');
        if (is_string($env) && $env !== '') {
            if (is_file($env)) {
                return $env;
            }
            if ($project !== null && $project !== '' && is_file($project . DIRECTORY_SEPARATOR . $env)) {
                return $project . DIRECTORY_SEPARATOR . $env;
            }
        }

        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            $serverHome = $_SERVER['HOME'] ?? null;
            $home = is_string($serverHome) ? $serverHome : '';
        }
        if ($home !== '') {
            $patterns = [
                $home . '/.local/share/zed/extensions/work/php/phpactor-*/phpactor.phar',
                $home . '/.local/share/rai.l0ng.openidea/tools/*/phpactor.phar',
                $home . '/.local/share/rai.l0ng.openidea/tools/*/phpactor',
                $home . '/.local/share/rai.l0ng.openidea/tools/phpactor/phpactor.phar',
                $home . '/.local/share/rai.l0ng.openidea/tools/phpactor',
            ];
            foreach ($patterns as $pattern) {
                $candidates = @glob($pattern);
                if (!is_array($candidates)) {
                    continue;
                }
                foreach ($candidates as $candidate) {
                    if (is_string($candidate) && is_file($candidate)) {
                        return $candidate;
                    }
                }
            }
        }

        $path = getenv('PATH');
        if (is_string($path) && $path !== '') {
            foreach (explode(PATH_SEPARATOR, $path) as $dir) {
                if ($dir === '') {
                    continue;
                }
                $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'phpactor';
                if (is_file($candidate) && @is_executable($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    public function isReady(): bool
    {
        return $this->ready
            && !$this->dead
            && $this->process !== null
            && is_resource($this->process)
            && $this->stdout !== null
            && is_resource($this->stdout);
    }

    public function start(array $initializeParams): bool
    {
        if ($this->isReady()) {
            return true;
        }
        if (getenv('LARAVEL_LSP_PROXY') === '0') {
            return false;
        }

        // Drop anything left over from an earlier failed or stopped session.
        $this->closeProcess(0.0);
        $this->resetSessionState();

        $command = $this->command;
        if ($command === null) {
            $binary = self::findBinary($this->project);
            if ($binary === null) {
                return false;
            }
            $command = [PHP_BINARY, $binary, 'language-server'];
        }

        $cwd = null;
        if ($this->project !== null && is_dir($this->project)) {
            $cwd = realpath($this->project) ?: $this->project;
        } else {
            $current = getcwd();
            $cwd = is_string($current) && $current !== '' ? $current : null;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];
        $pipes = [];
        $process = @proc_open($command, $descriptors, $pipes, $cwd);
        if (!is_resource($process)
            || !isset($pipes[0], $pipes[1])
            || !is_resource($pipes[0])
            || !is_resource($pipes[1])
        ) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            if (is_resource($process)) {
                @proc_terminate($process);
                @proc_close($process);
            }

            return false;
        }

        $this->process = $process;
        $this->stdin = $pipes[0];
        $this->stdout = $pipes[1];
        @stream_set_blocking($this->stdout, false);
        $this->ready = false;
        $this->dead = false;
        $this->eof = false;
        $this->buffer = '';

        $params = $initializeParams;
        if (!array_key_exists('capabilities', $params)
            || $params['capabilities'] === null
            || $params['capabilities'] === []
        ) {
            $params['capabilities'] = new \stdClass();
        }

        $id = $this->nextInternalId++;
        $key = self::idKey($id);
        $this->internalPending[$key] = true;
        $sent = $this->writeMessage([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => 'initialize',
            'params' => $params,
        ]);
        if (!$sent) {
            $this->closeProcess(0.0);
            $this->resetSessionState();

            return false;
        }

        $response = $this->waitFor($id, 15.0);
        if ($response === null) {
            $this->closeProcess(0.05);
            $this->resetSessionState();

            return false;
        }

        $this->ready = true;
        $this->dead = false;
        $initialized = $this->writeMessage([
            'jsonrpc' => '2.0',
            'method' => 'initialized',
            'params' => new \stdClass(),
        ]);
        if (!$initialized) {
            $this->closeProcess(0.05);
            $this->resetSessionState();

            return false;
        }

        return true;
    }

    /**
     * @return resource|null
     */
    public function stream()
    {
        if (!$this->isReady()) {
            return null;
        }

        return $this->stdout;
    }

    public function drain(): void
    {
        if ($this->dead) {
            return;
        }
        if ($this->stdout === null || !is_resource($this->stdout)) {
            return;
        }

        $this->readAvailable();
        if (!$this->dead) {
            $this->processBuffer();
        }
        if ($this->eof && !$this->dead) {
            $this->handleDeath();
        }
    }

    public function request(int|string $id, string $method, array $params): bool
    {
        if (!$this->isReady()) {
            return false;
        }
        $key = self::idKey($id);
        if (isset($this->internalPending[$key])) {
            // The id is already owned by an internal request; never leak it.
            return false;
        }
        unset($this->internalResponses[$key]);

        $this->forwarded[$key] = true;
        $sent = $this->writeMessage([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params === [] ? new \stdClass() : $params,
        ]);
        if (!$sent) {
            unset($this->forwarded[$key]);

            return false;
        }

        return true;
    }

    public function requestInternal(int $id, string $method, array $params): bool
    {
        if (!$this->isReady()) {
            return false;
        }

        $key = self::idKey($id);
        unset($this->forwarded[$key], $this->internalResponses[$key]);
        $this->internalPending[$key] = true;
        $sent = $this->writeMessage([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params === [] ? new \stdClass() : $params,
        ]);
        if (!$sent) {
            unset($this->internalPending[$key]);

            return false;
        }

        return true;
    }

    public function waitFor(int $id, float $timeout): ?array
    {
        $key = self::idKey($id);
        if (isset($this->internalResponses[$key])) {
            return $this->internalResponses[$key];
        }
        if (!$this->alive()) {
            return null;
        }

        $deadline = microtime(true) + max(0.0, $timeout);
        while ($this->alive()) {
            $this->drain();
            if (isset($this->internalResponses[$key])) {
                return $this->internalResponses[$key];
            }
            if (!$this->alive()) {
                return null;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                return null;
            }
            $wait = min(0.05, $remaining);
            $read = [$this->stdout];
            $write = null;
            $except = null;
            $seconds = (int) $wait;
            $micros = (int) (($wait - $seconds) * 1_000_000);
            $selected = @stream_select($read, $write, $except, $seconds, $micros);
            if ($selected === false) {
                $this->handleDeath();

                return null;
            }
        }

        return $this->internalResponses[$key] ?? null;
    }

    public function notify(string $method, array $params): void
    {
        if (!$this->isReady()) {
            return;
        }

        $this->writeMessage([
            'jsonrpc' => '2.0',
            'method' => $method,
            'params' => $params === [] ? new \stdClass() : $params,
        ]);
    }

    public function diagnostics(string $uri): array
    {
        return $this->diagnostics[$uri] ?? [];
    }

    public function stop(): void
    {
        if ($this->ready && $this->process !== null && is_resource($this->process)) {
            $id = $this->nextInternalId++;
            $key = self::idKey($id);
            unset($this->forwarded[$key], $this->internalResponses[$key]);
            $this->internalPending[$key] = true;
            if ($this->writeMessage([
                'jsonrpc' => '2.0',
                'id' => $id,
                'method' => 'shutdown',
                'params' => new \stdClass(),
            ])) {
                $this->waitFor($id, 3.0);
            }
            $this->writeMessage([
                'jsonrpc' => '2.0',
                'method' => 'exit',
            ]);
        }

        $this->closeProcess(0.2);
        $this->resetSessionState();
    }

    public function __destruct()
    {
        try {
            $this->stop();
        } catch (\Throwable) {
            // Never throw from a destructor during shutdown.
        }
    }

    /* --------------------------------------------------------------- internals */

    private static function idKey(int|string $id): string
    {
        return (is_int($id) ? 'i:' : 's:') . $id;
    }

    private function alive(): bool
    {
        return !$this->dead
            && $this->process !== null
            && is_resource($this->process)
            && $this->stdout !== null
            && is_resource($this->stdout);
    }

    private function resetSessionState(): void
    {
        $this->ready = false;
        $this->dead = true;
        $this->eof = false;
        $this->buffer = '';
        $this->forwarded = [];
        $this->internalPending = [];
        $this->internalResponses = [];
        $this->diagnostics = [];
    }

    private function readAvailable(): void
    {
        if ($this->dead || $this->eof) {
            return;
        }
        if ($this->stdout === null || !is_resource($this->stdout)) {
            $this->handleDeath();

            return;
        }

        // Read whatever is already available. Non-blocking select(0) plus a
        // non-blocking stream keeps drain() bounded even for partial frames.
        for ($i = 0; $i < 256; $i++) {
            $read = [$this->stdout];
            $write = null;
            $except = null;
            $selected = @stream_select($read, $write, $except, 0, 0);
            if ($selected === false) {
                $this->handleDeath();

                return;
            }
            if ($selected === 0) {
                return;
            }
            $chunk = @fread($this->stdout, 65536);
            if ($chunk === false) {
                $this->handleDeath();

                return;
            }
            if ($chunk === '') {
                if (@feof($this->stdout)) {
                    $this->eof = true;
                }

                return;
            }
            $this->buffer .= $chunk;
            if (@feof($this->stdout)) {
                $this->eof = true;

                return;
            }
        }
    }

    private function processBuffer(): void
    {
        while ($this->buffer !== '' && !$this->dead) {
            $crlf = strpos($this->buffer, "\r\n\r\n");
            $lf = strpos($this->buffer, "\n\n");
            $headerEnd = false;
            $sepLen = 0;
            if ($crlf !== false && ($lf === false || $crlf <= $lf)) {
                $headerEnd = $crlf;
                $sepLen = 4;
            } elseif ($lf !== false) {
                $headerEnd = $lf;
                $sepLen = 2;
            }
            if ($headerEnd === false) {
                if (strlen($this->buffer) > self::MAX_HEADER_BYTES) {
                    $this->buffer = '';
                }

                return;
            }

            $header = substr($this->buffer, 0, $headerEnd);
            $length = self::parseContentLength($header);
            if ($length === null || $length <= 0 || $length > self::MAX_BODY_BYTES) {
                // Malformed header: drop it and resynchronise at the next frame.
                $this->buffer = substr($this->buffer, $headerEnd + $sepLen);
                continue;
            }

            $bodyStart = $headerEnd + $sepLen;
            if (strlen($this->buffer) - $bodyStart < $length) {
                return;
            }

            $body = substr($this->buffer, $bodyStart, $length);
            $this->buffer = substr($this->buffer, $bodyStart + $length);
            $decoded = json_decode($body, true);
            if (!is_array($decoded)) {
                continue;
            }
            $this->dispatch($decoded);
        }
    }

    private static function parseContentLength(string $header): ?int
    {
        $length = null;
        $lines = preg_split('/\r?\n/', $header);
        if (!is_array($lines)) {
            return null;
        }
        foreach ($lines as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) !== 2) {
                continue;
            }
            if (strtolower(trim($parts[0])) !== 'content-length') {
                continue;
            }
            $value = trim($parts[1]);
            if ($value !== '' && ctype_digit($value)) {
                $length = (int) $value;
            }
        }

        return $length;
    }

    private function dispatch(array $message): void
    {
        $method = $message['method'] ?? null;
        $id = $message['id'] ?? null;

        if (is_string($method) && $method !== '') {
            if ($id !== null) {
                // phpactor -> client request: answer it here, never leak it.
                $result = null;
                if ($method === 'workspace/configuration') {
                    $params = is_array($message['params'] ?? null) ? $message['params'] : [];
                    $items = is_array($params['items'] ?? null) ? $params['items'] : [];
                    $result = array_fill(0, count($items), null);
                }
                $this->writeMessage([
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => $result,
                ]);

                return;
            }

            $this->handleNotification($method, $message);

            return;
        }

        if ($id === null) {
            return;
        }

        $key = self::idKey($id);
        if (isset($this->internalPending[$key])) {
            unset($this->internalPending[$key]);
            if (!isset($message['jsonrpc'])) {
                $message = ['jsonrpc' => '2.0'] + $message;
            }
            $this->internalResponses[$key] = $message;

            return;
        }
        if (isset($this->forwarded[$key])) {
            unset($this->forwarded[$key]);
            ($this->sendToClient)($message);

            return;
        }
        // Unsolicited or late response: ignore.
    }

    private function handleNotification(string $method, array $message): void
    {
        if ($method === 'textDocument/publishDiagnostics') {
            $params = is_array($message['params'] ?? null) ? $message['params'] : [];
            $uri = $params['uri'] ?? null;
            if (!is_string($uri)) {
                return;
            }
            $raw = $params['diagnostics'] ?? [];
            $items = is_array($raw) ? array_values($raw) : [];
            $this->diagnostics[$uri] = $items;
            ($this->onForeignDiagnostics)($uri, $items);

            return;
        }
        if ($method === 'window/logMessage'
            || $method === '$/progress'
            || $method === 'telemetry/event'
            || $method === 'window/workDoneProgress/create'
        ) {
            return;
        }
        if ($method === 'window/showMessage') {
            ($this->sendToClient)($message);
        }
    }

    private function writeMessage(array $message): bool
    {
        if ($this->dead || $this->stdin === null || !is_resource($this->stdin)) {
            return false;
        }
        $json = json_encode(
            $message,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if (!is_string($json)) {
            return false;
        }
        $data = 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json;
        $total = strlen($data);
        $written = 0;
        while ($written < $total) {
            $chunk = $written === 0 ? $data : substr($data, $written);
            $count = @fwrite($this->stdin, $chunk);
            if ($count === false || $count === 0) {
                $this->handleDeath();

                return false;
            }
            $written += $count;
        }
        @fflush($this->stdin);

        return true;
    }

    private function handleDeath(): void
    {
        if ($this->dead) {
            $this->closeProcess(0.0);

            return;
        }
        $this->dead = true;
        $this->ready = false;
        $this->eof = true;
        $this->buffer = '';
        $this->forwarded = [];
        $this->internalPending = [];
        $this->closeProcess(0.05);
    }

    private function closeProcess(float $graceSeconds): void
    {
        $process = $this->process;
        $stdin = $this->stdin;
        $stdout = $this->stdout;
        $this->process = null;
        $this->stdin = null;
        $this->stdout = null;

        if (is_resource($stdin)) {
            @fclose($stdin);
        }
        if (is_resource($stdout)) {
            @fclose($stdout);
        }
        if (!is_resource($process)) {
            return;
        }

        $status = @proc_get_status($process);
        $running = is_array($status) && ($status['running'] ?? false);
        if ($running) {
            @proc_terminate($process);
            if ($graceSeconds > 0.0) {
                $deadline = microtime(true) + $graceSeconds;
                while (microtime(true) < $deadline) {
                    usleep(2000);
                    $status = @proc_get_status($process);
                    if (!is_array($status) || !($status['running'] ?? false)) {
                        $running = false;
                        break;
                    }
                }
            }
            if ($running) {
                $status = @proc_get_status($process);
                $running = is_array($status) && ($status['running'] ?? false);
            }
            if ($running) {
                @proc_terminate($process, 9);
            }
        }
        @proc_close($process);
    }
}
