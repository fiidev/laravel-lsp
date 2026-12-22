<?php

declare(strict_types=1);

namespace LaravelLsp;

final class SignatureHelp
{
    /**
     * Built-in Laravel helper signatures: name => [label, documentation].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const HELPERS = [
        'config' => ['config(string|null $key = null, mixed $default = null): mixed', 'Get or set the value of an application configuration option.'],
        'view' => ['view(string $view, array $data = [], array $mergeData = []): \\Illuminate\\View\\View', 'Get the evaluated view contents for the given view.'],
        'route' => ['route(string $name, mixed $parameters = [], bool $absolute = true): string', 'Generate the URL to a named route.'],
        'env' => ['env(string $key, mixed $default = null): mixed', 'Get the value of an environment variable.'],
        '__' => ['__(string|null $key = null, array $replace = [], string|null $locale = null): string|array|null', 'Translate the given message.'],
        'trans' => ['trans(string|null $key = null, array $replace = [], string|null $locale = null): string|array|null', 'Translate the given message.'],
        'trans_choice' => ['trans_choice(string $key, int|array|\\Countable $number, array $replace = [], string|null $locale = null): string', 'Translate the given message based on a count.'],
        'collect' => ['collect(mixed $value = []): \\Illuminate\\Support\\Collection', 'Create a collection from the given value.'],
        'validator' => ['validator(array $data = [], array $rules = [], array $messages = [], array $attributes = []): \\Illuminate\\Contracts\\Validation\\Validator', 'Create a new validator instance.'],
        'response' => ['response(mixed $content = \'\', int $status = 200, array $headers = []): \\Illuminate\\Http\\Response', 'Return a new response from the application.'],
        'redirect' => ['redirect(string|null $to = null, int $status = 302): \\Illuminate\\Http\\RedirectResponse', 'Get an instance of the redirector.'],
        'abort' => ['abort(int $code, string $message = \'\', array $headers = []): never', 'Throw an HTTP exception with the given data.'],
        'back' => ['back(int $status = 302, array $headers = [], mixed $fallback = false): \\Illuminate\\Http\\RedirectResponse', 'Create a redirect response to the previous location.'],
        'old' => ['old(string|null $key = null, mixed $default = null): mixed', 'Retrieve an old input item from the session.'],
        'session' => ['session(string|array|null $key = null, mixed $default = null): mixed', 'Get or set session values.'],
        'cache' => ['cache(string|array|null $key = null, mixed $default = null): mixed', 'Get or set cache values.'],
        'dispatch' => ['dispatch(mixed $job, mixed $handler = null): mixed', 'Dispatch a job to the Laravel job queue.'],
        'event' => ['event(mixed $event, array $payload = [], bool $halt = false): mixed', 'Dispatch an event and call the listeners.'],
        'app' => ['app(string|null $abstract = null, array $parameters = []): mixed', 'Get the available container instance.'],
        'resolve' => ['resolve(string $name, array $parameters = []): mixed', 'Resolve a class or binding name from the container.'],
        'policy' => ['policy(object|string $class, string $policy): mixed', 'Get the policy for the given class.'],
        'report' => ['report(\\Throwable $exception): void', 'Report an exception to the exception handler.'],
        'logger' => ['logger(string|null $message = null, array $context = []): \\Psr\\Log\\LoggerInterface|\\Illuminate\\Log\\LogManager|null', 'Get a logger instance or log a message.'],
        'info' => ['info(string $message, array $context = []): void', 'Log an informational message.'],
        'optional' => ['optional(mixed $value = null, callable|null $callback = null): mixed', 'Return the value or call the callback when the value is present.'],
        'tap' => ['tap(mixed $value, callable|null $callback = null): mixed', 'Call the given callback with the value and return the value.'],
        'value' => ['value(mixed $value, mixed ...$args): mixed', 'Return the default value of the given value.'],
        'with' => ['with(mixed $value, callable|null $callback = null): mixed', 'Return the value or pass it through the callback.'],
        'data_get' => ['data_get(mixed $target, string|int|array|null $key, mixed $default = null): mixed', 'Get an item from an array or object using dot notation.'],
        'data_set' => ['data_set(mixed &$target, string|int|array|null $key, mixed $value, bool $overwrite = true): mixed', 'Set an item on an array or object using dot notation.'],
        'str' => ['str(string $string): \\Illuminate\\Support\\Stringable', 'Create a new Stringable instance from the given string.'],
        'url' => ['url(string $path = \'\', mixed $extra = [], bool|null $secure = null): string', 'Generate a URL for the given path.'],
        'asset' => ['asset(string $path, bool|null $secure = null): string', 'Generate a URL for an asset.'],
        'mix' => ['mix(string $path, string $manifestDirectory = \'\'): string', 'Get the path to a versioned Mix file.'],
        'now' => ['now(\\DateTimeZone|string|null $tz = null): \\Illuminate\\Support\\Carbon', 'Get the current time.'],
        'today' => ['today(\\DateTimeZone|string|null $tz = null): \\Illuminate\\Support\\Carbon', 'Get the current date.'],
        'retry' => ['retry(int $times, callable $callback, int $sleepMilliseconds = 0, callable|null $when = null): mixed', 'Retry the given callback the given number of times.'],
        'rescue' => ['rescue(callable $callback, mixed $rescue = null, bool $report = true): mixed', 'Execute the callback and rescue any exceptions.'],
        'throw_if' => ['throw_if(bool $condition, string $exception = \\Exception::class, mixed ...$parameters): mixed', 'Throw the given exception if the condition is true.'],
        'throw_unless' => ['throw_unless(bool $condition, string $exception = \\Exception::class, mixed ...$parameters): mixed', 'Throw the given exception unless the condition is true.'],
        'class_basename' => ['class_basename(string|object $class): string', 'Get the class basename of the given class or object.'],
        'request' => ['request(string|null $key = null, mixed $default = null): mixed', 'Get an instance of the current request or an input item.'],
        'bcrypt' => ['bcrypt(string $value): string', 'Hash the given value.'],
        'encrypt' => ['encrypt(mixed $value, bool $serialize = true): string', 'Encrypt the given value.'],
        'decrypt' => ['decrypt(string $value, bool $unserialize = true): mixed', 'Decrypt the given value.'],
        'e' => ['e(string|null $value, bool $doubleEncode = true): string', 'Escape HTML entities in the given string.'],
        'head' => ['head(array $array): mixed', 'Get the first element of an array.'],
        'last' => ['last(array $array): mixed', 'Get the last element of an array.'],
        'auth' => ['auth(string|null $guard = null): \\Illuminate\\Contracts\\Auth\\Factory|\\Illuminate\\Contracts\\Auth\\Guard', 'Get an auth guard instance.'],
        'db' => ['db(string|null $connection = null): \\Illuminate\\Database\\ConnectionInterface', 'Get a database connection instance.'],
        'base_path' => ['base_path(string $path = \'\'): string', 'Get the path to the base of the install.'],
        'app_path' => ['app_path(string $path = \'\'): string', 'Get the path to the application directory.'],
        'config_path' => ['config_path(string $path = \'\'): string', 'Get the path to the configuration directory.'],
        'storage_path' => ['storage_path(string $path = \'\'): string', 'Get the path to the storage directory.'],
        'public_path' => ['public_path(string $path = \'\'): string', 'Get the path to the public directory.'],
        'resource_path' => ['resource_path(string $path = \'\'): string', 'Get the path to the resources directory.'],
        'database_path' => ['database_path(string $path = \'\'): string', 'Get the path to the database directory.'],
        'lang_path' => ['lang_path(string $path = \'\'): string', 'Get the path to the language directory.'],
    ];

    /** @var list<string> */
    private const RESERVED = [
        'if', 'else', 'elseif', 'while', 'do', 'for', 'foreach', 'switch', 'case', 'default',
        'match', 'catch', 'try', 'finally', 'function', 'fn', 'return', 'echo', 'print', 'yield',
        'throw', 'new', 'clone', 'isset', 'unset', 'empty', 'array', 'list', 'eval', 'exit', 'die',
        'include', 'include_once', 'require', 'require_once', 'declare', 'use', 'as', 'namespace',
        'class', 'interface', 'trait', 'enum', 'extends', 'implements', 'instanceof', 'insteadof',
        'and', 'or', 'xor', 'not', 'static', 'global', 'const', 'var', 'public', 'protected',
        'private', 'abstract', 'final', 'readonly', 'callable',
    ];

