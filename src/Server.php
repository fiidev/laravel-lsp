<?php

declare(strict_types=1);

namespace LaravelLsp;

final class Server
{
    public const VERSION = '0.8.18';
    private const MAX_ITEMS = 200;
    private const COLUMN_METHODS = [
        'where', 'whereIn', 'whereNotIn', 'orWhere', 'orderBy', 'pluck', 'select',
        'value', 'firstWhere', 'whereNull', 'whereNotNull', 'groupBy', 'having',
        'whereDate', 'whereBetween', 'find', 'findOrFail', 'whereColumn',
    ];
    private const MANY_RELATIONS = ['HasMany', 'BelongsToMany', 'MorphMany', 'MorphToMany', 'HasManyThrough'];
    private const COLLECTION_METHODS = [
        'first' => 'First item', 'last' => 'Last item', 'map' => 'Transform each item',
        'filter' => 'Keep matching items', 'each' => 'Run a callback per item',
        'pluck' => 'Values of one key', 'count' => 'Number of items',
        'isEmpty' => 'Whether it is empty', 'isNotEmpty' => 'Whether it has items',
        'toArray' => 'As a PHP array', 'sortBy' => 'Sort by a key',
        'groupBy' => 'Group by a key', 'chunk' => 'Split into chunks',
        'take' => 'Take the first N', 'skip' => 'Skip the first N',
        'values' => 'Reindex', 'keys' => 'The keys', 'sum' => 'Sum of values',
        'avg' => 'Average', 'contains' => 'Whether it contains a value',
        'where' => 'Filter by key', 'unique' => 'Remove duplicates',
        'merge' => 'Merge another collection', 'reverse' => 'Reverse the order',
        'slice' => 'A slice', 'push' => 'Append an item',
    ];
    private const VALIDATION_RULES = [
        'required' => 'The field is required.',
        'nullable' => 'The field may be null.',
        'string' => 'Must be a string.',
        'integer' => 'Must be an integer.',
        'numeric' => 'Must be numeric.',
        'boolean' => 'Must be true, false, 1 or 0.',
        'array' => 'Must be an array.',
        'email' => 'Must be a valid email address.',
        'url' => 'Must be a valid URL.',
        'ip' => 'Must be a valid IP address.',
        'uuid' => 'Must be a valid UUID.',
        'date' => 'Must be a valid date.',
        'date_format' => 'Must match the given format.',
        'min' => 'Minimum value or length.',
        'max' => 'Maximum value or length.',
        'between' => 'Value or length between two numbers.',
        'size' => 'Exact value or length.',
        'in' => 'Must be one of the listed values.',
        'not_in' => 'Must not be one of the listed values.',
        'unique' => 'Must be unique in a table column.',
        'exists' => 'Must exist in a table column.',
        'confirmed' => 'Must match the confirmation field.',
        'password' => 'Must match the authenticated password.',
        'image' => 'Must be an image file.',
        'mimes' => 'Must have one of the given extensions.',
        'file' => 'Must be an uploaded file.',
        'json' => 'Must be a valid JSON string.',
        'accepted' => 'Must be accepted (yes, on, 1).',
        'alpha_dash' => 'Letters, numbers, dashes and underscores only.',
        'digits' => 'Must be exactly N digits.',
        'distinct' => 'Array values must be unique.',
        'filled' => 'Must not be empty when present.',
        'sometimes' => 'Only validate when present.',
        'starts_with' => 'Must start with one of the values.',
        'ends_with' => 'Must end with one of the values.',
        'timezone' => 'Must be a valid timezone.',
        'decimal' => 'Must have N decimal places.',
        'gt' => 'Must be greater than the given field.',
        'gte' => 'Must be greater than or equal.',
        'lt' => 'Must be less than the given field.',
        'lte' => 'Must be less than or equal.',
        'prohibited' => 'Must be absent or empty.',
    ];
    private const BLADE_DIRECTIVES = [
        'if' => 'Start a condition', 'elseif' => 'Another condition', 'else' => 'Otherwise',
        'endif' => 'End a condition', 'unless' => 'Inverse condition', 'endunless' => 'End unless',
        'foreach' => 'Loop over a collection', 'endforeach' => 'End foreach',
        'forelse' => 'Loop with an empty fallback', 'empty' => 'Empty fallback',
        'endforelse' => 'End forelse', 'for' => 'Numeric loop', 'endfor' => 'End for',
        'while' => 'Loop while true', 'endwhile' => 'End while',
        'switch' => 'Switch statement', 'case' => 'A case', 'break' => 'Break',
        'default' => 'Default case', 'endswitch' => 'End switch',
        'extends' => 'Extend a layout', 'section' => 'Start a section',
        'endsection' => 'End a section', 'yield' => 'Yield a section',
        'include' => 'Include a view', 'includeIf' => 'Include if it exists',
        'push' => 'Push to a stack', 'endpush' => 'End push',
        'stack' => 'Render a stack', 'once' => 'Render once', 'endonce' => 'End once',
        'component' => 'Start a component', 'endcomponent' => 'End a component',
        'slot' => 'Start a slot', 'endslot' => 'End a slot',
        'props' => 'Pass props to a component', 'aware' => 'Aware data',
        'php' => 'Raw PHP block', 'endphp' => 'End PHP block',
        'csrf' => 'CSRF field', 'method' => 'Spoof an HTTP method',
        'error' => 'Show validation errors', 'enderror' => 'End error block',
        'auth' => 'Authenticated only', 'guest' => 'Guests only',
        'can' => 'Authorize an ability', 'cannot' => 'Inverse authorize',
        'env' => 'Environment check', 'production' => 'Production only',
        'session' => 'Read the session', 'json' => 'JSON-encode a value',
        'js' => 'JavaScript-encode a value', 'class' => 'Conditional classes',
        'style' => 'Conditional styles', 'checked' => 'checked attribute',
        'selected' => 'selected attribute', 'disabled' => 'disabled attribute',
        'vite' => 'Vite assets', 'lang' => 'Translate a key',
        'livewireStyles' => 'Livewire styles', 'livewireScripts' => 'Livewire scripts',
    ];

    private ?Symbols $symbols = null;
    private ?string $project;
    private ?string $symbolsFile;
    /** @var array<string, string> uri => text */
    private array $documents = [];
    /** @var array<string, string> uri => languageId */
    private array $documentLanguages = [];
    /** @var array<string, list<array<string, mixed>>> our latest diagnostics per uri */
    private array $ownDiagnostics = [];
    private bool $shutdown = false;
    /** @var resource|null */
    private $clientOut = null;
    private ?Proxy $proxy = null;
    private ?Proxy $phpBackend = null;
    /** @var array<string, mixed>|null */
    private ?array $initializeParams = null;
    private ?Inspections $inspections = null;
    private ?Eloquent $eloquent = null;
    private ?Blade $blade = null;
    private ?References $references = null;
    private ?Actions $actions = null;
    private bool $clientWorkDoneProgress = false;
    private int $progressSeq = 0;
    private int $proxyInternalId = 900000;

    public function __construct(?string $project = null, ?string $symbolsFile = null)
    {
        $this->project = $project ? rtrim(realpath($project) ?: $project, '/') : null;
        $this->symbolsFile = $symbolsFile;
        if ($symbolsFile !== null) {
            $this->symbols = new Symbols($symbolsFile);
        }
    }