    /** @var list<string> */
    private const NON_CLASS_TYPES = [
        'int', 'integer', 'float', 'double', 'string', 'bool', 'boolean', 'array', 'object', 'mixed',
        'callable', 'iterable', 'void', 'never', 'null', 'false', 'true', 'resource',
        'if', 'else', 'elseif', 'while', 'do', 'for', 'foreach', 'switch', 'case', 'default',
        'match', 'catch', 'try', 'finally', 'function', 'fn', 'return', 'echo', 'print', 'yield',
        'throw', 'new', 'clone', 'isset', 'unset', 'empty', 'list', 'eval', 'exit', 'die',
        'include', 'include_once', 'require', 'require_once', 'declare', 'use', 'as', 'namespace',
        'class', 'interface', 'trait', 'enum', 'extends', 'implements', 'instanceof', 'insteadof',
        'and', 'or', 'xor', 'not', 'global', 'const', 'var', 'public', 'protected', 'private',
        'abstract', 'final', 'readonly', 'parent',
    ];

    public function __construct(private Symbols $symbols, private ?string $project = null)
    {
    }

    /**
     * @return array{signatures: list<array{label:string, documentation?:array, parameters:list<array{label:string}>}>, activeSignature:int, activeParameter:int}|null
     */
    public function help(string $text, string $path, int $line, int $character): ?array
    {
        $offset = $this->offsetFor($text, $line, $character);
        if ($offset === null) {
            return null;
        }

        $stack = $this->scanTo($text, $offset);

        $call = null;
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            $entry = $stack[$i];
            if (($entry['char'] ?? '') !== '(') {
                continue;
            }
            if (($entry['kind'] ?? '') === 'noncall') {
                continue;
            }
            $call = $entry;
            break;
        }
        if ($call === null) {
            return null;
        }