    /**
     * @param resource $in
     * @param resource $out
     */
    public function run($in, $out): void
    {
        $this->clientOut = $out;
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $stop = function (): void {
                $this->stopProxy();
                exit(0);
            };
            foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
                @pcntl_signal($signal, $stop);
            }
        }
        while (true) {
            $read = [$in];
            $proxyStream = $this->proxy?->stream();
            if ($this->proxy !== null && $this->proxy->isReady() && is_resource($proxyStream)) {
                $read[] = $proxyStream;
            }
            $backendStream = $this->phpBackend?->stream();
            if ($this->phpBackend !== null && $this->phpBackend->isReady() && is_resource($backendStream)) {
                $read[] = $backendStream;
            }
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) < 1) {
                $this->proxy?->drain();
                $this->phpBackend?->drain();
                continue;
            }
            foreach ($read as $stream) {
                if ($stream === $in) {
                    $message = Protocol::read($in);
                    if ($message === null) {
                        $this->stopProxy();
                        return;
                    }
                    $this->handle($message, $out);
                    if ($this->shutdown && ($message['method'] ?? '') === 'exit') {
                        return;
                    }
                    continue;
                }
                if ($this->proxy !== null && $stream === $proxyStream) {
                    $this->proxy->drain();
                    continue;
                }
                $this->phpBackend?->drain();
            }
        }
    }

    /**
     * @param resource $out
     */
    private function handle(array $message, $out): void
    {
        $method = $message['method'] ?? null;
        $id = $message['id'] ?? null;
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        if (!is_string($method)) {
            return;
        }

        try {
            $this->dispatch($method, $id, $params, $out);
        } catch (\Throwable $error) {
            $this->log(sprintf('handler %s failed: %s', $method, $error->getMessage()));
            if ($id !== null) {
                $this->respond($out, $id, null);
            }
        }
    }

    /**
     * @param resource $out
     */
    private function dispatch(string $method, int|string|null $id, array $params, $out): void
    {
        switch ($method) {
            case 'initialize':
                $this->initialize($params);
                $this->initializeParams = $params;
                $this->respond($out, $id, [
                    'capabilities' => $this->capabilities(),
                    'serverInfo' => ['name' => 'laravel-lsp', 'version' => self::VERSION],
                ]);

                return;
            case 'initialized':
                if ($this->proxy === null && $this->initializeParams !== null) {
                    $token = $this->progressStart('Laravel LSP', 'Starting PHP engine…');
                    $this->startProxy($this->initializeParams);
                    $this->progressDone($token, 'Ready');
                }

                return;
            case 'shutdown':
                $this->shutdown = true;
                $this->stopProxy();
                $this->respond($out, $id, null);

                return;
            case 'exit':
                return;
            case '$/cancelRequest':
                $this->proxy?->notify('$/cancelRequest', $params);
                $this->phpBackend?->notify('$/cancelRequest', $params);

                return;
            case 'textDocument/didOpen':
                $doc = $params['textDocument'] ?? [];
                if (isset($doc['uri'], $doc['text'])) {
                    $this->documents[$doc['uri']] = (string) $doc['text'];
                    $this->documentLanguages[$doc['uri']] = (string) ($doc['languageId'] ?? 'php');
                    $this->publishDiagnostics($out, $doc['uri']);
                }
                $this->forwardLifecycle('textDocument/didOpen', $params);

                return;
            case 'textDocument/didChange':
                $uri = $params['textDocument']['uri'] ?? null;
                $changes = $params['contentChanges'] ?? [];
                if (is_string($uri) && is_array($changes) && isset($changes[0]['text'])) {
                    $this->documents[$uri] = (string) $changes[0]['text'];
                    $this->publishDiagnostics($out, $uri);
                }
                $this->forwardLifecycle('textDocument/didChange', $params);

                return;
            case 'textDocument/didSave':
                $uri = (string) ($params['textDocument']['uri'] ?? '');
                $this->refreshSymbols($uri);
                $this->publishDiagnostics($out, $uri);
                $this->forwardLifecycle('textDocument/didSave', $params);

                return;
            case 'textDocument/didClose':
                $uri = (string) ($params['textDocument']['uri'] ?? '');
                unset($this->documents[$uri], $this->documentLanguages[$uri], $this->ownDiagnostics[$uri]);
                Protocol::write($out, [
                    'jsonrpc' => '2.0',
                    'method' => 'textDocument/publishDiagnostics',
                    'params' => ['uri' => $uri, 'diagnostics' => []],
                ]);
                $this->forwardLifecycle('textDocument/didClose', $params);

                return;
            case 'textDocument/completion':
                $this->respond($out, $id, $this->completion($params));

                return;
            case 'completionItem/resolve':
                $this->respond($out, $id, $this->resolveCompletionItem($params));

                return;
            case 'textDocument/hover':
                $this->answerOrForward($out, $id, $method, $params, fn (): ?array => $this->hover($params));

                return;
            case 'textDocument/definition':
                $this->answerOrForward($out, $id, $method, $params, fn (): ?array => $this->definition($params));

                return;
            case 'textDocument/signatureHelp':
                $this->answerOrForward($out, $id, $method, $params, fn (): ?array => $this->signatureHelp($params));

                return;
            case 'textDocument/codeAction':
                $this->respond($out, $id, $this->mergedCodeActions($params));

                return;
            case 'textDocument/inlayHint':
                $this->respond($out, $id, $this->inlayHints($params));

                return;
            case 'textDocument/references':
                $this->answerOrForward($out, $id, $method, $params, fn (): ?array => $this->laravelReferences($params));

                return;
            case 'textDocument/prepareRename':
                $this->answerOrForward($out, $id, $method, $params, fn (): ?array => $this->laravelPrepareRename($params));

                return;
            case 'textDocument/rename':
                $this->answerOrForward($out, $id, $method, $params, fn (): ?array => $this->laravelRename($params));

                return;
            case 'textDocument/documentHighlight':
            case 'textDocument/documentSymbol':
            case 'textDocument/typeDefinition':
            case 'textDocument/implementation':
            case 'textDocument/selectionRange':
            case 'workspace/symbol':
            case 'textDocument/formatting':
            case 'textDocument/rangeFormatting':
                $this->forwardOrNull($out, $id, $method, $params);

                return;
            case 'workspace/executeCommand':
                $this->executeCommand($params, $out, $id);

                return;
            default:
                if ($id !== null) {
                    $this->forwardOrNull($out, $id, $method, $params);
                }
        }
    }

    /**
     * Runs an artisan command for the editor and shows the output in a
     * scratch markdown buffer (window/showDocument).
     *
     * @param resource $out
     */
    private function executeCommand(array $params, $out, int|string|null $id): void
    {
        $command = (string) ($params['command'] ?? '');
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        if ($command === 'laravel.dbModeler') {
            $this->runDbModeler($out, $id, $arguments);

            return;
        }
        if ($this->project === null || !in_array($command, ['laravel.artisan', 'laravel.routeList', 'laravel.tinker'], true)) {
            $this->respond($out, $id, null);

            return;
        }
        $artisan = 'route:list';
        $options = '';
        if ($command === 'laravel.tinker') {
            $code = $arguments[0]['code'] ?? $arguments[0] ?? '';
            $code = is_string($code) ? trim($code) : '';
            if ($code === '') {
                $this->respond($out, $id, null);

                return;
            }
            $artisan = 'tinker';
            $options = ' --execute=' . escapeshellarg($code);
        } elseif ($command === 'laravel.artisan') {
            $first = $arguments[0] ?? null;
            if (is_array($first)) {
                $artisan = (string) ($first['command'] ?? 'route:list');
                $extra = is_array($first['args'] ?? null) ? $first['args'] : [];
                foreach ($extra as $arg) {
                    if (is_string($arg) && preg_match('/^[A-Za-z0-9:_\-.=\/ ]+$/', $arg)) {
                        $options .= ' ' . escapeshellarg($arg);
                    }
                }
            } elseif (is_string($first) && $first !== '') {
                $artisan = $first;
            }
        }
        if (!preg_match('/^[A-Za-z0-9:_\-.]+$/', $artisan)) {
            $this->respond($out, $id, null);

            return;
        }
        $cmd = escapeshellarg(PHP_BINARY) . ' artisan ' . escapeshellarg($artisan) . $options . ' 2>&1';
        $output = [];
        $code = 0;
        exec('cd ' . escapeshellarg($this->project) . ' && timeout 30 ' . $cmd, $output, $code);
        $text = trim(implode("\n", $output));
        if ($text === '') {
            $text = '(no output, exit ' . $code . ')';
        }
        $cacheHome = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') . '/.cache');
        $dir = rtrim((string) $cacheHome, '/') . '/laravel-lsp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $file = $dir . '/artisan-' . preg_replace('/[^a-z0-9]+/i', '-', $artisan) . '.md';
        @file_put_contents($file, "# php artisan {$artisan}\n\n```\n{$text}\n```\n");
        if (is_resource($out)) {
            Protocol::write($out, [
                'jsonrpc' => '2.0',
                'id' => $this->nextInternalId(),
                'method' => 'window/showDocument',
                'params' => ['uri' => 'file://' . $file, 'external' => false, 'takeFocus' => false],
            ]);
        }
        $this->respond($out, $id, ['success' => true, 'file' => $file]);
    }

    /**
     * Runs db-modeler against the project database and shows the ERD.
     * With `write` the generated models are also written into app/Models.
     *
     * @param resource $out
     */
    private function runDbModeler($out, int|string|null $id, array $arguments): void
    {
        $script = $this->dbModelerScript();
        if ($this->project === null || $script === null) {
            $this->respond($out, $id, null);

            return;
        }
        $options = $arguments[0] ?? [];
        $write = is_array($options) && !empty($options['write']);
        $merge = is_array($options) && !empty($options['merge']);
        $cacheHome = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') . '/.cache');
        $outDir = rtrim((string) $cacheHome, '/') . '/laravel-lsp/modeler-out';
        if (is_dir($outDir)) {
            exec('rm -rf ' . escapeshellarg($outDir));
        }
        @mkdir($outDir, 0777, true);
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' '
            . escapeshellarg($this->project) . ' -o ' . escapeshellarg($outDir)
            . ($write ? ' -w' : '') . ($merge ? ' -m' : '') . ' 2>&1';
        $output = [];
        $code = 0;
        exec('timeout 120 ' . $cmd, $output, $code);
        $text = trim(implode("\n", $output));
        $erd = $outDir . '/erd.md';
        $body = is_file($erd) ? (string) file_get_contents($erd) : $text;
        $file = $outDir . '/modeler-report.md';
        @file_put_contents($file, '# db-modeler' . ($write ? ' (written to app/Models)' : ' (preview)') . "\n\n```\n{$text}\n```\n\n" . $body . "\n");
        if (is_resource($out)) {
            Protocol::write($out, [
                'jsonrpc' => '2.0',
                'id' => $this->nextInternalId(),
                'method' => 'window/showDocument',
                'params' => ['uri' => 'file://' . $file, 'external' => false, 'takeFocus' => false],
            ]);
        }
        $this->respond($out, $id, ['success' => $code === 0, 'file' => $file, 'written' => $write, 'merged' => $merge]);
    }

    private function dbModelerScript(): ?string
    {
        $env = getenv('LARAVEL_LSP_DB_MODELER');
        $candidates = [];
        if (is_string($env) && $env !== '') {
            $candidates[] = $env;
        }
        $candidates[] = dirname(__DIR__, 2) . '/db-modeler/bin/modeler.php';
        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            $candidates[] = $home . '/.local/share/db-modeler/bin/modeler.php';
        }
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function capabilities(): array
    {
        return [
            'textDocumentSync' => 1,
            'completionProvider' => [
                'triggerCharacters' => [':', '>', '\\', '$', "'", '@', '<', '/'],
                'resolveProvider' => true,
            ],
            'hoverProvider' => true,
            'signatureHelpProvider' => ['triggerCharacters' => ['(', ',', '@']],
            'definitionProvider' => true,
            'typeDefinitionProvider' => true,
            'implementationProvider' => true,
            'referencesProvider' => true,
            'documentHighlightProvider' => true,
            'documentSymbolProvider' => true,
            'workspaceSymbolProvider' => true,
            'codeActionProvider' => true,
            'inlayHintProvider' => true,
            'renameProvider' => ['prepareProvider' => true],
            'selectionRangeProvider' => true,
            'executeCommandProvider' => ['commands' => ['laravel.artisan', 'laravel.routeList', 'laravel.tinker', 'laravel.dbModeler']],
        ];
    }

    /**
     * Answers with our own result when there is one; otherwise hands the
     * request to phpactor so its response reaches the editor unchanged.
     *
     * @param resource $out
     * @param callable(): mixed $own
     */
    private function answerOrForward($out, int|string|null $id, string $method, array $params, callable $own): void
    {
        $result = $own();
        if ($result === null && $id !== null) {
            if ($this->proxyReady() && $this->proxy->request($id, $method, $params)) {
                return;
            }
            if ($this->phpBackendReady() && $this->phpBackend->request($id, $method, $params)) {
                return;
            }
        }
        $this->respond($out, $id, $result);
    }

    /**
     * @param resource $out
     */
    private function forwardOrNull($out, int|string|null $id, string $method, array $params): void
    {
        if ($id !== null) {
            if ($this->proxyReady() && $this->proxy->request($id, $method, $params)) {
                return;
            }
            if ($this->phpBackendReady() && $this->phpBackend->request($id, $method, $params)) {
                return;
            }
        }
        $this->respond($out, $id, null);
    }

    private function proxyReady(): bool
    {
        return $this->proxy !== null && $this->proxy->isReady();
    }

    private function phpBackendReady(): bool
    {
        return $this->phpBackend !== null && $this->phpBackend->isReady();
    }

    private function nextInternalId(): int
    {
        return $this->proxyInternalId++;
    }

    private function mergedCodeActions(array $params): array
    {
        $own = $this->codeActions($params);
        $backends = [];
        if ($this->proxyReady()) {
            $backends[] = $this->proxy;
        }
        if ($this->phpBackendReady()) {
            $backends[] = $this->phpBackend;
        }
        foreach ($backends as $backend) {
            $id = $this->nextInternalId();
            if (!$backend->requestInternal($id, 'textDocument/codeAction', $params)) {
                continue;
            }
            $response = $backend->waitFor($id, 3.0);
            $foreign = $response['result'] ?? [];
            if (is_array($foreign) && isset($foreign['items'])) {
                $foreign = $foreign['items'];
            }
            if (!is_array($foreign)) {
                continue;
            }
            foreach ($foreign as $action) {
                if (is_array($action) && isset($action['title']) && is_string($action['title'])) {
                    $own[] = $action;
                }
            }
        }

        return $own;
    }

    private function resolveCompletionItem(array $item): array
    {
        if (!$this->proxyReady() || !array_key_exists('data', $item)) {
            return $item;
        }
        $id = $this->nextInternalId();
        if (!$this->proxy->requestInternal($id, 'completionItem/resolve', $item)) {
            return $item;
        }
        $response = $this->proxy->waitFor($id, 3.0);

        return is_array($response['result'] ?? null) ? $response['result'] : $item;
    }

    private function initialize(array $params): void
    {
        $this->clientWorkDoneProgress = (bool) ($params['capabilities']['window']['workDoneProgress'] ?? false);
        if ($this->symbols !== null) {
            return;
        }
        $root = $params['rootUri'] ?? $params['workspaceFolders'][0]['uri'] ?? null;
        if (is_string($root) && str_starts_with($root, 'file://')) {
            $this->project = rtrim(rawurldecode((string) parse_url($root, PHP_URL_PATH)), '/');
        }
        if ($this->project !== null) {
            $this->project = $this->laravelRoot($this->project);
            $token = $this->progressStart('Laravel LSP', 'Indexing Laravel project…');
            $this->symbols = new Symbols($this->ensureSymbols($this->project));
            $this->progressDone($token, 'Project indexed');
        }
    }

    /**
     * Starts a work-done progress when the editor supports it; returns the
     * token (empty when progress is unavailable).
     */
    private function progressStart(string $title, string $message): string
    {
        if (!$this->clientWorkDoneProgress || !is_resource($this->clientOut)) {
            return '';
        }
        $token = 'laravel-lsp-' . (++$this->progressSeq);
        Protocol::write($this->clientOut, [
            'jsonrpc' => '2.0',
            'id' => $this->nextInternalId(),
            'method' => 'window/workDoneProgress/create',
            'params' => ['token' => $token],
        ]);
        $this->progressValue('begin', $token, $title, $message);

        return $token;
    }

    private function progressReport(string $token, string $message, ?int $percentage = null): void
    {
        if ($token !== '') {
            $this->progressValue('report', $token, '', $message, $percentage);
        }
    }

    private function progressDone(string $token, string $message = 'Done'): void
    {
        if ($token !== '') {
            $this->progressValue('end', $token, '', $message);
        }
    }

    private function progressValue(string $kind, string $token, string $title, string $message, ?int $percentage = null): void
    {
        if (!is_resource($this->clientOut)) {
            return;
        }
        $value = ['kind' => $kind, 'title' => $title, 'cancellable' => false];
        if ($kind !== 'end') {
            $value['message'] = $message;
            if ($percentage !== null) {
                $value['percentage'] = max(0, min(100, $percentage));
            }
        } else {
            $value['message'] = $message;
        }
        Protocol::write($this->clientOut, [
            'jsonrpc' => '2.0',
            'method' => '$/progress',
            'params' => ['token' => $token, 'value' => $value],
        ]);
    }

    /** The workspace root may be a parent of the Laravel app (e.g. eval/ vs eval/backend). */
    private function laravelRoot(string $path): string
    {
        if (is_file($path . '/artisan')) {
            return $path;
        }
        $candidates = glob($path . '/*/artisan') ?: [];
        foreach ($candidates as $artisan) {
            if (is_file(dirname($artisan) . '/composer.json')) {
                return dirname($artisan);
            }
        }

        return $candidates !== [] ? dirname($candidates[0]) : $path;
    }

    /** Introspects the project into a cache file and returns its path. */
    private function ensureSymbols(string $project, bool $force = false): string
    {
        $cacheHome = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') . '/.cache');
        $cacheDir = rtrim((string) $cacheHome, '/') . '/laravel-lsp';
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0777, true);
        }
        $cache = $cacheDir . '/' . md5($project) . '.json';

        $introspector = dirname(__DIR__) . '/bin/introspect.php';
        $source = (string) file_get_contents($introspector);
        $runner = $cacheDir . '/introspect-' . md5($source) . '.php';
        if (!is_file($runner)) {
            file_put_contents($runner, $source);
        }

        $newest = filemtime($project . '/composer.lock') ?: 0;
        $newest = max($newest, (int) filemtime($runner));
        foreach (['app', 'database', 'routes', 'config', 'resources/views', 'lang', 'resources/lang'] as $dir) {
            $path = $project . '/' . $dir;
            if (!is_dir($path)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $newest = max($newest, (int) $file->getMTime());
                }
            }
        }

        if (!$force && is_file($cache) && filemtime($cache) >= $newest) {
            return $cache;
        }

        $command = escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg($runner) . ' '
            . escapeshellarg($project) . ' > '
            . escapeshellarg($cache) . ' 2>/dev/null';
        exec($command, $output, $code);
        if ($code !== 0 || !is_file($cache)) {
            fwrite(STDERR, "laravel-lsp: introspection failed for {$project}\n");
        }

        return $cache;
    }

    private function isIndexedPath(string $uri): bool
    {
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));

        return str_contains($path, '/app/')
            || str_contains($path, '/routes/')
            || str_contains($path, '/config/')
            || str_contains($path, '/resources/views/')
            || str_contains($path, '/resources/lang/')
            || str_contains($path, '/lang/')
            || str_contains($path, '/database/factories/')
            || str_ends_with($path, '/composer.lock');
    }

    /* ----------------------------------------------------------------- proxy */

    /**
     * Starts phpactor underneath this server (lazily, after the editor's
     * initialize reply) and wires its output back to the editor.
     */
    private function startProxy(array $initializeParams): void
    {
        if ($this->project === null || !class_exists(Proxy::class) || getenv('LARAVEL_LSP_PROXY') === '0') {
            return;
        }
        $this->proxy = new Proxy(
            function (array $message): void {
                if (is_resource($this->clientOut)) {
                    Protocol::write($this->clientOut, $message);
                }
            },
            function (string $uri, array $diagnostics): void {
                $this->publishMergedDiagnostics($this->clientOut, $uri, $this->ownDiagnostics[$uri] ?? [], $diagnostics);
            },
            $this->project
        );
        if (!$this->proxy->start($initializeParams)) {
            $this->log('proxy: phpactor did not start');
        }
        $this->startPhpBackend($initializeParams);
    }

    /**
     * Second generic-PHP backend (phrost) running beside phpactor.
     */
    private function startPhpBackend(array $initializeParams): void
    {
        $command = $this->phpBackendCommand();
        if ($command === null || $this->phpBackend !== null) {
            return;
        }
        $this->phpBackend = new Proxy(
            function (array $message): void {
                if (is_resource($this->clientOut)) {
                    Protocol::write($this->clientOut, $message);
                }
            },
            function (string $uri): void {
                $this->publishMergedDiagnostics(
                    $this->clientOut,
                    $uri,
                    $this->ownDiagnostics[$uri] ?? [],
                    $this->foreignDiagnostics($uri)
                );
            },
            $this->project,
            $command
        );
        if (!$this->phpBackend->start($initializeParams)) {
            $this->log('proxy: generic PHP backend did not start');
            $this->phpBackend = null;
        }
    }

    /**
     * @return list<string>|null
     */
    private function phpBackendCommand(): ?array
    {
        $env = getenv('LARAVEL_LSP_PHROST');
        if ($env === '0') {
            return null;
        }
        $candidates = [];
        if (is_string($env) && $env !== '') {
            $candidates[] = $env;
        }
        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            $candidates[] = $home . '/.local/bin/phrost';
        }
        $path = getenv('PATH');
        if (is_string($path) && $path !== '') {
            foreach (explode(PATH_SEPARATOR, $path) as $dir) {
                if ($dir !== '') {
                    $candidates[] = rtrim($dir, '/') . '/phrost';
                }
            }
        }
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return [$candidate, 'serve'];
            }
        }

        return null;
    }

    /**
     * phpactor + generic backend diagnostics for a uri.
     *
     * @return list<array<string, mixed>>
     */
    private function foreignDiagnostics(string $uri): array
    {
        return array_merge(
            $this->proxy?->diagnostics($uri) ?? [],
            $this->phpBackend?->diagnostics($uri) ?? []
        );
    }

    private function stopProxy(): void
    {
        if ($this->proxy !== null) {
            $this->proxy->stop();
            $this->proxy = null;
        }
        if ($this->phpBackend !== null) {
            $this->phpBackend->stop();
            $this->phpBackend = null;
        }
    }

    private function forwardLifecycle(string $method, array $params): void
    {
        if ($this->proxyReady()) {
            $this->proxy->notify($method, $params);
        }
        if ($this->phpBackendReady()) {
            $this->phpBackend->notify($method, $params);
        }
    }

    private function refreshSymbols(string $uri): void
    {
        if ($this->project === null || !$this->isIndexedPath($uri)) {
            return;
        }
        $token = $this->progressStart('Laravel LSP', 'Re-indexing project…');
        $this->symbols = new Symbols($this->ensureSymbols($this->project, true));
        $this->progressDone($token, 'Project re-indexed');
        $this->inspections = null;
        $this->eloquent = null;
        $this->blade = null;
        $this->references = null;
        $this->actions = null;
    }

    private function references(): ?References
    {
        if ($this->symbols === null || !class_exists(References::class)) {
            return null;
        }

        return $this->references ??= new References($this->symbols, $this->project);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function generatedActions(array $params): array
    {
        if ($this->symbols === null || !class_exists(Actions::class)) {
            return [];
        }
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $text = $this->documents[$uri] ?? '';
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $actions = $this->actions ??= new Actions($this->symbols, $this->project);

        return $actions->codeActions($uri, $text, $path, $params);
    }

    private function laravelReferences(array $params): ?array
    {
        $references = $this->references();
        if ($references === null) {
            return null;
        }
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $text = $this->documents[$uri] ?? '';
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $line = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);
        $include = (bool) ($params['context']['includeDeclaration'] ?? true);

        return $references->references($uri, $text, $path, $line, $character, $include);
    }

    private function laravelPrepareRename(array $params): ?array
    {
        $references = $this->references();
        if ($references === null) {
            return null;
        }
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $text = $this->documents[$uri] ?? '';
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $line = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);

        return $references->prepareRename($uri, $text, $path, $line, $character);
    }

    private function laravelRename(array $params): ?array
    {
        $references = $this->references();
        if ($references === null) {
            return null;
        }
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $text = $this->documents[$uri] ?? '';
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $line = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);
        $newName = (string) ($params['newName'] ?? '');

        return $references->rename($uri, $text, $path, $line, $character, $newName);
    }

    private function inspections(): ?Inspections
    {
        if ($this->symbols === null || !class_exists(Inspections::class)) {
            return null;
        }

        return $this->inspections ??= new Inspections($this->symbols, $this->project);
    }

    private function eloquent(): ?Eloquent
    {
        if ($this->symbols === null || !class_exists(Eloquent::class)) {
            return null;
        }

        return $this->eloquent ??= new Eloquent($this->symbols, $this->project);
    }

    private function blade(): ?Blade
    {
        if ($this->symbols === null || !class_exists(Blade::class)) {
            return null;
        }

        return $this->blade ??= new Blade($this->symbols, $this->project, $this->eloquent());
    }

    private function signatureHelp(array $params): ?array
    {
        if ($this->symbols === null || !class_exists(SignatureHelp::class)) {
            return null;
        }
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $text = $this->documents[$uri] ?? '';
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $line = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);
        $helper = new SignatureHelp($this->symbols, $this->project);

        return $helper->help($text, $path, $line, $character);
    }

    private function log(string $message): void
    {
        $debug = getenv('LARAVEL_LSP_DEBUG');
        if ($debug !== false && $debug !== '' && $debug !== '0') {
            @fwrite(STDERR, sprintf("[laravel-lsp] %s\n", $message));
        }
    }

    private function isBladeUri(string $uri): bool
    {
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));

        return ($this->documentLanguages[$uri] ?? '') === 'Blade'
            || str_ends_with($path, '.blade.php');
    }

    private function mergeCompletions(array $own, array $foreign): array
    {
        $seen = [];
        foreach ($own as $item) {
            $seen[strtolower((string) ($item['label'] ?? ''))] = true;
        }
        $merged = $own;
        foreach ($foreign as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = strtolower((string) ($item['label'] ?? ''));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $merged[] = $item;
            if (count($merged) >= 400) {
                break;
            }
        }

        return $merged;
    }

    /* ------------------------------------------------------------- completion */

    private function completion(array $params): array
    {
        $own = $this->completionOwn($params);
        if (!$this->proxyReady() && !$this->phpBackendReady()) {
            return $own;
        }
        // Inside quoted strings or Blade contexts our list is authoritative.
        if ($own !== [] && isset($own[0]['textEdit'])) {
            return $own;
        }
        // A rich own list already covers the context; waiting for phpactor
        // would only add latency and duplicates.
        if (count($own) >= 100) {
            return $own;
        }
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        if ($own !== [] && $this->isBladeUri($uri) && $this->symbols !== null) {
            return $own;
        }
        // Inside a quoted Laravel string phpactor only adds noise.
        $line = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);
        $before = $this->textBefore($uri, $line, $character);
        if ($before !== null && $this->insideQuotedString($before)) {
            return $own;
        }
        $merged = $own;
        $backends = [];
        if ($this->proxyReady()) {
            $backends[] = [$this->proxy, 5.0];
        }
        if ($this->phpBackendReady()) {
            $backends[] = [$this->phpBackend, 2.0];
        }
        foreach ($backends as [$backend, $timeout]) {
            $id = $this->nextInternalId();
            if (!$backend->requestInternal($id, 'textDocument/completion', $params)) {
                continue;
            }
            $response = $backend->waitFor($id, $timeout);
            $foreign = $response['result'] ?? [];
            if (is_array($foreign) && isset($foreign['items'])) {
                $foreign = $foreign['items'];
            }
            if (!is_array($foreign)) {
                continue;
            }
            $merged = $this->mergeCompletions($merged, $foreign);
            if (count($merged) >= 400) {
                break;
            }
        }

        return $merged;
    }

    private function completionOwn(array $params): array
    {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $line = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);
        $before = $this->textBefore($uri, $line, $character);
        if ($before === null || $this->symbols === null) {
            return [];
        }
        $text = $this->documents[$uri] ?? '';
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));

        if ($this->isBladeUri($uri)) {
            $blade = $this->blade();
            if ($blade !== null) {
                $items = $blade->complete($text, $line, $character, $path);
                if ($items !== null) {
                    return $items;
                }
            }
        }

        if (preg_match('/\buse\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)$/', $before, $match)) {
            $items = $this->namespaceItems($match[1], $line, $character);
            if ($items !== []) {
                return $items;
            }
        }

        if (preg_match('/\bconfig\(\s*\'([^\']*)$/', $before, $match)) {
            return $this->configItems($match[1], $line, $character);
        }
        if (preg_match('/\bview\(\s*\'([^\']*)$/', $before, $match)) {
            return $this->viewItems($match[1], $line, $character);
        }
        if (preg_match('/\broute\(\s*\'([^\']*)$/', $before, $match)) {
            return $this->routeItems($match[1], $line, $character);
        }
        if (preg_match('/\broute\(\s*\'([^\']+)\'\s*,\s*\[\s*$/', $before, $match)) {
            return $this->routeParameterItems($match[1]);
        }
        if (preg_match('/\benv\(\s*\'([^\']*)$/', $before, $match)) {
            return $this->envItems($match[1], $line, $character);
        }

        if (preg_match('/\b(?:__|trans|trans_choice)\(\s*\'([^\']*)$/', $before, $match)
            || preg_match('/@lang\(\s*\'([^\']*)$/', $before, $match)) {
            return $this->translationItems($match[1], $line, $character);
        }

        if (($this->documentLanguages[$uri] ?? '') === 'Blade' && preg_match('/@([a-z_]*)$/', $before, $match)) {
            return $this->directiveItems($match[1], $line, $character);
        }

        if (preg_match('/(?:authorize|can|cannot|allows|denies)\(\s*\'([^\']*)$/', $before, $match)) {
            return $this->policyItems($match[1], $line, $character);
        }

        if (preg_match('/\$request->(input|get|post|has|filled|string|integer|boolean|date|array)\(\s*\'([^\']*)$/', $before, $match)) {
            return $this->requestFieldItems($uri, $text, $line, $character, $match[2]);
        }

        if ($this->isValidationContext($text, $line) && preg_match('/\'([a-z_]*(?:\|[a-z_]*)*)$/', $before, $match)) {
            return $this->ruleItems($match[1], $line, $character);
        }

        if (preg_match('/\[?\s*([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::class\s*,\s*[\'"]([A-Za-z0-9_]*)$/', $before, $match)) {
            return $this->controllerMethodItems($match[1], $match[2]);
        }
        if (preg_match('/[\'"]([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)@([A-Za-z0-9_]*)$/', $before, $match)) {
            return $this->controllerMethodItems($match[1], $match[2]);
        }

        $columnPattern = '/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::(' . implode('|', self::COLUMN_METHODS) . ')\(\s*\'([^\']*)$/';
        if (preg_match($columnPattern, $before, $match)) {
            $columns = $this->symbols->columnsFor($match[1]);
            $types = $this->symbols->columnTypesFor($match[1]);

            return $this->quotedItems(
                $columns,
                $match[3],
                $line,
                $character,
                5,
                static fn (string $label): string => (string) ($types[$label] ?? 'column')
            );
        }

        // Multi-line statements: join the previous lines so the column (or
        // enum value) after a dangling `Model::where(` still resolves.
        $joined = $this->logicalBefore($text, $line, $character);
        if ($joined !== $before && preg_match_all('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::(' . implode('|', self::COLUMN_METHODS) . ')\(\s*\'([^\'\n]*)$/', $joined, $all, PREG_SET_ORDER) && $all !== []) {
            $match = end($all);
            $columns = $this->symbols->columnsFor($match[1]);
            $types = $this->symbols->columnTypesFor($match[1]);

            return $this->quotedItems(
                $columns,
                $match[3],
                $line,
                $character,
                5,
                static fn (string $label): string => (string) ($types[$label] ?? 'column')
            );
        }
        if ($joined !== $before && preg_match_all('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::where\(\s*\'([^\']+)\'\s*,\s*\'([^\'\n]*)$/', $joined, $all, PREG_SET_ORDER) && $all !== []) {
            $match = end($all);
            $enum = $this->symbols?->modelFor($match[1])['enumCasts'][$match[2]] ?? null;
            if ($enum !== null) {
                return $this->enumValueItems($enum, $match[3], $line, $character);
            }
        }

        if (preg_match('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::where\(\s*\'([^\']+)\'\s*,\s*\'([^\']*)$/', $before, $match)) {
            $enum = $this->symbols?->modelFor($match[1])['enumCasts'][$match[2]] ?? null;
            if ($enum !== null) {
                return $this->enumValueItems($enum, $match[3], $line, $character);
            }
        }

        if (preg_match('/\$([A-Za-z_][A-Za-z0-9_]*)->([A-Za-z0-9_]+)->([A-Za-z0-9_]*)$/', $before, $match)) {
            $type = $this->inferVariableType($text, $match[1]);
            $enum = $type !== null ? ($this->symbols?->modelFor($type)['enumCasts'][$match[2]] ?? null) : null;
            if ($enum !== null) {
                return $this->enumItems($enum, $match[3], $line, $character);
            }
        }

        if (preg_match('/\$request->([A-Za-z0-9_]*)$/', $before, $match)) {
            [$fields, $rules] = $this->requestContext($uri, $text, $line);

            return $this->quotedItems(
                $fields,
                $match[1],
                $line,
                $character,
                5,
                static fn (string $field): string => $rules[$field] ?? 'request field'
            );
        }

        $eloquent = $this->eloquent();
        if ($eloquent !== null) {
            $chain = $eloquent->chainAt($text, $line, $character, $path);
            if ($chain !== null) {
                $items = $this->chainItems($chain, $line, $character);
                if ($items !== []) {
                    return $items;
                }
            }
        }

        if (preg_match('/\$([A-Za-z_][A-Za-z0-9_]*)->([A-Za-z0-9_]*)$/', $before, $match)) {
            $state = $this->resolveVariable($text, $match[1]);
            if (in_array($state['kind'], ['collection', 'paginator'], true)) {
                return $this->collectionItems($match[2]);
            }
            if ($state['class'] !== '') {
                return $this->memberItems($state['class'], $match[2]);
            }
        }

        if (($this->documentLanguages[$uri] ?? '') === 'Blade' && preg_match('/\$([A-Za-z0-9_]*)$/', $before, $match)) {
            return $this->bladeVariableItems($match[1], $line, $character, $uri);
        }

        if (preg_match('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::factory\(\)->([A-Za-z0-9_]*)$/', $before, $match)) {
            $factory = $this->symbols?->factoryFor($match[1]);
            if ($factory !== null) {
                return $this->factoryItems($factory, $match[2]);
            }
        }

        if (preg_match('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Za-z0-9_]*)$/', $before, $match)) {
            $enum = $this->enumFor($match[1]);
            if ($enum !== null) {
                return $this->enumItems($enum, $match[2], $line, $character);
            }
        }

        if (preg_match('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Za-z0-9_]*)$/', $before, $match)) {
            return $this->items($match[1], $match[2]);
        }

        return [];
    }

    /**
     * Completion items for the receiver state returned by Eloquent::chainAt().
     *
     * @param array{state:array{kind:string,class:string},prefix:string,start:int,static:bool,methods:bool} $chain
     * @return list<array<string, mixed>>
     */
    private function chainItems(array $chain, int $line, int $character): array
    {
        $state = $chain['state'] ?? ['kind' => 'unknown', 'class' => ''];
        $kind = (string) ($state['kind'] ?? 'unknown');
        $class = (string) ($state['class'] ?? '');
        $prefix = (string) ($chain['prefix'] ?? '');
        $static = (bool) ($chain['static'] ?? false);
        $methods = (bool) ($chain['methods'] ?? true);
        $items = [];
        if ($kind === 'enum') {
            if (!$methods) {
                $enum = $this->enumFor($class);
                if ($enum !== null) {
                    $items = $this->enumItems($enum, $prefix, $line, $character);
                }
            } elseif ($class !== '') {
                $items = $this->memberItems($class, $prefix);
            }
        } elseif ($kind === 'collection' || $kind === 'paginator') {
            $items = $this->collectionItems($prefix);
        } elseif ($kind === 'request') {
            $form = null;
            if ($class !== '') {
                $forms = $this->symbols?->formRequests() ?? [];
                $form = $forms[$class] ?? $forms['\\' . ltrim($class, '\\')] ?? null;
                if ($form === null) {
                    foreach ($forms as $key => $candidate) {
                        if (ltrim((string) $key, '\\') === ltrim($class, '\\')) {
                            $form = $candidate;
                            break;
                        }
                    }
                }
            }
            $fields = is_array($form) ? ($form['fields'] ?? []) : [];
            $rules = is_array($form) ? ($form['rules'] ?? []) : [];
            if ($fields !== []) {
                $items = $this->quotedItems(
                    $fields,
                    $prefix,
                    $line,
                    $character,
                    5,
                    static fn (string $field): string => (string) ($rules[$field] ?? 'request field')
                );
            }
        } elseif ($class !== '') {
            $items = $static ? $this->items($class, $prefix) : $this->memberItems($class, $prefix);
        }

        return $items;
    }

    /**
     * Current line prefix plus up to 8 previous lines, for multi-line call
     * context matching. The typed prefix always stays on the current line.
     */
    private function logicalBefore(string $text, int $line, int $character): string
    {
        $lines = preg_split('/\R/', $text) ?: [];
        if ($line < 0 || $line >= count($lines)) {
            return '';
        }
        $start = max(0, $line - 8);
        $parts = array_slice($lines, $start, $line - $start);
        $parts[] = substr($lines[$line], 0, max(0, $character));

        return implode("\n", $parts);
    }

    private function namespaceItems(string $prefix, int $line, int $character): array
    {
        if ($this->project === null || !str_starts_with($prefix, 'App\\')) {
            return [];
        }
        $slash = strrpos($prefix, '\\');
        $namespace = $slash === false ? $prefix : substr($prefix, 0, $slash);
        $typed = $slash === false ? '' : substr($prefix, $slash + 1);
        $relative = substr($namespace, 4);
        $dir = $this->project . '/app' . ($relative !== '' ? '/' . str_replace('\\', '/', $relative) : '');
        if (!is_dir($dir)) {
            return [];
        }

        $start = max(0, $character - strlen($typed));
        $items = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $name = $entry;
                $newText = $entry . '\\';
                $kind = 9;
                $detail = 'namespace';
            } elseif (str_ends_with($entry, '.php')) {
                $name = substr($entry, 0, -4);
                $newText = $name;
                $kind = 7;
                $detail = $namespace . '\\' . $name;
            } else {
                continue;
            }
            if ($typed !== '' && stripos($name, $typed) !== 0) {
                continue;
            }
            $items[] = [
                'label' => $name,
                'kind' => $kind,
                'detail' => $detail,
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => $newText,
                ],
                'sortText' => (stripos($name, $typed) === 0 ? '0-' : '1-') . strtolower($name),
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    private function configItems(string $prefix, int $line, int $character): array
    {
        $config = $this->symbols?->config() ?? [];
        $labels = array_keys($config);
        $details = [];
        foreach ($config as $key => $entry) {
            $details[$key] = ($entry['leaf'] ?? false ? 'value' : 'group')
                . ($entry['file'] ? ' · ' . basename((string) $entry['file']) : '');
        }

        return $this->quotedItems($labels, $prefix, $line, $character, 9, static fn (string $label): string => $details[$label] ?? 'config');
    }

    private function viewItems(string $prefix, int $line, int $character): array
    {
        $views = $this->symbols?->views() ?? [];

        return $this->quotedItems(
            array_keys($views),
            $prefix,
            $line,
            $character,
            9,
            static fn (string $label): string => $views[$label] ?? 'view'
        );
    }

    private function routeItems(string $prefix, int $line, int $character): array
    {
        $routes = $this->symbols?->routes() ?? [];
        $details = [];
        foreach ($routes as $name => $route) {
            $details[$name] = implode('|', $route['methods'] ?? []) . ' ' . ($route['uri'] ?? '');
        }

        return $this->quotedItems(
            array_keys($routes),
            $prefix,
            $line,
            $character,
            9,
            static fn (string $label): string => $details[$label] ?? 'route'
        );
    }

    private function envItems(string $prefix, int $line, int $character): array
    {
        return $this->quotedItems(
            $this->symbols?->envKeys() ?? [],
            $prefix,
            $line,
            $character,
            9,
            static fn (string $label): string => 'env'
        );
    }

    private function translationItems(string $prefix, int $line, int $character): array
    {
        $translations = $this->symbols?->translations() ?? [];
        $files = [];
        foreach ($translations as $key => $file) {
            $files[$key] = basename((string) $file);
        }

        return $this->quotedItems(
            array_keys($translations),
            $prefix,
            $line,
            $character,
            9,
            static fn (string $label): string => $files[$label] ?? 'translation'
        );
    }

    private function directiveItems(string $prefix, int $line, int $character): array
    {
        $lower = strtolower($prefix);
        $start = max(0, $character - strlen($prefix) - 1);
        $items = [];
        foreach (self::BLADE_DIRECTIVES as $name => $doc) {
            if ($lower !== '' && !str_starts_with(strtolower($name), $lower)) {
                continue;
            }
            $items[] = [
                'label' => '@' . $name,
                'kind' => 14,
                'detail' => $doc,
                'documentation' => ['kind' => 'markdown', 'value' => "**@{$name}**\n\n{$doc}"],
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => '@' . $name,
                ],
                'sortText' => (str_starts_with(strtolower($name), $lower) ? '0-' : '1-') . strtolower($name),
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    private function enumFor(string $class): ?array
    {
        $class = ltrim($class, '\\');
        $enums = $this->symbols?->enums() ?? [];
        if (isset($enums[$class])) {
            return $enums[$class];
        }
        foreach ($enums as $fqcn => $enum) {
            if (Symbols::short($fqcn) === $class) {
                return $enum;
            }
        }

        return null;
    }

    private function enumValueItems(array $enum, string $prefix, int $line, int $character): array
    {
        $lower = strtolower($prefix);
        $start = max(0, $character - strlen($prefix));
        $class = (string) ($enum['class'] ?? '');
        $items = [];
        foreach ($enum['cases'] ?? [] as $case) {
            $value = (string) ($case['value'] ?? '');
            if ($lower !== '' && !str_starts_with(strtolower($value), $lower)) {
                continue;
            }
            $items[] = [
                'label' => $value,
                'kind' => 12,
                'detail' => $class . '::' . $case['name'],
                'documentation' => ['kind' => 'markdown', 'value' => "`{$class}::{$case['name']}`"],
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => $value,
                ],
                'sortText' => $value,
            ];
        }

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    private function enumItems(array $enum, string $prefix, int $line, int $character): array
    {
        $lower = strtolower($prefix);
        $start = max(0, $character - strlen($prefix));
        $class = (string) ($enum['class'] ?? '');
        $items = [];
        foreach ($enum['cases'] ?? [] as $case) {
            $name = (string) $case['name'];
            if ($lower !== '' && !str_contains(strtolower($name), $lower)) {
                continue;
            }
            $value = (string) ($case['value'] ?? '');
            $items[] = [
                'label' => $name,
                'kind' => 20,
                'detail' => $class . '::' . $name . ' = ' . var_export($case['value'] ?? null, true),
                'documentation' => ['kind' => 'markdown', 'value' => "`{$class}::{$name}`\n\nValue: `{$value}`"],
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => $name,
                ],
                'sortText' => (str_starts_with(strtolower($name), $lower) ? '0-' : '1-') . strtolower($name),
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    private function policyItems(string $prefix, int $line, int $character): array
    {
        $abilities = [];
        foreach ($this->symbols?->policies() ?? [] as $class => $policy) {
            foreach ($policy['methods'] ?? [] as $method) {
                $abilities[(string) $method['name']] ??= (string) $class;
            }
        }

        return $this->quotedItems(
            array_keys($abilities),
            $prefix,
            $line,
            $character,
            2,
            static fn (string $label): string => $abilities[$label] ?? 'policy'
        );
    }

    private function bladeVariableItems(string $prefix, int $line, int $character, string $uri): array
    {
        $variables = [
            'loop' => 'The @foreach loop variable',
            'errors' => 'Validation error bag',
            'message' => 'Session status message',
            'component' => 'Current component data',
            'slot' => 'Component slot',
            'attributes' => 'Component attributes',
            '__env' => 'The view environment',
        ];

        $text = $this->documents[$uri] ?? '';
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $view = $this->symbols?->viewNameForFile($path);
        if ($view !== null) {
            foreach ($this->symbols?->viewData()[$view] ?? [] as $name) {
                $variables[$name] ??= 'Passed by the controller';
            }
        }
        if (preg_match_all('/@props\(\s*\[(.*?)\]/s', $text, $matches)) {
            foreach ($matches[1] as $list) {
                if (preg_match_all('/[\'"]([A-Za-z0-9_]+)[\'"]/', $list, $names)) {
                    foreach ($names[1] as $name) {
                        $variables[$name] ??= 'Component prop';
                    }
                }
            }
        }
        if (preg_match_all('/@foreach\s*\([^)]*\bas\s+\$([A-Za-z_]\w*)/', $text, $matches)) {
            foreach ($matches[1] as $name) {
                $variables[$name] ??= 'Loop item';
            }
        }
        $lower = strtolower($prefix);
        $start = max(0, $character - strlen($prefix) - 1);
        $items = [];
        foreach ($variables as $name => $doc) {
            if ($lower !== '' && !str_starts_with(strtolower($name), $lower)) {
                continue;
            }
            $items[] = [
                'label' => '$' . $name,
                'kind' => 6,
                'detail' => $doc,
                'documentation' => ['kind' => 'markdown', 'value' => "**\${$name}**\n\n{$doc}"],
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => '$' . $name,
                ],
                'sortText' => $name,
            ];
        }

        return $items;
    }

    private function factoryItems(array $factory, string $prefix): array
    {
        $lower = strtolower($prefix);
        $items = [];
        foreach ($factory['methods'] ?? [] as $method) {
            if ($lower !== '' && !str_contains(strtolower($method['name']), $lower)) {
                continue;
            }
            $items[] = [
                'label' => $method['name'],
                'kind' => 2,
                'detail' => $method['signature'],
                'documentation' => ['kind' => 'markdown', 'value' => $this->markdown($method)],
                'insertText' => $method['name'],
                'sortText' => (str_starts_with(strtolower($method['name']), $lower) ? '0-' : '1-') . $method['name'],
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    private function controllerMethodItems(string $class, string $prefix): array
    {
        $controller = $this->symbols?->controllerFor($class);
        if ($controller === null) {
            return [];
        }
        $lower = strtolower($prefix);
        $items = [];
        foreach ($controller['methods'] ?? [] as $method) {
            if ($lower !== '' && !str_contains(strtolower($method['name']), $lower)) {
                continue;
            }
            $items[] = [
                'label' => $method['name'],
                'kind' => 2,
                'detail' => $method['signature'],
                'documentation' => ['kind' => 'markdown', 'value' => $this->markdown($method)],
                'insertText' => $method['name'],
                'sortText' => (str_starts_with(strtolower($method['name']), $lower) ? '0-' : '1-') . $method['name'],
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    private function requestFieldItems(string $uri, string $text, int $line, int $character, string $prefix): array
    {
        [$fields, $rules] = $this->requestContext($uri, $text, $line);

        return $this->quotedItems(
            $fields,
            $prefix,
            $line,
            $character,
            5,
            static fn (string $field): string => $rules[$field] ?? 'request field'
        );
    }

    private function ruleItems(string $typed, int $line, int $character): array
    {
        $segments = explode('|', $typed);
        $prefix = strtolower((string) array_pop($segments));
        $start = max(0, $character - strlen($prefix));
        $items = [];
        foreach (self::VALIDATION_RULES as $rule => $doc) {
            if ($prefix !== '' && !str_starts_with($rule, $prefix)) {
                continue;
            }
            $items[] = [
                'label' => $rule,
                'kind' => 14,
                'detail' => $doc,
                'documentation' => ['kind' => 'markdown', 'value' => "**{$rule}**\n\n{$doc}"],
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => $rule,
                ],
                'sortText' => (str_starts_with($rule, $prefix) ? '0-' : '1-') . $rule,
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function requestContext(string $uri, string $text, int $line): array
    {
        $fields = [];
        $rules = [];
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $class = $this->classFromFile($path);
        $method = $this->currentMethodName($text, $line);

        if ($class !== null) {
            if ($method !== null) {
                $info = $this->symbols?->requestInfo($class, $method);
                if ($info !== null) {
                    $fields = array_merge($fields, $info['fields'] ?? []);
                    $rules += $info['rules'] ?? [];
                    $formRequest = $info['formRequest'] ?? null;
                    if ($formRequest !== null) {
                        $request = $this->symbols?->formRequests()[$formRequest] ?? null;
                        if ($request !== null) {
                            $fields = array_merge($fields, $request['fields'] ?? []);
                            $rules += $request['rules'] ?? [];
                        }
                    }
                }
            }
            $own = $this->symbols?->formRequests()[$class] ?? null;
            if ($own !== null) {
                $fields = array_merge($fields, $own['fields'] ?? []);
                $rules += $own['rules'] ?? [];
            }
        }

        if (preg_match_all('/\$request->(?:input|get|post|has|filled|string|integer|boolean|date|array)\(\s*[\'"]([A-Za-z0-9_.*]+)[\'"]/', $text, $matches)) {
            $fields = array_merge($fields, $matches[1]);
        }

        return [array_values(array_unique($fields)), $rules];
    }

    private function currentMethodName(string $text, int $line): ?string
    {
        $lines = preg_split('/\R/', $text) ?: [];
        for ($i = min($line, count($lines) - 1); $i >= 0; $i--) {
            if (preg_match('/function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $lines[$i], $match)) {
                return $match[1];
            }
        }

        return null;
    }

    private function isValidationContext(string $text, int $line): bool
    {
        $lines = preg_split('/\R/', $text) ?: [];
        $context = implode("\n", array_slice($lines, max(0, $line - 4), 6));

        return (bool) preg_match('/validate\s*\(|function\s+rules\s*\(|=>\s*\[?\s*[\'"]/', $context);
    }

    private function collectionItems(string $prefix): array
    {
        $lower = strtolower($prefix);
        $items = [];
        foreach (self::COLLECTION_METHODS as $name => $doc) {
            if (!$this->matches($name, $lower)) {
                continue;
            }
            $items[] = [
                'label' => $name,
                'kind' => 2,
                'detail' => 'Collection method',
                'documentation' => ['kind' => 'markdown', 'value' => "**{$name}**\n\n{$doc}"],
                'insertText' => $name,
                'sortText' => (str_starts_with(strtolower($name), $lower) ? '0-' : '1-') . strtolower($name),
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    private function memberItems(string $class, string $prefix): array
    {
        $lower = strtolower($prefix);
        $items = [];
        $model = $this->symbols?->modelFor($class);
        if ($model !== null) {
            foreach ($model['relations'] ?? [] as $name => $relation) {
                if (!$this->matches($name, $lower)) {
                    continue;
                }
                $detail = (string) ($relation['type'] ?? 'relation') . ' → ' . (string) ($relation['related'] ?? '');
                $items[] = $this->fieldItem($name, 7, $detail, '0-', 'relation');
            }
            $types = $model['columnTypes'] ?? [];
            $casts = $model['casts'] ?? [];
            foreach ($model['columns'] ?? [] as $column) {
                if (!$this->matches($column, $lower)) {
                    continue;
                }
                $type = (string) ($casts[$column] ?? $types[$column] ?? 'column');
                $items[] = $this->fieldItem($column, 5, $type, '1-', isset($casts[$column]) ? 'cast' : 'column');
            }
            foreach ($model['accessors'] ?? [] as $name => $accessor) {
                if (!$this->matches((string) $name, $lower)) {
                    continue;
                }
                $items[] = $this->fieldItem((string) $name, 5, (string) ($accessor['type'] ?? 'accessor'), '1-', 'accessor');
            }
        }
        foreach ($this->items($class, $prefix) as $item) {
            $items[] = $item;
        }

        $seen = [];
        $unique = [];
        foreach ($items as $item) {
            if (isset($seen[$item['label']])) {
                continue;
            }
            $seen[$item['label']] = true;
            $unique[] = $item;
        }

        return array_slice($unique, 0, self::MAX_ITEMS);
    }

    private function fieldItem(string $name, int $kind, string $detail, string $sortPrefix, string $note): array
    {
        return [
            'label' => $name,
            'kind' => $kind,
            'detail' => $detail,
            'documentation' => ['kind' => 'markdown', 'value' => "```php\n{$detail}\n```\n\n{$note}"],
            'insertText' => $name,
            'sortText' => $sortPrefix . $name,
        ];
    }

    /**
     * Items inside a quoted string. Uses an explicit textEdit so the whole
     * prefix is replaced, not just the last dot segment.
     */
    private function quotedItems(array $labels, string $prefix, int $line, int $character, int $kind, callable $detail): array
    {
        $lower = strtolower($prefix);
        $start = max(0, $character - strlen($prefix));
        $items = [];
        foreach ($labels as $label) {
            $label = (string) $label;
            if ($lower !== '' && !str_contains(strtolower($label), $lower)) {
                continue;
            }
            $items[] = [
                'label' => $label,
                'kind' => $kind,
                'detail' => $detail($label),
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => $label,
                ],
                'sortText' => (str_starts_with(strtolower($label), $lower) ? '0-' : '1-') . $label,
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    private function items(string $class, string $prefix): array
    {
        $methods = $this->symbols?->methodsFor($class) ?? [];
        if ($methods === []) {
            return [];
        }
        $lower = strtolower($prefix);
        $filtered = array_values(array_filter($methods, static function (array $method) use ($lower): bool {
            return $lower === '' || str_contains(strtolower($method['name']), $lower);
        }));
        $common = array_flip([
            'query', 'where', 'whereIn', 'whereNotIn', 'orWhere', 'with', 'find', 'findOrFail',
            'first', 'firstOrFail', 'all', 'get', 'create', 'make', 'updateOrCreate', 'firstOrCreate',
            'paginate', 'orderBy', 'latest', 'oldest', 'pluck', 'count', 'exists', 'update', 'delete',
            'save', 'refresh', 'load',
        ]);
        usort($filtered, static function (array $a, array $b) use ($lower, $common): int {
            $aStart = str_starts_with(strtolower($a['name']), $lower) ? 0 : 1;
            $bStart = str_starts_with(strtolower($b['name']), $lower) ? 0 : 1;
            $aCommon = $common[$a['name']] ?? PHP_INT_MAX;
            $bCommon = $common[$b['name']] ?? PHP_INT_MAX;

            return [$aStart, $aCommon, strtolower($a['name'])] <=> [$bStart, $bCommon, strtolower($b['name'])];
        });

        $items = [];
        foreach (array_slice($filtered, 0, self::MAX_ITEMS) as $method) {
            $items[] = [
                'label' => $method['name'],
                'kind' => 2,
                'detail' => $method['signature'],
                'documentation' => ['kind' => 'markdown', 'value' => $this->markdown($method)],
                'insertText' => $method['name'],
                'sortText' => sprintf('2-%d-%s', str_starts_with(strtolower($method['name']), $lower) ? 0 : 1, $method['name']),
            ];
        }

        return $items;
    }

    /* ------------------------------------------------------------------ hover */

    private function hover(array $params): ?array
    {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $lineNo = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);
        $text = $this->documents[$uri] ?? '';
        $lines = preg_split('/\R/', $text) ?: [];
        $line = $lines[$lineNo] ?? '';
        if ($this->symbols === null) {
            return null;
        }
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));

        if ($this->isBladeUri($uri) && ($blade = $this->blade()) !== null) {
            $result = $blade->hover($text, $lineNo, $character, $path);
            if ($result !== null) {
                return $result;
            }
        }

        foreach (['/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Za-z0-9_]+)/', '/\$([A-Za-z_][A-Za-z0-9_]*)->([A-Za-z0-9_]+)/'] as $pattern) {
            if (!preg_match_all($pattern, $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }
            foreach ($matches as $match) {
                $start = $match[2][1];
                $end = $start + strlen($match[2][0]);
                if ($character < $start || $character > $end) {
                    continue;
                }
                $class = $match[1][0];
                if ($match[0][0][0] === '$') {
                    $class = $this->inferVariableType($text, $class) ?? $class;
                }
                $info = $this->methodByName($class, $match[2][0]);
                if ($info !== null) {
                    return [
                        'contents' => ['kind' => 'markdown', 'value' => $this->markdown($info)],
                        'range' => [
                            'start' => ['line' => $lineNo, 'character' => $start],
                            'end' => ['line' => $lineNo, 'character' => $end],
                        ],
                    ];
                }
            }
        }

        $eloquent = $this->eloquent();
        if ($eloquent !== null) {
            $member = $eloquent->memberAt($text, $lineNo, $character, $path);
            if ($member !== null) {
                $result = $this->memberHover($member, $text);
                if ($result !== null) {
                    return $result;
                }
            }
        }

        if (preg_match_all('/\b(config|view|route|env)\(\s*\'([^\']*)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $start = $match[2][1];
                $end = $start + strlen($match[2][0]);
                if ($character < $start || $character > $end) {
                    continue;
                }
                $value = $this->resolveStringCall($match[1][0], $match[2][0]);
                if ($value !== null) {
                    return [
                        'contents' => ['kind' => 'markdown', 'value' => "```\n{$match[1][0]}('{$match[2][0]}')\n```\n\n{$value}"],
                        'range' => [
                            'start' => ['line' => $lineNo, 'character' => $start],
                            'end' => ['line' => $lineNo, 'character' => $end],
                        ],
                    ];
                }
            }
        }

        if (preg_match_all('/\$request->([A-Za-z0-9_]+)/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (!$this->inRange($character, $match[1][1], strlen($match[1][0]))) {
                    continue;
                }
                [, $rules] = $this->requestContext($uri, $text, $lineNo);
                $rule = $rules[$match[1][0]] ?? null;
                if ($rule !== null) {
                    return [
                        'contents' => ['kind' => 'markdown', 'value' => "`{$match[1][0]}`\n\nValidation: `{$rule}`"],
                        'range' => [
                            'start' => ['line' => $lineNo, 'character' => $match[1][1]],
                            'end' => ['line' => $lineNo, 'character' => $match[1][1] + strlen($match[1][0])],
                        ],
                    ];
                }
            }
        }

        if (preg_match_all('/\b(?:__|trans|trans_choice|@lang)\(\s*\'([^\']*)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (!$this->inRange($character, $match[1][1], strlen($match[1][0]))) {
                    continue;
                }
                $file = $this->symbols->translations()[$match[1][0]] ?? null;
                if ($file !== null) {
                    return [
                        'contents' => ['kind' => 'markdown', 'value' => "`{$match[1][0]}`\n\nTranslation: `{$file}`"],
                        'range' => [
                            'start' => ['line' => $lineNo, 'character' => $match[1][1]],
                            'end' => ['line' => $lineNo, 'character' => $match[1][1] + strlen($match[1][0])],
                        ],
                    ];
                }
            }
        }

        if (preg_match_all('/(?:authorize|can|cannot|allows|denies)\(\s*\'([^\']*)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (!$this->inRange($character, $match[1][1], strlen($match[1][0]))) {
                    continue;
                }
                $method = $this->policyMethod($match[1][0]);
                if ($method !== null) {
                    return [
                        'contents' => ['kind' => 'markdown', 'value' => $this->markdown($method) . "\n\nPolicy: `{$method['policy']}`"],
                        'range' => [
                            'start' => ['line' => $lineNo, 'character' => $match[1][1]],
                            'end' => ['line' => $lineNo, 'character' => $match[1][1] + strlen($match[1][0])],
                        ],
                    ];
                }
            }
        }

        if (preg_match_all('/\$request->(?:input|get|post|has|filled|string|integer|boolean|date|array)\(\s*\'([^\']*)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (!$this->inRange($character, $match[1][1], strlen($match[1][0]))) {
                    continue;
                }
                [, $rules] = $this->requestContext($uri, $text, $lineNo);
                $rule = $rules[$match[1][0]] ?? null;
                if ($rule !== null) {
                    return [
                        'contents' => ['kind' => 'markdown', 'value' => "`{$match[1][0]}`\n\nValidation: `{$rule}`"],
                        'range' => [
                            'start' => ['line' => $lineNo, 'character' => $match[1][1]],
                            'end' => ['line' => $lineNo, 'character' => $match[1][1] + strlen($match[1][0])],
                        ],
                    ];
                }
            }
        }

        if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)->([A-Za-z0-9_]+)->([A-Za-z0-9_]+)/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $start = $match[3][1];
                $end = $start + strlen($match[3][0]);
                if ($character < $start || $character > $end) {
                    continue;
                }
                $type = $this->inferVariableType($text, $match[1][0]);
                $enum = $type !== null ? ($this->symbols->modelFor($type)['enumCasts'][$match[2][0]] ?? null) : null;
                if ($enum === null) {
                    continue;
                }
                foreach ($enum['cases'] ?? [] as $case) {
                    if ($case['name'] !== $match[3][0]) {
                        continue;
                    }

                    return [
                        'contents' => ['kind' => 'markdown', 'value' => "`{$enum['class']}::{$case['name']}`\n\nValue: `{$case['value']}`"],
                        'range' => [
                            'start' => ['line' => $lineNo, 'character' => $start],
                            'end' => ['line' => $lineNo, 'character' => $end],
                        ],
                    ];
                }
            }
        }

        if (preg_match_all('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Za-z0-9_]+)/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $start = $match[2][1];
                $end = $start + strlen($match[2][0]);
                if ($character < $start || $character > $end) {
                    continue;
                }
                $enum = $this->enumFor($match[1][0]);
                if ($enum === null) {
                    continue;
                }
                foreach ($enum['cases'] ?? [] as $case) {
                    if ($case['name'] !== $match[2][0]) {
                        continue;
                    }

                    return [
                        'contents' => ['kind' => 'markdown', 'value' => "`{$match[1][0]}::{$case['name']}`\n\nValue: `{$case['value']}`"],
                        'range' => [
                            'start' => ['line' => $lineNo, 'character' => $start],
                            'end' => ['line' => $lineNo, 'character' => $end],
                        ],
                    ];
                }
            }
        }

        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $declared = $this->declaredMethodAt($line, $character);
        if ($declared !== null) {
            $class = $this->classFromFile($path);
            if ($class !== null) {
                $routes = $this->symbols->routesForAction($class, $declared);
                if ($routes !== []) {
                    $routeLines = [];
                    foreach ($routes as $route) {
                        $lineText = '- `' . implode('|', $route['methods'] ?? []) . ' '
                            . ($route['uri'] ?? '') . '`'
                            . (($route['name'] ?? '') !== '' ? ' · `' . $route['name'] . '`' : '');
                        if (($route['middleware'] ?? []) !== []) {
                            $lineText .= ' · middleware: `' . implode(', ', $route['middleware']) . '`';
                        }
                        $routeLines[] = $lineText;
                    }

                    return ['contents' => ['kind' => 'markdown', 'value' => "**Routes**\n\n" . implode("\n", $routeLines)]];
                }
            }
        }

        return null;
    }

    private function declaredMethodAt(string $line, int $character): ?string
    {
        if (!preg_match('/function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $line, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $start = $match[1][1];
        $end = $start + strlen($match[1][0]);

        return $character >= $start - 12 && $character <= $end + 6 ? $match[1][0] : null;
    }

    private function classFromFile(string $path): ?string
    {
        $pos = strpos($path, '/app/');
        if ($pos === false) {
            return null;
        }
        $class = 'App\\' . str_replace(['/', '.php'], ['\\', ''], substr($path, $pos + 5));
        foreach ($this->symbols?->controllers() ?? [] as $fqcn => $controller) {
            if (strcasecmp($fqcn, $class) === 0) {
                return $fqcn;
            }
        }

        return $class;
    }

    private function routeParameterItems(string $name): array
    {
        $route = $this->symbols?->routes()[$name] ?? null;
        if ($route === null) {
            return [];
        }
        preg_match_all('/\{([A-Za-z0-9_]+)\??\}/', (string) ($route['uri'] ?? ''), $matches);
        $items = [];
        foreach (array_values(array_unique($matches[1])) as $parameter) {
            $items[] = [
                'label' => "'" . $parameter . "'",
                'kind' => 5,
                'detail' => 'route parameter',
                'insertText' => "'" . $parameter . "' => ",
                'sortText' => $parameter,
            ];
        }

        return $items;
    }

    private function resolveStringCall(string $kind, string $value): ?string
    {
        if ($kind === 'config') {
            return isset($this->symbols?->config()[$value]) ? 'Config key' : null;
        }
        if ($kind === 'view') {
            return $this->symbols?->views()[$value] ?? null;
        }
        if ($kind === 'route') {
            $route = $this->symbols?->routes()[$value] ?? null;
            if ($route === null) {
                return null;
            }
            $text = implode('|', $route['methods'] ?? []) . ' ' . ($route['uri'] ?? '');
            if (preg_match_all('/\{([A-Za-z0-9_]+)\??\}/', (string) ($route['uri'] ?? ''), $params)) {
                $text .= "\n\nParameters: `" . implode(', ', array_unique($params[1])) . '`';
            }
            if (($route['middleware'] ?? []) !== []) {
                $text .= "\n\nMiddleware: `" . implode(', ', $route['middleware']) . '`';
            }

            return $text;
        }
        if ($kind === 'env') {
            return in_array($value, $this->symbols?->envKeys() ?? [], true) ? 'Environment key' : null;
        }

        return null;
    }

    /* ------------------------------------------------------------- definition */

    private function definition(array $params): ?array
    {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $lineNo = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);
        $text = $this->documents[$uri] ?? '';
        $lines = preg_split('/\R/', $text) ?: [];
        $line = $lines[$lineNo] ?? '';
        if ($this->symbols === null) {
            return null;
        }

        if ($this->isBladeUri($uri) && ($blade = $this->blade()) !== null) {
            $result = $blade->definition($text, $lineNo, $character, $path);
            if ($result !== null) {
                return $result;
            }
        }

        if (preg_match_all('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::factory\(\)->([A-Za-z0-9_]+)/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (!$this->inRange($character, $match[2][1], strlen($match[2][0]))) {
                    continue;
                }
                $factory = $this->symbols->factoryFor($match[1][0]);
                foreach ($factory['methods'] ?? [] as $method) {
                    if ($method['name'] === $match[2][0] && !empty($method['file'])) {
                        return $this->location((string) $method['file'], (int) ($method['line'] ?? 1));
                    }
                }
            }
        }

        if (preg_match_all('/\b(config|view|route)\(\s*\'([^\']*)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (!$this->inRange($character, $match[2][1], strlen($match[2][0]))) {
                    continue;
                }
                $kind = $match[1][0];
                $name = $match[2][0];
                if ($kind === 'config') {
                    $entry = $this->symbols->config()[$name] ?? null;

                    return $entry && $entry['file'] ? $this->location((string) $entry['file'], 1) : null;
                }
                if ($kind === 'view') {
                    $file = $this->symbols->views()[$name] ?? null;

                    return $file ? $this->location($file, 1) : null;
                }
                $route = $this->symbols->routes()[$name] ?? null;
                if ($route === null) {
                    return null;
                }
                if (!empty($route['routeFile'])) {
                    return $this->location((string) $route['routeFile'], (int) ($route['routeLine'] ?? 1));
                }

                return $this->location($route['file'] ?? null, $route['line'] ?? null);
            }
        }

        if (preg_match_all('/\b(?:__|trans|trans_choice|@lang)\(\s*\'([^\']*)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (!$this->inRange($character, $match[1][1], strlen($match[1][0]))) {
                    continue;
                }
                $file = $this->symbols->translations()[$match[1][0]] ?? null;

                return $file !== null ? $this->location($file, 1) : null;
            }
        }

        if (preg_match_all('/(?:authorize|can|cannot|allows|denies)\(\s*\'([^\']*)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (!$this->inRange($character, $match[1][1], strlen($match[1][0]))) {
                    continue;
                }
                $method = $this->policyMethod($match[1][0]);
                if ($method !== null && !empty($method['file'])) {
                    return $this->location((string) $method['file'], (int) ($method['line'] ?? 1));
                }
            }
        }

        if (preg_match_all('/[A-Za-z_\\\\][A-Za-z0-9_\\\\]*::class\s*,\s*[\'"]([A-Za-z0-9_]+)[\'"]/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (!$this->inRange($character, $match[1][1], strlen($match[1][0]))) {
                    continue;
                }
                if (preg_match('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::class/', substr($line, 0, $match[1][1]), $classMatch)) {
                    $controller = $this->symbols->controllerFor($classMatch[1]);
                    foreach ($controller['methods'] ?? [] as $method) {
                        if ($method['name'] === $match[1][0] && !empty($method['file'])) {
                            return $this->location((string) $method['file'], (int) ($method['line'] ?? 1));
                        }
                    }
                }
            }
        }

        foreach (['/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Za-z0-9_]+)/', '/\$([A-Za-z_][A-Za-z0-9_]*)->([A-Za-z0-9_]+)/'] as $pattern) {
            if (!preg_match_all($pattern, $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }
            foreach ($matches as $match) {
                if (!$this->inRange($character, $match[2][1], strlen($match[2][0]))) {
                    continue;
                }
                $class = $match[1][0];
                if ($match[0][0][0] === '$') {
                    $class = $this->inferVariableType($text, $class) ?? $class;
                    $relation = $this->symbols->relationsFor($class)[$match[2][0]] ?? null;
                    if ($relation !== null && !empty($relation['file'])) {
                        return $this->location((string) $relation['file'], (int) ($relation['line'] ?? 1));
                    }
                }
                $info = $this->methodByName($class, $match[2][0]);
                if ($info !== null && !empty($info['file'])) {
                    return $this->location((string) $info['file'], (int) ($info['line'] ?? 1));
                }
            }
        }

        $eloquent = $this->eloquent();
        if ($eloquent !== null) {
            $member = $eloquent->memberAt($text, $lineNo, $character, $path);
            if ($member !== null) {
                $state = $member['state'] ?? [];
                $class = (string) ($state['class'] ?? '');
                $name = (string) ($member['name'] ?? '');
                if ($class !== '' && $name !== '') {
                    $relation = $this->symbols->relationsFor($class)[$name] ?? null;
                    if ($relation !== null && !empty($relation['file'])) {
                        return $this->location((string) $relation['file'], (int) ($relation['line'] ?? 1));
                    }
                    $info = $this->methodByName($class, $name);
                    if ($info !== null && !empty($info['file'])) {
                        return $this->location((string) $info['file'], (int) ($info['line'] ?? 1));
                    }
                    if (($state['kind'] ?? '') === 'enum') {
                        $enum = $this->enumFor($class) ?? ($this->symbols->enums()[$class] ?? null);
                        if ($enum !== null && !empty($enum['file'])) {
                            return $this->location((string) $enum['file'], (int) ($enum['line'] ?? 1));
                        }
                    }
                }
            }
        }

        $declared = $this->declaredMethodAt($line, $character);
        if ($declared !== null) {
            $class = $this->classFromFile($path);
            if ($class !== null) {
                foreach ($this->symbols->routesForAction($class, $declared) as $route) {
                    if (!empty($route['routeFile'])) {
                        return $this->location((string) $route['routeFile'], (int) ($route['routeLine'] ?? 1));
                    }
                }
            }
        }

        return null;
    }

    private function location(?string $file, ?int $line): ?array
    {
        if ($file === null) {
            return null;
        }
        $lineNo = max(0, ($line ?? 1) - 1);

        return [
            'uri' => 'file://' . $file,
            'range' => [
                'start' => ['line' => $lineNo, 'character' => 0],
                'end' => ['line' => $lineNo, 'character' => 200],
            ],
        ];
    }

    private function inRange(int $character, int $start, int $length): bool
    {
        return $character >= $start && $character <= $start + $length;
    }

    private function insideQuotedString(string $before): bool
    {
        $quote = null;
        $length = strlen($before);
        for ($i = 0; $i < $length; $i++) {
            $ch = $before[$i];
            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                } elseif ($ch === "\n" || $ch === "\r") {
                    $quote = null;
                }
                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $quote = $ch;
            }
        }

        return $quote !== null;
    }

    /* ------------------------------------------------------------- diagnostics */

    /**
     * @param resource $out
     */
    private function publishDiagnostics($out, string $uri): void
    {
        $text = $this->documents[$uri] ?? null;
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $languageId = $this->documentLanguages[$uri] ?? 'php';
        $own = $text === null ? [] : $this->diagnostics($text, $path, $languageId);
        $this->ownDiagnostics[$uri] = $own;
        $foreign = $this->foreignDiagnostics($uri);
        $this->publishMergedDiagnostics($out, $uri, $own, $foreign);
    }

    /**
     * Single publishDiagnostics stream for our own checks plus phpactor's,
     * deduplicated, so neither side overwrites the other.
     *
     * @param resource $out
     * @param list<array<string, mixed>> $own
     * @param list<array<string, mixed>> $foreign
     */
    private function publishMergedDiagnostics($out, string $uri, array $own, array $foreign): void
    {
        if (!is_resource($out)) {
            return;
        }
        $merged = [];
        $seen = [];
        foreach (array_merge($own, $foreign) as $diagnostic) {
            if (!is_array($diagnostic)) {
                continue;
            }
            $key = json_encode([
                $diagnostic['range'] ?? null,
                $diagnostic['code'] ?? null,
                $diagnostic['message'] ?? null,
            ]);
            if ($key === false || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $merged[] = $diagnostic;
        }
        Protocol::write($out, [
            'jsonrpc' => '2.0',
            'method' => 'textDocument/publishDiagnostics',
            'params' => ['uri' => $uri, 'diagnostics' => $merged],
        ]);
    }

    private function diagnostics(string $text, string $path, string $languageId = 'php'): array
    {
        if ($this->symbols === null) {
            return [];
        }
        if ($languageId === 'Blade' || str_ends_with($path, '.blade.php')) {
            return $this->blade()?->diagnostics($text, $path) ?? [];
        }
        $inspections = $this->inspections();
        if ($inspections !== null) {
            return $inspections->diagnostics($text, $path, $languageId);
        }

        return $this->legacyDiagnostics($text, $path);
    }

    private function legacyDiagnostics(string $text, string $path): array
    {
        if ($this->symbols === null) {
            return [];
        }
        $lines = preg_split('/\R/', $text) ?: [];
        if (count($lines) > 4000) {
            return [];
        }
        $diagnostics = [];
        $columnPattern = '/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::(' . implode('|', self::COLUMN_METHODS) . ')\(\s*\'([^\']*)\'/';

        foreach ($lines as $lineNo => $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '#')
                || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '/*')) {
                continue;
            }

            if (preg_match_all($columnPattern, $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $model = $this->symbols->modelFor($match[1][0]);
                    if ($model === null || ($model['columns'] ?? []) === []) {
                        continue;
                    }
                    $column = $match[3][0];
                    if (!in_array($column, $model['columns'], true)) {
                        $diagnostics[] = $this->diagnostic(
                            $lineNo,
                            $match[3][1],
                            strlen($column),
                            sprintf('Column "%s" does not exist on table "%s"', $column, (string) ($model['table'] ?? '?')),
                            'laravel.unknown_column',
                            2
                        );
                    }
                }
            }

            if (preg_match_all('/\bview\(\s*\'([^\']+)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                $views = $this->symbols->views();
                foreach ($matches as $match) {
                    if ($views !== [] && !isset($views[$match[1][0]])) {
                        $diagnostics[] = $this->diagnostic($lineNo, $match[1][1], strlen($match[1][0]), sprintf('View "%s" not found', $match[1][0]), 'laravel.unknown_view', 2);
                    }
                }
            }

            if (preg_match_all('/\bconfig\(\s*\'([^\']+)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                $config = $this->symbols->config();
                foreach ($matches as $match) {
                    if ($config !== [] && !isset($config[$match[1][0]])) {
                        $diagnostics[] = $this->diagnostic($lineNo, $match[1][1], strlen($match[1][0]), sprintf('Config key "%s" not found', $match[1][0]), 'laravel.unknown_config', 2);
                    }
                }
            }

            if (preg_match_all('/\broute\(\s*\'([^\']+)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                $routes = $this->symbols->routes();
                foreach ($matches as $match) {
                    if ($routes !== [] && !isset($routes[$match[1][0]])) {
                        $diagnostics[] = $this->diagnostic($lineNo, $match[1][1], strlen($match[1][0]), sprintf('Route "%s" not found', $match[1][0]), 'laravel.unknown_route', 2);
                    }
                }
            }

            if (str_contains($line, 'env(') && !str_contains($path, '/config/') && preg_match('/\benv\(/', $line, $match, PREG_OFFSET_CAPTURE)) {
                $diagnostics[] = $this->diagnostic($lineNo, $match[0][1], 4, 'env() should only be used inside config files', 'laravel.env_outside_config', 2);
            }

            if (preg_match_all('/\b(?:__|trans|trans_choice|@lang)\(\s*\'([^\']+)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                $translations = $this->symbols->translations();
                foreach ($matches as $match) {
                    if ($translations !== [] && !isset($translations[$match[1][0]])) {
                        $diagnostics[] = $this->diagnostic($lineNo, $match[1][1], strlen($match[1][0]), sprintf('Translation key "%s" not found', $match[1][0]), 'laravel.unknown_translation', 2);
                    }
                }
            }

            if (preg_match_all('/(?:authorize|can|cannot|allows|denies)\(\s*\'([^\']+)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                $policies = $this->symbols->policies();
                $known = [];
                foreach ($policies as $policy) {
                    foreach ($policy['methods'] ?? [] as $method) {
                        $known[$method['name']] = true;
                    }
                }
                preg_match_all('/Gate::define\(\s*\'([^\']+)\'/', $text, $gates);
                foreach ($matches as $match) {
                    $ability = $match[1][0];
                    if ($policies === [] || isset($known[$ability]) || in_array($ability, $gates[1], true)) {
                        continue;
                    }
                    $diagnostics[] = $this->diagnostic($lineNo, $match[1][1], strlen($ability), sprintf('Ability "%s" is not defined in any policy or gate', $ability), 'laravel.unknown_ability', 2);
                }
            }

            if (preg_match_all('/Storage::disk\(\s*\'([^\']*)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                $config = $this->symbols->config();
                foreach ($matches as $match) {
                    $disk = $match[1][0];
                    if ($config !== [] && !isset($config['filesystems.disks.' . $disk])) {
                        $diagnostics[] = $this->diagnostic($lineNo, $match[1][1], strlen($disk), sprintf('Disk "%s" is not configured', $disk), 'laravel.unknown_disk', 2);
                    }
                }
            }

            if (preg_match_all('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::where\(\s*\'([^\']+)\'\s*,\s*\'([^\']*)\'/', $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $enum = $this->symbols->modelFor($match[1][0])['enumCasts'][$match[2][0]] ?? null;
                    if ($enum === null) {
                        continue;
                    }
                    $values = array_map(static fn (array $case): string => (string) $case['value'], $enum['cases'] ?? []);
                    if ($values !== [] && !in_array($match[3][0], $values, true)) {
                        $diagnostics[] = $this->diagnostic(
                            $lineNo,
                            $match[3][1],
                            strlen($match[3][0]),
                            sprintf('Value "%s" is not a case of %s', $match[3][0], $enum['class']),
                            'laravel.unknown_enum_value',
                            2
                        );
                    }
                }
            }
        }

        if ($this->symbols !== null && ($model = $this->symbols->modelByFile($path)) !== null && $model['columns'] !== []
            && preg_match_all('/\$fillable\s*=\s*\[(.*?)\]/s', $text, $blocks, PREG_OFFSET_CAPTURE)) {
            foreach ($blocks[1] as $block) {
                if (!preg_match_all('/[\'"]([A-Za-z0-9_]+)[\'"]/', $block[0], $fields, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                foreach ($fields[1] as $field) {
                    if (in_array($field[0], $model['columns'], true)) {
                        continue;
                    }
                    [$fieldLine, $fieldChar] = $this->positionAt($text, $block[1] + $field[1]);
                    $diagnostics[] = $this->diagnostic($fieldLine, $fieldChar, strlen($field[0]), sprintf('Column "%s" does not exist on table "%s"', $field[0], (string) $model['table']), 'laravel.unknown_fillable', 2);
                }
            }
        }

        return array_merge($diagnostics, $this->n1Diagnostics($text));
    }

    /**
     * Flags a relation read inside a loop over a collection that did not
     * eager load it.
     */
    private function n1Diagnostics(string $text): array
    {
        if ($this->symbols === null) {
            return [];
        }
        $lines = preg_split('/\R/', $text) ?: [];
        $collections = [];
        foreach ($lines as $line) {
            if (preg_match('/\$([A-Za-z_]\w*)\s*=\s*([A-Z][A-Za-z0-9_\\\\]*)::([^;]+);/', $line, $match)) {
                $state = $this->resolveExpression($text, $match[2] . '::' . $match[3], 0);
                if ($state['kind'] === 'collection') {
                    preg_match_all('/with\(\s*\[?\s*[\'"]([^\'"]+)[\'"]/', $match[3], $loaded);
                    $collections[$match[1]] = ['class' => $state['class'], 'loaded' => $loaded[1]];
                }
            }
        }

        $diagnostics = [];
        $reported = [];
        foreach ($lines as $index => $line) {
            if (!preg_match('/foreach\s*\(\s*\$([A-Za-z_]\w*)\s+as\s+\$([A-Za-z_]\w*)/', $line, $match)) {
                continue;
            }
            $source = $collections[$match[1]] ?? null;
            if ($source === null) {
                continue;
            }
            $depth = 0;
            $end = $index;
            for ($i = $index; $i < count($lines); $i++) {
                $depth += substr_count($lines[$i], '{') - substr_count($lines[$i], '}');
                if ($i > $index && $depth <= 0) {
                    $end = $i;
                    break;
                }
            }
            for ($i = $index; $i <= $end; $i++) {
                if (!preg_match_all('/\$' . preg_quote($match[2], '/') . '->([A-Za-z_]\w*)/', $lines[$i], $accessed, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                foreach ($accessed[1] as $access) {
                    $name = $access[0];
                    $key = $match[1] . ':' . $name;
                    if (isset($reported[$key]) || in_array($name, $source['loaded'], true)) {
                        continue;
                    }
                    if (!isset($this->symbols->relationsFor($source['class'])[$name])) {
                        continue;
                    }
                    $reported[$key] = true;
                    $diagnostics[] = $this->diagnostic(
                        $i,
                        $access[1],
                        strlen($name),
                        sprintf('Possible N+1: relation "%s" accessed in a loop over %s. Eager load it with with(\'%s\').', $name, Symbols::short($source['class']), $name),
                        'laravel.n1',
                        2
                    );
                }
            }
        }

        return $diagnostics;
    }

    private function diagnostic(int $line, int $character, int $length, string $message, string $code, int $severity): array
    {
        return [
            'range' => [
                'start' => ['line' => $line, 'character' => $character],
                'end' => ['line' => $line, 'character' => $character + $length],
            ],
            'severity' => $severity,
            'source' => 'laravel-lsp',
            'code' => $code,
            'message' => $message,
        ];
    }

    /* --------------------------------------------------------------- inlay hints */

    private function inlayHints(array $params): array
    {
        if ($this->symbols === null) {
            return [];
        }
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $start = (int) ($params['range']['start']['line'] ?? 0);
        $end = (int) ($params['range']['end']['line'] ?? PHP_INT_MAX);

        $byLine = [];
        foreach ($this->symbols->endpoints() as $route) {
            $file = $route['file'] ?? null;
            if ($file === null || (realpath($file) ?: $file) !== (realpath($path) ?: $path)) {
                continue;
            }
            $line = (int) ($route['line'] ?? 0) - 1;
            if ($line < $start || $line > $end) {
                continue;
            }
            $label = implode('|', $route['methods'] ?? []) . ' ' . ($route['uri'] ?? '');
            $name = (string) ($route['name'] ?? '');
            if ($name !== '') {
                $label .= ' · ' . $name;
            }
            $byLine[$line][] = $label;
        }

        $hints = [];
        $text = $this->documents[$uri] ?? '';
        $lines = preg_split('/\R/', $text) ?: [];
        foreach ($byLine as $line => $labels) {
            // Prefer the blank line directly above the method, like PhpStorm.
            $position = ['line' => $line, 'character' => 0];
            if ($line > 0 && trim($lines[$line - 1] ?? '') === '') {
                $position = ['line' => $line - 1, 'character' => 0];
            }
            $hints[] = [
                'position' => $position,
                'label' => implode('   ', array_unique($labels)),
                'paddingRight' => true,
            ];
        }

        $eloquent = $this->eloquent();
        if ($eloquent === null || count($lines) > 4000) {
            return $hints;
        }
        $from = max(0, $start);
        $to = min(count($lines) - 1, $end);
        for ($lineNo = $from; $lineNo <= $to && count($hints) < 100; $lineNo++) {
            $line = $lines[$lineNo];
            $trimmed = ltrim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '#')
                || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '/*')) {
                continue;
            }
            if (!preg_match('/^\s*\$([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.+?);\s*$/', $line, $match)) {
                continue;
            }
            $expr = trim($match[2]);
            if (!preg_match('/::|->|^new\s/', $expr)) {
                continue;
            }
            try {
                $state = $eloquent->resolveExpression($text, $expr, $path, 0);
            } catch (\Throwable) {
                continue;
            }
            $label = $this->typeHintLabel($state);
            if ($label === null) {
                continue;
            }
            $target = '$' . $match[1];
            $hints[] = [
                'position' => ['line' => $lineNo, 'character' => strlen($line) - strlen($trimmed) + strlen($target)],
                'label' => ': ' . $label,
                'paddingLeft' => true,
            ];
        }

        return $hints;
    }

    /**
     * Short human label for an Eloquent state, or null when not useful.
     *
     * @param array{kind:string,class:string} $state
     */
    private function typeHintLabel(array $state): ?string
    {
        $kind = (string) ($state['kind'] ?? 'unknown');
        $class = (string) ($state['class'] ?? '');
        if ($class === '' || in_array($kind, ['unknown', 'scalar'], true)) {
            return null;
        }
        $short = Symbols::short(ltrim($class, '\\'));
        if ($short === '') {
            return null;
        }

        return match ($kind) {
            'collection' => 'Collection<' . $short . '>',
            'paginator' => 'LengthAwarePaginator<' . $short . '>',
            'builder' => 'Builder<' . $short . '>',
            default => $short,
        };
    }

    /* ------------------------------------------------------------- code action */

    private function codeActions(array $params): array
    {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $text = $this->documents[$uri] ?? '';
        $diagnostics = is_array($params['context']['diagnostics'] ?? null) ? $params['context']['diagnostics'] : [];
        $inspections = $this->inspections();
        if ($inspections !== null) {
            $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
            $fixes = $inspections->quickFixes($uri, $text, $path, $diagnostics);
        } else {
            $fixes = $this->quickFixActions($uri, $text, $diagnostics);
        }

        $actions = array_merge($fixes, $this->docblockActions($params), $this->generatedActions($params));
        $routesPath = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        if (str_contains(str_replace('\\', '/', $routesPath), '/routes/')) {
            $actions[] = [
                'title' => 'Artisan: route:list',
                'kind' => 'quickfix',
                'command' => [
                    'title' => 'route:list',
                    'command' => 'laravel.artisan',
                    'arguments' => [['command' => 'route:list']],
                ],
            ];
            $actions[] = [
                'title' => 'DB: preview Eloquent models',
                'kind' => 'quickfix',
                'command' => [
                    'title' => 'db-modeler preview',
                    'command' => 'laravel.dbModeler',
                    'arguments' => [['write' => false]],
                ],
            ];
            $actions[] = [
                'title' => 'DB: generate Eloquent models into app/Models',
                'kind' => 'quickfix',
                'command' => [
                    'title' => 'db-modeler write',
                    'command' => 'laravel.dbModeler',
                    'arguments' => [['write' => true]],
                ],
            ];
            $actions[] = [
                'title' => 'DB: merge Eloquent models into app/Models',
                'kind' => 'quickfix',
                'command' => [
                    'title' => 'db-modeler merge',
                    'command' => 'laravel.dbModeler',
                    'arguments' => [['write' => true, 'merge' => true]],
                ],
            ];
        }

        return $actions;
    }

    /**
     * "Did you mean" fixes for our own diagnostics.
     */
    private function quickFixActions(string $uri, string $text, array $diagnostics): array
    {
        if ($this->symbols === null) {
            return [];
        }
        $lines = preg_split('/\R/', $text) ?: [];
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $actions = [];
        foreach ($diagnostics as $diagnostic) {
            if (($diagnostic['source'] ?? '') !== 'laravel-lsp') {
                continue;
            }
            $range = $diagnostic['range'] ?? null;
            if (!is_array($range)) {
                continue;
            }
            $lineNo = (int) ($range['start']['line'] ?? 0);
            $start = (int) ($range['start']['character'] ?? 0);
            $end = (int) ($range['end']['character'] ?? $start);
            $value = substr($lines[$lineNo] ?? '', $start, $end - $start);
            if ($value === '') {
                continue;
            }
            $candidates = $this->candidatesFor((string) ($diagnostic['code'] ?? ''), $lines[$lineNo] ?? '', $value, $path);
            $nearest = $this->nearest($value, $candidates);
            if ($nearest === null) {
                continue;
            }
            $actions[] = [
                'title' => sprintf('Replace "%s" with "%s"', $value, $nearest),
                'kind' => 'quickfix',
                'diagnostics' => [$diagnostic],
                'isPreferred' => true,
                'edit' => ['changes' => [$uri => [[
                    'range' => $range,
                    'newText' => $nearest,
                ]]]],
            ];
        }

        return $actions;
    }

    private function candidatesFor(string $code, string $line, string $value, string $path): array
    {
        if ($code === 'laravel.unknown_column') {
            if (preg_match('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::/', $line, $match)) {
                return $this->symbols?->columnsFor($match[1]) ?? [];
            }

            return [];
        }
        if ($code === 'laravel.unknown_fillable') {
            $model = $this->symbols?->modelByFile($path);

            return $model['columns'] ?? [];
        }
        if ($code === 'laravel.unknown_ability') {
            $abilities = [];
            foreach ($this->symbols?->policies() ?? [] as $policy) {
                foreach ($policy['methods'] ?? [] as $method) {
                    $abilities[] = (string) $method['name'];
                }
            }

            return array_values(array_unique($abilities));
        }
        if ($code === 'laravel.unknown_disk') {
            $disks = [];
            foreach (array_keys($this->symbols?->config() ?? []) as $key) {
                if (str_starts_with($key, 'filesystems.disks.')) {
                    $disks[] = substr($key, strlen('filesystems.disks.'));
                }
            }

            return array_values(array_unique($disks));
        }
        if ($code === 'laravel.unknown_view') {
            return array_keys($this->symbols?->views() ?? []);
        }
        if ($code === 'laravel.unknown_config') {
            return array_keys($this->symbols?->config() ?? []);
        }
        if ($code === 'laravel.unknown_route') {
            return array_keys($this->symbols?->routes() ?? []);
        }
        if ($code === 'laravel.unknown_translation') {
            return array_keys($this->symbols?->translations() ?? []);
        }
        if ($code === 'laravel.unknown_enum_value') {
            if (preg_match('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::where\(\s*\'([^\']+)\'/', $line, $match)) {
                $enum = $this->symbols?->modelFor($match[1])['enumCasts'][$match[2]] ?? null;
                if ($enum !== null) {
                    return array_map(static fn (array $case): string => (string) $case['value'], $enum['cases'] ?? []);
                }
            }

            return [];
        }

        return [];
    }

    private function nearest(string $value, array $candidates): ?string
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($candidates as $candidate) {
            $distance = levenshtein(strtolower($value), strtolower((string) $candidate));
            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $best = (string) $candidate;
            }
        }
        $limit = max(2, (int) floor(strlen($value) / 3));

        return $best !== null && $bestDistance <= $limit ? $best : null;
    }

    private function docblockActions(array $params): array
    {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $model = $this->symbols?->modelByFile($path);
        if ($model === null) {
            return [];
        }
        $text = $this->documents[$uri] ?? '';
        $lines = preg_split('/\R/', $text) ?: [];
        $classLine = max(0, ((int) ($model['line'] ?? 1)) - 1);
        $annotations = $this->modelDocLines($model);

        // A docblock directly above the class: merge into it.
        $closing = null;
        for ($i = $classLine - 1; $i >= 0; $i--) {
            $prev = trim($lines[$i] ?? '');
            if ($prev === '') {
                continue;
            }
            if (str_ends_with($prev, '*/')) {
                $closing = $i;
            }
            break;
        }
        if ($closing !== null) {
            $opening = null;
            for ($i = $closing; $i >= 0; $i--) {
                if (str_contains($lines[$i] ?? '', '/**')) {
                    $opening = $i;
                    break;
                }
            }
            if ($opening === null || $opening === $closing) {
                return [];
            }
            $newText = implode('', array_map(static fn (string $line): string => $line . "\n", $annotations));

            return [[
                'title' => 'Add Laravel annotations to docblock',
                'kind' => 'quickfix',
                'edit' => ['changes' => [$uri => [[
                    'range' => [
                        'start' => ['line' => $closing, 'character' => 0],
                        'end' => ['line' => $closing, 'character' => 0],
                    ],
                    'newText' => $newText,
                ]]]],
            ]];
        }

        // No docblock: insert above the class and any attributes.
        $insertLine = $classLine;
        while ($insertLine > 0) {
            $prev = trim($lines[$insertLine - 1] ?? '');
            if ($prev === '') {
                break;
            }
            if (str_starts_with($prev, '#[') || str_ends_with($prev, ']') || str_starts_with($prev, '//')
                || str_starts_with($prev, '*') || str_starts_with($prev, '/*')) {
                $insertLine--;
                continue;
            }
            break;
        }

        return [[
            'title' => 'Generate Laravel docblock',
            'kind' => 'quickfix',
            'edit' => [
                'changes' => [
                    $uri => [[
                        'range' => [
                            'start' => ['line' => $insertLine, 'character' => 0],
                            'end' => ['line' => $insertLine, 'character' => 0],
                        ],
                        'newText' => "/**\n" . implode("\n", $annotations) . "\n */\n",
                    ]],
                ],
            ],
        ]];
    }

    /**
     * @return list<string>
     */
    private function modelDocLines(array $model): array
    {
        $lines = [];
        $types = $model['columnTypes'] ?? [];
        foreach ($model['columns'] ?? [] as $column) {
            $lines[] = sprintf(' * @property %s $%s', $this->phpType((string) ($types[$column] ?? 'string')), $column);
        }
        foreach ($model['relations'] ?? [] as $name => $relation) {
            $related = '\\' . ltrim((string) ($relation['related'] ?? ''), '\\');
            $many = in_array((string) ($relation['type'] ?? ''), self::MANY_RELATIONS, true);
            $lines[] = sprintf(' * @property-read %s $%s', $many ? $related . '[]' : $related, $name);
        }
        $lines[] = ' * @mixin \Illuminate\Database\Eloquent\Builder';

        return $lines;
    }

    private function phpType(string $dbType): string
    {
        $base = strtolower((string) preg_replace('/\(.*/', '', $dbType));
        $map = [
            'bigint' => 'int', 'int' => 'int', 'integer' => 'int', 'mediumint' => 'int',
            'smallint' => 'int', 'tinyint' => 'int', 'boolean' => 'bool', 'bool' => 'bool',
            'varchar' => 'string', 'char' => 'string', 'text' => 'string', 'mediumtext' => 'string',
            'longtext' => 'string', 'json' => 'array', 'jsonb' => 'array', 'time' => 'string',
            'date' => '\Illuminate\Support\Carbon', 'datetime' => '\Illuminate\Support\Carbon',
            'timestamp' => '\Illuminate\Support\Carbon', 'decimal' => 'float', 'double' => 'float',
            'float' => 'float', 'real' => 'float', 'blob' => 'string', 'binary' => 'string',
            'uuid' => 'string', 'enum' => 'string',
        ];

        return $map[$base] ?? 'mixed';
    }

    /* ----------------------------------------------------------------- helpers */

    /**
     * Hover for a member resolved by the Eloquent engine (relations, columns,
     * accessors, methods, enum cases), including multi-line chains.
     *
     * @param array<string, mixed> $member
     */
    private function memberHover(array $member, string $text): ?array
    {
        $state = is_array($member['state'] ?? null) ? $member['state'] : [];
        $class = (string) ($state['class'] ?? '');
        $name = (string) ($member['name'] ?? '');
        if ($class === '' || $name === '') {
            return null;
        }
        $doc = null;
        $info = $this->methodByName($class, $name);
        if ($info !== null) {
            $doc = $this->markdown($info);
        }
        $model = $this->symbols?->modelFor($class);
        if ($doc === null && $model !== null) {
            $relation = $model['relations'][$name] ?? null;
            if ($relation !== null) {
                $related = (string) ($relation['related'] ?? '');
                $doc = "```php\n" . (string) ($relation['type'] ?? 'Relation') . ' ' . $related . "\n```\n\nRelation `{$name}` on `{$class}`";
            } elseif (in_array($name, $model['columns'] ?? [], true)) {
                $type = (string) ($model['casts'][$name] ?? $model['columnTypes'][$name] ?? 'column');
                $doc = "```php\n{$type} \${$name}\n```\n\nColumn `{$name}` on `{$class}`";
            } elseif (isset($model['accessors'][$name])) {
                $doc = "Accessor `{$name}` on `{$class}`";
            } elseif (isset($model['scopes'][$name])) {
                $doc = "Scope `{$name}` on `{$class}`";
            }
        }
        if ($doc === null && ($state['kind'] ?? '') === 'enum') {
            $enum = $this->enumFor($class) ?? ($this->symbols?->enums()[$class] ?? null);
            foreach ($enum['cases'] ?? [] as $case) {
                if (($case['name'] ?? '') === $name) {
                    $doc = "```php\n{$class}::{$name} = " . var_export($case['value'] ?? null, true) . "\n```\n\nEnum case";
                    break;
                }
            }
        }
        if ($doc === null) {
            return null;
        }
        $range = $this->offsetRange($text, (int) ($member['start'] ?? 0), max(1, (int) ($member['length'] ?? strlen($name))));

        return ['contents' => ['kind' => 'markdown', 'value' => $doc], 'range' => $range];
    }

    /**
     * @return array{start: array{line:int,character:int}, end: array{line:int,character:int}}
     */
    private function offsetRange(string $text, int $offset, int $length): array
    {
        $offset = max(0, min($offset, strlen($text)));
        $before = substr($text, 0, $offset);
        $line = substr_count($before, "\n");
        $lastNewline = strrpos($before, "\n");
        $character = $lastNewline === false ? strlen($before) : strlen($before) - $lastNewline - 1;

        return [
            'start' => ['line' => $line, 'character' => $character],
            'end' => ['line' => $line, 'character' => $character + $length],
        ];
    }

    private function methodByName(string $class, string $name): ?array
    {
        foreach ($this->symbols?->methodsFor($class) ?? [] as $method) {
            if ($method['name'] === $name) {
                return $method;
            }
        }

        return null;
    }

    private function policyMethod(string $ability): ?array
    {
        foreach ($this->symbols?->policies() ?? [] as $class => $policy) {
            foreach ($policy['methods'] ?? [] as $method) {
                if ($method['name'] === $ability) {
                    $method['policy'] = (string) $class;

                    return $method;
                }
            }
        }

        return null;
    }

    private function markdown(array $method): string
    {
        $parts = ['```php', (string) ($method['signature'] ?? $method['name']), '```'];
        if (($method['summary'] ?? '') !== '') {
            $parts[] = $method['summary'];
        }
        if (($method['declaring'] ?? '') !== '') {
            $parts[] = 'From `' . $method['declaring'] . '`';
        }
        if (($method['via'] ?? '') !== '' && ($method['via'] ?? '') !== ($method['declaring'] ?? '')) {
            $parts[] = 'Through `' . $method['via'] . '`';
        }

        return implode("\n\n", $parts);
    }

    private function matches(string $name, string $lowerPrefix): bool
    {
        return $lowerPrefix === '' || str_contains(strtolower($name), $lowerPrefix);
    }

    private function textBefore(string $uri, int $line, int $character): ?string
    {
        $text = $this->documents[$uri] ?? null;
        if ($text === null) {
            return null;
        }
        $lines = preg_split('/\R/', $text) ?: [];
        $current = $lines[$line] ?? '';

        return substr($current, 0, $character);
    }

    /**
     * Resolves a variable to what it holds: a model, a collection, a builder…
     *
     * @return array{kind: string, class: string}
     */
    private function resolveVariable(string $text, string $variable, int $depth = 0): array
    {
        if ($depth > 4) {
            return ['kind' => 'unknown', 'class' => ''];
        }
        $name = preg_quote($variable, '/');

        if (preg_match('/@var\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s+\$' . $name . '\b/', $text, $match)) {
            return ['kind' => 'model', 'class' => $match[1]];
        }

        if (preg_match_all('/foreach\s*\(\s*\$([A-Za-z_]\w*)\s+as\s+\$' . $name . '\b/', $text, $matches)) {
            for ($i = count($matches[0]) - 1; $i >= 0; $i--) {
                $source = $this->resolveVariable($text, $matches[1][$i], $depth + 1);
                if (in_array($source['kind'], ['collection', 'paginator'], true)) {
                    return ['kind' => 'model', 'class' => $source['class']];
                }
            }
        }

        if (preg_match_all('/\$' . $name . '\s*=\s*([^;]+);/', $text, $matches, PREG_SET_ORDER)) {
            $last = end($matches);

            return $this->resolveExpression($text, trim((string) $last[1]), $depth);
        }

        if (preg_match('/([A-Z][A-Za-z0-9_\\\\]*)\s+\$' . $name . '\b/', $text, $match)) {
            return ['kind' => 'model', 'class' => $match[1]];
        }

        return ['kind' => 'unknown', 'class' => ''];
    }

    /**
     * @return array{kind: string, class: string}
     */
    private function resolveExpression(string $text, string $expression, int $depth): array
    {
        if (preg_match('/^\$([A-Za-z_]\w*)/', $expression, $match)) {
            $state = $this->resolveVariable($text, $match[1], $depth + 1);

            return $this->applyChain($state, substr($expression, strlen($match[0])));
        }
        if (preg_match('/^new\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)/', $expression, $match)) {
            return $this->applyChain(['kind' => 'model', 'class' => $match[1]], substr($expression, strlen($match[0])));
        }
        if (preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*::/', $expression, $match)) {
            return $this->applyChain(['kind' => 'model', 'class' => $match[1]], substr($expression, strlen($match[1])));
        }

        return ['kind' => 'unknown', 'class' => ''];
    }

    /**
     * @param array{kind: string, class: string} $state
     * @return array{kind: string, class: string}
     */
    private function applyChain(array $state, string $chain): array
    {
        if (!preg_match_all('/(::|->)\s*([A-Za-z_][A-Za-z0-9_]*)(\s*\([^;]*?\))?/', $chain, $matches, PREG_SET_ORDER)) {
            return $state;
        }
        foreach ($matches as $match) {
            $state = $this->applyMember($state, $match[2], isset($match[3]) && $match[3] !== '');
            if (in_array($state['kind'], ['scalar', 'unknown'], true)) {
                break;
            }
        }

        return $state;
    }

    /**
     * @param array{kind: string, class: string} $state
     * @return array{kind: string, class: string}
     */
    private function applyMember(array $state, string $name, bool $call): array
    {
        $class = $state['class'];

        if (in_array($state['kind'], ['collection', 'paginator'], true)) {
            if (in_array($name, ['first', 'last', 'find', 'firstOrFail', 'sole'], true)) {
                return ['kind' => 'model', 'class' => $class];
            }
            if (in_array($name, ['pluck', 'count', 'sum', 'avg', 'min', 'max', 'toArray', 'keys'], true)) {
                return ['kind' => 'scalar', 'class' => $class];
            }

            return $state;
        }

        $model = $this->symbols?->modelFor($class);
        if ($model !== null) {
            $relation = $model['relations'][$name] ?? null;
            if ($relation !== null) {
                $many = in_array((string) ($relation['type'] ?? ''), self::MANY_RELATIONS, true);

                return ['kind' => $many ? 'collection' : 'model', 'class' => (string) ($relation['related'] ?? $class)];
            }
            if (!$call && in_array($name, $model['columns'] ?? [], true)) {
                return ['kind' => 'scalar', 'class' => $class];
            }
            if (!$call && isset($model['accessors'][$name])) {
                return ['kind' => 'scalar', 'class' => $class];
            }
        }

        $method = $this->methodByName($class, $name);
        if ($method !== null) {
            return $this->applyReturnType((string) $method['signature'], $class);
        }

        return $call ? ['kind' => 'model', 'class' => $class] : ['kind' => 'unknown', 'class' => $class];
    }

    /**
     * @return array{kind: string, class: string}
     */
    private function applyReturnType(string $signature, string $class): array
    {
        $pos = strpos($signature, '):');
        $return = $pos === false ? '' : strtolower(trim(substr($signature, $pos + 2)));
        $return = trim($return, '?');

        if ($return === '') {
            return ['kind' => 'model', 'class' => $class];
        }
        if (str_contains($return, 'collection')) {
            return ['kind' => 'collection', 'class' => $class];
        }
        if (str_contains($return, 'paginator')) {
            return ['kind' => 'paginator', 'class' => $class];
        }
        if (str_contains($return, 'builder')) {
            return ['kind' => 'builder', 'class' => $class];
        }
        if (str_contains($return, 'model') || in_array($return, ['static', 'self', '$this'], true)) {
            return ['kind' => 'model', 'class' => $class];
        }
        if (preg_match('/void|bool|int|string|array|float|mixed/', $return)) {
            return ['kind' => 'scalar', 'class' => $class];
        }

        return ['kind' => 'model', 'class' => $class];
    }

    private function positionAt(string $text, int $offset): array
    {
        $before = substr($text, 0, max(0, $offset));
        $line = substr_count($before, "\n");
        $last = strrpos($before, "\n");
        $character = $last === false ? strlen($before) : strlen($before) - $last - 1;

        return [$line, $character];
    }

    private function inferVariableType(string $text, string $variable): ?string
    {
        $state = $this->resolveVariable($text, $variable);

        return $state['class'] !== '' ? $state['class'] : null;
    }

    /**
     * @param resource $out
     */
    private function respond($out, int|string|null $id, mixed $result): void
    {
        if ($id === null) {
            return;
        }
        Protocol::write($out, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }
}