        $callPos = (int) ($call['pos'] ?? 0);
        $argText = substr($text, $callPos + 1, max(0, $offset - $callPos - 1));
        $active = $this->commaCount($argText);

        return $this->resolveCall($call, $text, $path, $callPos, $active);
    }

    private function offsetFor(string $text, int $line, int $character): ?int
    {
        if ($line < 0 || $character < 0) {
            return null;
        }
        $len = strlen($text);
        $offset = 0;
        for ($cur = 0; $cur < $line; $cur++) {
            $nl = strpos($text, "\n", $offset);
            if ($nl === false) {
                return null;
            }
            $offset = $nl + 1;
        }

        $units = 0;
        $i = $offset;
        while ($i < $len && $units < $character && $text[$i] !== "\n") {
            $byte = ord($text[$i]);
            if ($byte < 0x80) {
                $step = 1;
                $add = 1;
            } elseif (($byte & 0xE0) === 0xC0) {
                $step = 2;
                $add = 1;
            } elseif (($byte & 0xF0) === 0xE0) {
                $step = 3;
                $add = 1;
            } elseif (($byte & 0xF8) === 0xF0) {
                $step = 4;
                $add = 2;
            } else {
                $step = 1;
                $add = 1;
            }
            if ($step > 1 && $i + $step > $len) {
                $step = 1;
                $add = 1;
            }
            if ($units + $add > $character) {
                break;
            }
            $i += $step;
            $units += $add;
        }

        return $i;
    }

    /**
     * Lex the text up to the caret and return the stack of unclosed delimiters.
     * Strings and comments are skipped.
     *
     * @return list<array<string, mixed>>
     */
    private function scanTo(string $text, int $offset): array
    {
        $stack = [];
        $i = 0;
        $special = "'\"#/()[]{}";
        while ($i < $offset) {
            $i += strcspn($text, $special, $i, $offset - $i);
            if ($i >= $offset) {
                break;
            }
            $ch = $text[$i];
            $next = $i + 1 < $offset ? $text[$i + 1] : '';

            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $j = $i + 1;
                while ($j < $offset) {
                    if ($text[$j] === '\\') {
                        $j += 2;
                        continue;
                    }
                    if ($text[$j] === $quote) {
                        $j++;
                        break;
                    }
                    $j++;
                }
                $i = min($j, $offset);
                continue;
            }

            if ($ch === '/' && $next === '/') {
                $nl = strpos($text, "\n", $i + 2);
                if ($nl === false || $nl >= $offset) {
                    break;
                }
                $i = $nl + 1;
                continue;
            }

            if ($ch === '/' && $next === '*') {
                $close = strpos($text, '*/', $i + 2);
                if ($close === false || $close >= $offset) {
                    break;
                }
                $i = $close + 2;
                continue;
            }

            if ($ch === '#') {
                if ($next === '[') {
                    $i++;
                    continue;
                }
                $nl = strpos($text, "\n", $i + 1);
                if ($nl === false || $nl >= $offset) {
                    break;
                }
                $i = $nl + 1;
                continue;
            }

            if ($ch === '(') {
                $info = $this->classifyParen($text, $i);
                $info['char'] = '(';
                $info['pos'] = $i;
                $stack[] = $info;
                $i++;
                continue;
            }

            if ($ch === '[' || $ch === '{') {
                $stack[] = ['char' => $ch, 'pos' => $i, 'kind' => 'bracket'];
                $i++;
                continue;
            }

            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $match = $ch === ')' ? '(' : ($ch === ']' ? '[' : '{');
                for ($k = count($stack) - 1; $k >= 0; $k--) {
                    if (($stack[$k]['char'] ?? '') === $match) {
                        array_splice($stack, $k);
                        break;
                    }
                }
                $i++;
                continue;
            }

            $i++;
        }

        return $stack;
    }

    /**
     * Classify the parenthesis at $pos as a call (with callee metadata) or not.
     *
     * @return array<string, mixed>
     */
    private function classifyParen(string $text, int $pos): array
    {
        $start = max(0, $pos - 300);
        $window = rtrim(substr($text, $start, $pos - $start));
        if ($window === '') {
            return ['kind' => 'noncall'];
        }

        if (preg_match('/(\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*)\s*::\s*([A-Za-z_][A-Za-z0-9_]*)$/', $window, $m, PREG_OFFSET_CAPTURE) === 1) {
            $mStart = (int) $m[0][1];
            $prev = $mStart > 0 ? $window[$mStart - 1] : ($start > 0 ? $text[$start - 1] : '');
            if ($prev !== '$' && !$this->isIdentChar($prev)) {
                return [
                    'kind' => 'call',
                    'type' => 'static',
                    'class' => (string) $m[1][0],
                    'method' => (string) $m[2][0],
                ];
            }
        }

        if (preg_match('/\$([A-Za-z_][A-Za-z0-9_]*)\s*(?:\?->|->)\s*([A-Za-z_][A-Za-z0-9_]*)$/', $window, $m, PREG_OFFSET_CAPTURE) === 1) {
            $mStart = (int) $m[0][1];
            $prev = $mStart > 0 ? $window[$mStart - 1] : ($start > 0 ? $text[$start - 1] : '');
            if ($prev !== '$' && !$this->isIdentChar($prev)) {
                return [
                    'kind' => 'call',
                    'type' => 'instance',
                    'var' => (string) $m[1][0],
                    'method' => (string) $m[2][0],
                ];
            }
        }

        if (preg_match('/(\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*)$/', $window, $m, PREG_OFFSET_CAPTURE) === 1) {
            $name = (string) $m[1][0];
            $mStart = (int) $m[0][1];
            $prev = $mStart > 0 ? $window[$mStart - 1] : ($start > 0 ? $text[$start - 1] : '');
            if ($prev === '$' || $prev === '>' || $prev === ':') {
                return ['kind' => 'call', 'type' => 'dynamic'];
            }
            if (in_array(strtolower($name), self::RESERVED, true)) {
                return ['kind' => 'noncall'];
            }
            $prefix = rtrim(substr($window, 0, $mStart), "& \t\r\n");
            if (preg_match('/(?:^|[^A-Za-z0-9_\\\\])(?:new|function|fn|extends|implements|use|namespace|class|interface|trait|enum|const|instanceof|insteadof|abstract|final|readonly)$/i', $prefix) === 1) {
                return ['kind' => 'noncall'];
            }

            return ['kind' => 'call', 'type' => 'function', 'name' => $name];
        }

        return ['kind' => 'noncall'];
    }

    private function isIdentChar(string $ch): bool
    {
        if ($ch === '') {
            return false;
        }
        $byte = ord($ch);

        return $byte >= 0x80 || ctype_alnum($ch) || $ch === '_';
    }

    /**
     * Count top-level commas, skipping strings, comments and nested delimiters.
     */
    private function commaCount(string $args): int
    {
        $count = 0;
        $depth = 0;
        $len = strlen($args);
        $i = 0;
        while ($i < $len) {
            $ch = $args[$i];
            $next = $i + 1 < $len ? $args[$i + 1] : '';

            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $j = $i + 1;
                while ($j < $len) {
                    if ($args[$j] === '\\') {
                        $j += 2;
                        continue;
                    }
                    if ($args[$j] === $quote) {
                        $j++;
                        break;
                    }
                    $j++;
                }
                $i = min($j, $len);
                continue;
            }

            if ($ch === '/' && $next === '/') {
                $nl = strpos($args, "\n", $i + 2);
                if ($nl === false) {
                    break;
                }
                $i = $nl + 1;
                continue;
            }

            if ($ch === '/' && $next === '*') {
                $close = strpos($args, '*/', $i + 2);
                if ($close === false) {
                    break;
                }
                $i = $close + 2;
                continue;
            }

            if ($ch === '#') {
                if ($next === '[') {
                    $i++;
                    continue;
                }
                $nl = strpos($args, "\n", $i + 1);
                if ($nl === false) {
                    break;
                }
                $i = $nl + 1;
                continue;
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth = max(0, $depth - 1);
            } elseif ($ch === ',' && $depth === 0) {
                $count++;
            }
            $i++;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $call
     * @return array{signatures: list<array{label:string, documentation?:array, parameters:list<array{label:string}>}>, activeSignature:int, activeParameter:int}|null
     */
    private function resolveCall(array $call, string $text, string $path, int $callPos, int $active): ?array
    {
        $type = (string) ($call['type'] ?? '');

        if ($type === 'function') {
            $name = strtolower(ltrim((string) ($call['name'] ?? ''), '\\'));
            if (!isset(self::HELPERS[$name])) {
                return null;
            }
            [$signature, $doc] = self::HELPERS[$name];
            $params = $this->parseParameters($signature);

            return [
                'signatures' => [[
                    'label' => $signature,
                    'documentation' => ['kind' => 'markdown', 'value' => $doc],
                    'parameters' => array_map(static fn (string $p): array => ['label' => $p], $params),
                ]],
                'activeSignature' => 0,
                'activeParameter' => $active,
            ];
        }

        if ($type === 'static') {
            $class = $this->resolveClassName((string) ($call['class'] ?? ''), $text);
            $method = (string) ($call['method'] ?? '');
            if ($class === null || $method === '') {
                return null;
            }

            return $this->methodSignatures($class, $method, $active);
        }

        if ($type === 'instance') {
            $var = (string) ($call['var'] ?? '');
            $method = (string) ($call['method'] ?? '');
            if ($var === '' || $method === '') {
                return null;
            }
            $class = $var === 'this' ? $this->declaredClass($text) : $this->variableClass($var, $text, $callPos);
            if ($class === null) {
                return null;
            }
            $class = $this->resolveClassName($class, $text);
            if ($class === null) {
                return null;
            }

            return $this->methodSignatures($class, $method, $active);
        }

        return null;
    }

    private function resolveClassName(string $class, string $text): ?string
    {
        $class = trim($class);
        if ($class === '') {
            return null;
        }
        $lower = strtolower($class);
        if ($lower === 'self' || $lower === 'static') {
            return $this->declaredClass($text);
        }
        if ($lower === 'parent') {
            return null;
        }

        return $class;
    }

    /**
     * @return array{signatures: list<array{label:string, documentation?:array, parameters:list<array{label:string}>}>, activeSignature:int, activeParameter:int}|null
     */
    private function methodSignatures(string $class, string $method, int $active): ?array
    {
        $methods = $this->symbols->methodsFor($class);
        if ($methods === []) {
            $short = Symbols::short(ltrim($class, '\\'));
            if ($short !== ltrim($class, '\\')) {
                $methods = $this->symbols->methodsFor($short);
            }
        }
        if ($methods === []) {
            return null;
        }

        $signatures = [];
        $seen = [];
        foreach ($methods as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = $entry['name'] ?? null;
            if (!is_string($name) || strcasecmp($name, $method) !== 0) {
                continue;
            }
            $raw = $entry['signature'] ?? null;
            if (!is_string($raw) || trim($raw) === '') {
                continue;
            }
            $label = trim($raw);
            if (isset($seen[$label])) {
                continue;
            }
            $seen[$label] = true;

            $params = $this->parseParameters($label);
            $signatures[] = [
                'label' => $label,
                'documentation' => ['kind' => 'markdown', 'value' => $this->methodDocumentation($entry)],
                'parameters' => array_map(static fn (string $p): array => ['label' => $p], $params),
            ];
            if (count($signatures) >= 3) {
                break;
            }
        }

        if ($signatures === []) {
            return null;
        }

        return [
            'signatures' => $signatures,
            'activeSignature' => 0,
            'activeParameter' => $active,
        ];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function methodDocumentation(array $entry): string
    {
        $parts = [];
        $summary = isset($entry['summary']) && is_string($entry['summary']) ? trim($entry['summary']) : '';
        if ($summary !== '') {
            $parts[] = $summary;
        }

        $declaring = isset($entry['declaring']) && is_string($entry['declaring']) ? trim($entry['declaring']) : '';
        $file = isset($entry['file']) && is_string($entry['file']) && $entry['file'] !== '' ? $entry['file'] : null;
        $line = isset($entry['line']) && is_int($entry['line']) ? $entry['line'] : null;

        $source = '';
        if ($declaring !== '') {
            $source .= 'Declared in `' . $declaring . '`';
        }
        if ($file !== null) {
            $source .= ($source !== '' ? ' — ' : '') . '`' . $file . ($line !== null ? ':' . $line : '') . '`';
        }
        if ($source !== '') {
            $parts[] = $source;
        }

        return implode("\n\n", $parts);
    }

    /**
     * Resolve the class of an instance variable from assignments, docblocks or type hints.
     */
    private function variableClass(string $var, string $text, int $callPos): ?string
    {
        $before = substr($text, 0, max(0, $callPos));
        $q = preg_quote($var, '/');

        $patterns = [
            '/@var\s+([\\\\A-Za-z_][\\\\A-Za-z0-9_|?\[\]]*)\s+\$' . $q . '\b/',
            '/\$' . $q . '\s*=\s*new\s+(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)\b/',
            '/\$' . $q . '\s*=\s*(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)\s*::/',
            '/(?<![\\\\A-Za-z0-9_$])(\??(?:\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*\|?)+)\s+(?:\.\.\.\s*)?\$' . $q . '\b/',
        ];

        /** @var list<array{int, string}> $candidates */
        $candidates = [];
        foreach ($patterns as $pattern) {
            $matches = [];
            if (preg_match_all($pattern, $before, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($matches as $match) {
                if (!isset($match[1][0], $match[0][1])) {
                    continue;
                }
                $raw = $match[1][0];
                if (!is_string($raw)) {
                    continue;
                }
                $candidates[] = [(int) $match[0][1], $raw];
            }
        }

        usort($candidates, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        for ($i = count($candidates) - 1; $i >= 0; $i--) {
            $class = $this->cleanType($candidates[$i][1]);
            if ($class !== null) {
                return $class;
            }
        }

        return null;
    }

    private function cleanType(string $raw): ?string
    {
        foreach (explode('|', trim($raw)) as $part) {
            $part = trim($part, " \t\r\n\0\x0B?");
            if ($part === '' || str_contains($part, '[') || str_contains($part, ']')) {
                continue;
            }
            if (preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*$/', $part) !== 1) {
                continue;
            }
            if (in_array(strtolower($part), self::NON_CLASS_TYPES, true)) {
                continue;
            }

            return $part;
        }

        return null;
    }

    private function declaredClass(string $text): ?string
    {
        $namespace = '';
        if (preg_match('/\bnamespace\s+([A-Za-z_][A-Za-z0-9_\\\\]*)\s*[;{]/', $text, $m) === 1) {
            $namespace = $m[1];
        }
        if (preg_match('/\b(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/', $text, $m) !== 1) {
            return null;
        }
        $name = $m[1];

        return $namespace !== '' ? $namespace . '\\' . $name : $name;
    }

    /**
     * @return list<string>
     */
    private function parseParameters(string $signature): array
    {
        $open = strpos($signature, '(');
        if ($open === false) {
            return [];
        }
        $len = strlen($signature);
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        $close = null;
        for ($i = $open; $i < $len; $i++) {
            $ch = $signature[$i];
            if ($inSingle) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === "'") {
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === '"') {
                    $inDouble = false;
                }
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    $close = $i;
                    break;
                }
            }
        }
        if ($close === null) {
            return [];
        }

        $inner = substr($signature, $open + 1, $close - $open - 1);
        if (trim($inner) === '') {
            return [];
        }

        $params = [];
        $current = '';
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        $innerLen = strlen($inner);
        for ($i = 0; $i < $innerLen; $i++) {
            $ch = $inner[$i];
            if ($inSingle) {
                $current .= $ch;
                if ($ch === '\\' && $i + 1 < $innerLen) {
                    $current .= $inner[++$i];
                } elseif ($ch === "'") {
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                $current .= $ch;
                if ($ch === '\\' && $i + 1 < $innerLen) {
                    $current .= $inner[++$i];
                } elseif ($ch === '"') {
                    $inDouble = false;
                }
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                $current .= $ch;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $current .= $ch;
                continue;
            }
            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
                $current .= $ch;
                continue;
            }
            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth = max(0, $depth - 1);
                $current .= $ch;
                continue;
            }
            if ($ch === ',' && $depth === 0) {
                $param = trim($current);
                if ($param !== '') {
                    $params[] = $param;
                }
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $param = trim($current);
        if ($param !== '') {
            $params[] = $param;
        }

        return $params;
    }
}
