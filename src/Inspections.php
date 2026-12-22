<?php

declare(strict_types=1);

namespace LaravelLsp;

/**
 * Laravel-aware diagnostics and quick fixes. Everything is multi-line aware:
 * regex matches run over the whole document and offsets are mapped back to
 * LSP lines/columns, so `Model::where(\n 'col')` is checked like a one-liner.
 */
final class Inspections
{
    private const SOURCE = 'laravel-lsp';
    private const SEVERITY = 2;
    private const MAX_LINES = 8000;

    private const COLUMN_METHODS = [
        'whereIn', 'whereNotIn', 'firstWhere', 'whereNotNull', 'whereNull',
        'whereDate', 'whereBetween', 'whereColumn', 'orWhere', 'orderBy',
        'pluck', 'select', 'value', 'groupBy', 'having', 'findOrFail',
        'find', 'where',
    ];

    /** @var array<string, true> */
    private const VALIDATION_RULES = [
        'required' => true, 'nullable' => true, 'string' => true,
        'integer' => true, 'numeric' => true, 'boolean' => true,
        'array' => true, 'email' => true, 'url' => true, 'ip' => true,
        'uuid' => true, 'date' => true, 'date_format' => true,
        'min' => true, 'max' => true, 'between' => true, 'size' => true,
        'in' => true, 'not_in' => true, 'unique' => true, 'exists' => true,
        'confirmed' => true, 'password' => true, 'image' => true,
        'mimes' => true, 'mimetypes' => true, 'file' => true, 'json' => true,
        'accepted' => true, 'accepted_if' => true, 'alpha_dash' => true,
        'alpha' => true, 'alpha_num' => true, 'ascii' => true, 'bail' => true,
        'digits' => true, 'digits_between' => true, 'distinct' => true,
        'filled' => true, 'sometimes' => true, 'starts_with' => true,
        'ends_with' => true, 'timezone' => true, 'decimal' => true,
        'gt' => true, 'gte' => true, 'lt' => true, 'lte' => true,
        'prohibited' => true, 'prohibited_if' => true,
        'prohibited_if_accepted' => true, 'prohibited_if_declined' => true,
        'prohibited_unless' => true, 'active_url' => true, 'after' => true,
        'after_or_equal' => true, 'before' => true, 'before_or_equal' => true,
        'current_password' => true, 'date_equals' => true, 'declined' => true,
        'declined_if' => true, 'different' => true, 'doesnt_end_with' => true,
        'doesnt_start_with' => true, 'enum' => true, 'exclude' => true,
        'exclude_if' => true, 'exclude_unless' => true, 'exclude_with' => true,
        'exclude_without' => true, 'extensions' => true, 'in_array' => true,
        'ipv4' => true, 'ipv6' => true, 'mac_address' => true, 'missing' => true,
        'missing_if' => true, 'missing_unless' => true, 'missing_with' => true,
        'missing_without' => true, 'multiple_of' => true, 'not_regex' => true,
        'present' => true, 'present_if' => true, 'present_unless' => true,
        'present_with' => true, 'present_without' => true, 'required_if' => true,
        'required_if_accepted' => true, 'required_if_declined' => true,
        'required_unless' => true, 'required_with' => true,
        'required_with_all' => true, 'required_without' => true,
        'required_without_all' => true, 'same' => true, 'regex' => true,
        'lower' => true, 'list' => true, 'encoding' => true, 'hex_color' => true,
        'base64' => true, 'required_array_keys' => true, 'uppercase' => true,
        'ulid' => true,
    ];

    private const DEFAULT_MIDDLEWARE = [
        'auth', 'guest', 'can', 'throttle', 'signed', 'verified',
        'password.confirm', 'bindings', 'cache.headers', 'web', 'api',
    ];

    public function __construct(private Symbols $symbols, private ?string $project = null) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function diagnostics(string $text, string $path, string $languageId = 'php'): array
    {
        if ($text === '') {
            return [];
        }
        $lineStarts = $this->lineStarts($text);
        if (count($lineStarts) > self::MAX_LINES + 1) {
            return [];
        }
        $masked = $this->mask($text, false);
        $code = $this->mask($text, true);
        $tables = $this->symbols->tables();
        $diagnostics = [];

        $this->checkColumns($masked, $code, $text, $lineStarts, $diagnostics);
        $this->checkEnumValues($masked, $code, $text, $lineStarts, $diagnostics);
        $this->checkViews($masked, $code, $text, $lineStarts, $diagnostics);
        $this->checkConfig($masked, $code, $text, $lineStarts, $diagnostics);
        $this->checkRoutes($masked, $code, $text, $lineStarts, $diagnostics);
        $this->checkTranslations($masked, $code, $text, $lineStarts, $diagnostics);
        $this->checkEnv($masked, $text, $path, $lineStarts, $diagnostics);
        $this->checkAbilities($masked, $code, $text, $lineStarts, $diagnostics);
        $this->checkDisks($masked, $code, $text, $lineStarts, $diagnostics);
        $this->checkMiddleware($masked, $code, $text, $lineStarts, $diagnostics);
        $this->checkValidation($masked, $code, $text, $path, $tables, $lineStarts, $diagnostics);
        $this->checkDbTables($masked, $code, $text, $tables, $lineStarts, $diagnostics);
        $this->checkFillable($masked, $text, $path, $lineStarts, $diagnostics);
        $this->checkRouteActions($masked, $code, $text, $path, $lineStarts, $diagnostics);
        $this->checkN1($masked, $code, $text, $lineStarts, $diagnostics);

        $unique = [];
        foreach ($diagnostics as $diagnostic) {
            $key = (string) ($diagnostic['code'] ?? '') . '|'
                . (int) ($diagnostic['range']['start']['line'] ?? 0) . '|'
                . (int) ($diagnostic['range']['start']['character'] ?? 0) . '|'
                . (int) ($diagnostic['range']['end']['character'] ?? 0) . '|'
                . (string) ($diagnostic['message'] ?? '');
            $unique[$key] = $diagnostic;
        }
        $diagnostics = array_values($unique);
        usort($diagnostics, static function (array $a, array $b): int {
            return [$a['range']['start']['line'], $a['range']['start']['character'], (string) $a['code']]
                <=> [$b['range']['start']['line'], $b['range']['start']['character'], (string) $b['code']];
        });

        return $diagnostics;
    }

    /**
     * @param list<array<string, mixed>> $diagnostics
     * @return list<array<string, mixed>>
     */
    public function quickFixes(string $uri, string $text, string $path, array $diagnostics): array
    {
        $lines = preg_split('/\R/', $text) ?: [];
        $actions = [];
        foreach ($diagnostics as $diagnostic) {
            if (!is_array($diagnostic) || ($diagnostic['source'] ?? '') !== self::SOURCE) {
                continue;
            }
            $range = $diagnostic['range'] ?? null;
            if (!is_array($range)) {
                continue;
            }
            $lineNo = (int) ($range['start']['line'] ?? 0);
            $start = (int) ($range['start']['character'] ?? 0);
            $end = (int) ($range['end']['character'] ?? $start);
            if ((int) ($range['end']['line'] ?? $lineNo) !== $lineNo || $end <= $start) {
                continue;
            }
            $value = substr($lines[$lineNo] ?? '', $start, $end - $start);
            if ($value === '') {
                continue;
            }
            $code = is_string($diagnostic['code'] ?? null) ? $diagnostic['code'] : '';
            $candidates = $this->candidatesFor($code, $lineNo, $lines, $path, $text);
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

    /* --------------------------------------------------------- text helpers */

    /**
     * @return list<int>
     */
    private function lineStarts(string $text): array
    {
        $starts = [0];
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === "\n") {
                $starts[] = $i + 1;
            } elseif ($char === "\r") {
                if ($i + 1 < $length && $text[$i + 1] === "\n") {
                    $i++;
                }
                $starts[] = $i + 1;
            }
        }

        return $starts;
    }

    /**
     * @param list<int> $starts
     * @return array{0:int,1:int}
     */
    private function position(array $starts, int $offset, int $max): array
    {
        $offset = max(0, min($offset, $max));
        $low = 0;
        $high = count($starts) - 1;
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if (($starts[$mid] ?? 0) <= $offset) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        return [$low, $offset - ($starts[$low] ?? 0)];
    }

    /**
     * Comments are always blanked (length and newlines preserved). When
     * $blankStrings is true the contents of string literals are blanked too,
     * which makes delimiter balancing safe.
     */
    private function mask(string $text, bool $blankStrings): string
    {
        $out = $text;
        $length = strlen($text);
        $state = 'code';
        $i = 0;
        while ($i < $length) {
            $char = $text[$i];
            if ($state === 'line') {
                if ($char === "\n" || $char === "\r") {
                    $state = 'code';
                    $i++;
                    continue;
                }
                $out[$i] = ' ';
                $i++;
                continue;
            }
            if ($state === 'block') {
                if ($char === '*' && $i + 1 < $length && $text[$i + 1] === '/') {
                    $out[$i] = ' ';
                    $out[$i + 1] = ' ';
                    $i += 2;
                    $state = 'code';
                    continue;
                }
                if ($char !== "\n" && $char !== "\r") {
                    $out[$i] = ' ';
                }
                $i++;
                continue;
            }
            if ($state === 'single' || $state === 'double') {
                $quote = $state === 'single' ? "'" : '"';
                if ($char === "\n" || $char === "\r") {
                    // Unterminated string while typing: recover at end of line so
                    // the rest of the file is still inspected.
                    $state = 'code';
                    $i++;
                    continue;
                }
                if ($blankStrings && $char !== "\n" && $char !== "\r") {
                    $out[$i] = ' ';
                }
                if ($char === '\\' && $i + 1 < $length) {
                    if ($blankStrings && $text[$i + 1] !== "\n" && $text[$i + 1] !== "\r") {
                        $out[$i + 1] = ' ';
                    }
                    $i += 2;
                    continue;
                }
                if ($char === $quote) {
                    $state = 'code';
                }
                $i++;
                continue;
            }

            if ($char === "'" || $char === '"') {
                $state = $char === "'" ? 'single' : 'double';
                if ($blankStrings) {
                    $out[$i] = ' ';
                }
                $i++;
                continue;
            }
            if ($char === '/' && $i + 1 < $length && $text[$i + 1] === '/') {
                $out[$i] = ' ';
                $out[$i + 1] = ' ';
                $i += 2;
                $state = 'line';
                continue;
            }
            if ($char === '#') {
                if ($i + 1 < $length && $text[$i + 1] === '[') {
                    $i++;
                    continue;
                }
                $out[$i] = ' ';
                $i++;
                $state = 'line';
                continue;
            }
            if ($char === '/' && $i + 1 < $length && $text[$i + 1] === '*') {
                $out[$i] = ' ';
                $out[$i + 1] = ' ';
                $i += 2;
                $state = 'block';
                continue;
            }
            if ($char === '<' && substr($text, $i, 3) === '<<<') {
                $headerEnd = strpos($text, "\n", $i);
                if ($headerEnd !== false) {
                    $header = substr($text, $i + 3, $headerEnd - $i - 3);
                    if (preg_match('/^[ \t]*([\'"]?)([A-Za-z_][A-Za-z0-9_]*)\1[ \t]*\r?$/', $header, $hm) === 1) {
                        $marker = preg_quote($hm[2], '/');
                        if (preg_match('/^[ \t]*' . $marker . '\b/m', $text, $cm, PREG_OFFSET_CAPTURE, $headerEnd + 1) === 1) {
                            $closeStart = $cm[0][1];
                            $closeEnd = strpos($text, "\n", $closeStart);
                            if ($closeEnd === false) {
                                $closeEnd = $length;
                            }
                            if ($blankStrings) {
                                for ($j = $i; $j < $closeEnd; $j++) {
                                    if ($text[$j] !== "\n" && $text[$j] !== "\r") {
                                        $out[$j] = ' ';
                                    }
                                }
                            }
                            $i = $closeEnd;
                            continue;
                        }
                    }
                }
            }
            $i++;
        }

        return $out;
    }

    private function diagnosticAt(string $text, array $lineStarts, int $offset, int $length, string $message, string $code): array
    {
        [$line, $character] = $this->position($lineStarts, $offset, strlen($text));
        $length = max(0, $length);

        return [
            'range' => [
                'start' => ['line' => $line, 'character' => $character],
                'end' => ['line' => $line, 'character' => $character + $length],
            ],
            'severity' => self::SEVERITY,
            'source' => self::SOURCE,
            'code' => $code,
            'message' => $message,
        ];
    }

    /* ------------------------------------------------------- generic parsing */

    /**
     * @return list<array{match:array<int,array{0:string,1:int}>,open:int,args:list<array{start:int,end:int,text:string}>}>
     */
    private function calls(string $masked, string $code, string $pattern): array
    {
        if (preg_match_all($pattern, $masked, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false || $matches === []) {
            return [];
        }
        $calls = [];
        foreach ($matches as $match) {
            $whole = $match[0][0] ?? '';
            $start = (int) ($match[0][1] ?? 0);
            if ($whole === '') {
                continue;
            }
            $open = $start + strlen($whole) - 1;
            if (($masked[$open] ?? '') !== '(') {
                continue;
            }
            $calls[] = ['match' => $match, 'open' => $open, 'args' => $this->callArguments($masked, $code, $open)];
        }

        return $calls;
    }

    /**
     * @return list<array{start:int,end:int,text:string}>
     */
    private function callArguments(string $masked, string $code, int $open): array
    {
        $length = strlen($code);
        if ($open < 0 || $open >= $length) {
            return [];
        }
        $args = [];
        $depth = 0;
        $start = $open + 1;
        $i = $open + 1;
        for (; $i < $length; $i++) {
            $char = $code[$i];
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
                continue;
            }
            if ($char === ')' || $char === ']' || $char === '}') {
                if ($char === ')' && $depth === 0) {
                    break;
                }
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($char === ',' && $depth === 0) {
                $span = $this->trimSpan($masked, $start, $i);
                if ($span['text'] !== '') {
                    $args[] = $span;
                }
                $start = $i + 1;
            }
        }
        $span = $this->trimSpan($masked, $start, $i);
        if ($span['text'] !== '') {
            $args[] = $span;
        }

        return $args;
    }

    /**
     * @return array{start:int,end:int,text:string}
     */
    private function trimSpan(string $masked, int $start, int $end): array
    {
        $length = strlen($masked);
        $start = max(0, min($start, $length));
        $end = max($start, min($end, $length));
        while ($start < $end && str_contains(" \t\r\n", $masked[$start])) {
            $start++;
        }
        while ($end > $start && str_contains(" \t\r\n", $masked[$end - 1])) {
            $end--;
        }

        return ['start' => $start, 'end' => $end, 'text' => substr($masked, $start, $end - $start)];
    }

    /**
     * @return list<array{start:int,end:int,text:string}>
     */
    private function arrayElements(string $masked, string $code, int $open): array
    {
        $length = strlen($code);
        if ($open < 0 || $open >= $length || $code[$open] !== '[') {
            return [];
        }
        $elements = [];
        $depth = 0;
        $start = $open + 1;
        $i = $open + 1;
        for (; $i < $length; $i++) {
            $char = $code[$i];
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
                continue;
            }
            if ($char === ')' || $char === ']' || $char === '}') {
                if ($char === ']' && $depth === 0) {
                    break;
                }
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($char === ',' && $depth === 0) {
                $span = $this->trimSpan($masked, $start, $i);
                if ($span['text'] !== '') {
                    $elements[] = $span;
                }
                $start = $i + 1;
            }
        }
        $span = $this->trimSpan($masked, $start, $i);
        if ($span['text'] !== '') {
            $elements[] = $span;
        }

        return $elements;
    }

    /**
     * @param array{start:int,end:int,text:string}|null $span
     * @return array{value:string,offset:int}|null
     */
    private function stringLiteral(?array $span): ?array
    {
        if ($span === null) {
            return null;
        }
        $text = $span['text'];
        $length = strlen($text);
        if ($length < 2) {
            return null;
        }
        $quote = $text[0];
        if ($quote !== "'" && $quote !== '"') {
            return null;
        }
        if ($text[$length - 1] !== $quote) {
            return null;
        }
        $content = substr($text, 1, $length - 2);
        if (str_contains($content, $quote) || str_contains($content, "\n") || str_contains($content, "\r")) {
            return null;
        }
        if ($quote === '"' && str_contains($content, '$')) {
            return null;
        }

        return ['value' => $content, 'offset' => $span['start'] + 1];
    }

    /**
     * @param array{start:int,end:int,text:string} $span
     * @return array{start:int,end:int,text:string}
     */
    private function splitKeyValue(string $masked, string $code, array $span): array
    {
        $depth = 0;
        $end = $span['end'] - 1;
        for ($i = $span['start']; $i < $end; $i++) {
            $char = $code[$i] ?? '';
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
                continue;
            }
            if ($char === ')' || $char === ']' || $char === '}') {
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($depth === 0 && $char === '=' && ($code[$i + 1] ?? '') === '>') {
                return $this->trimSpan($masked, $i + 2, $span['end']);
            }
        }

        return $span;
    }

    private function matchingBrace(string $code, int $open): int
    {
        $length = strlen($code);
        if ($open < 0 || $open >= $length || $code[$open] !== '{') {
            return $open;
        }
        $depth = 0;
        for ($i = $open; $i < $length; $i++) {
            $char = $code[$i];
            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return $length;
    }

    private function statementEnd(string $code, int $start): int
    {
        $length = strlen($code);
        $depth = 0;
        for ($i = max(0, $start); $i < $length; $i++) {
            $char = $code[$i];
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
                continue;
            }
            if ($char === ')' || $char === ']' || $char === '}') {
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($char === ';' && $depth === 0) {
                return $i;
            }
        }

        return $length;
    }

    /**
     * @return list<string>
     */
    private function eagerLoadedNames(string $expression, bool $includeWith = true): array
    {
        $alternation = $includeWith ? 'loadMissing|with|load' : 'loadMissing|load';
        $count = preg_match_all('/\b(?:' . $alternation . ')\s*\(/', $expression, $matches, PREG_OFFSET_CAPTURE);
        if ($count === false || $count === 0) {
            return [];
        }
        $names = [];
        foreach ($matches[0] as $match) {
            $whole = $match[0];
            $open = (int) $match[1] + strlen($whole) - 1;
            foreach ($this->callArguments($expression, $expression, $open) as $argument) {
                if ($argument['text'] === '') {
                    continue;
                }
                if ($argument['text'][0] === '[') {
                    foreach ($this->arrayElements($expression, $expression, $argument['start']) as $element) {
                        $literal = $this->stringLiteral($element);
                        if ($literal !== null) {
                            $names[] = $literal['value'];
                        } elseif (preg_match('/^([\'"])([^\'"]+)\1\s*=>/', $element['text'], $key) === 1) {
                            $names[] = $key[2];
                        }
                    }
                } else {
                    $literal = $this->stringLiteral($argument);
                    if ($literal !== null) {
                        $names[] = $literal['value'];
                    }
                }
            }
        }
        $loaded = [];
        foreach ($names as $name) {
            $name = explode(':', $name, 2)[0];
            $name = explode('.', $name, 2)[0];
            $name = trim($name);
            if ($name !== '') {
                $loaded[$name] = true;
            }
        }

        return array_keys($loaded);
    }

    /**
     * @param array<string, mixed> $model
     * @return array{class:string,values:list<string>}|null
     */
    private function enumForColumn(array $model, string $column): ?array
    {
        $casts = $model['enumCasts'] ?? null;
        if (!is_array($casts) || !array_key_exists($column, $casts)) {
            return null;
        }
        $cast = $casts[$column];
        if (is_string($cast)) {
            $cast = $this->findEnum($cast);
        }
        if (!is_array($cast)) {
            return null;
        }
        $class = $cast['class'] ?? $cast['fqcn'] ?? $cast['name'] ?? null;
        if (!is_string($class) || $class === '') {
            $class = $column;
        }
        $values = [];
        foreach ((is_array($cast['cases'] ?? null) ? $cast['cases'] : []) as $case) {
            if (is_array($case)) {
                if (array_key_exists('value', $case)) {
                    $values[] = (string) $case['value'];
                } elseif (array_key_exists('name', $case)) {
                    $values[] = (string) $case['name'];
                }
            } elseif (is_string($case) || is_int($case)) {
                $values[] = (string) $case;
            }
        }

        return ['class' => $class, 'values' => $values];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findEnum(string $name): ?array
    {
        $name = ltrim($name, '\\');
        $enums = $this->symbols->enums();
        if (isset($enums[$name]) && is_array($enums[$name])) {
            return $enums[$name];
        }
        foreach ($enums as $fqcn => $enum) {
            if (Symbols::short((string) $fqcn) === $name && is_array($enum)) {
                return $enum;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $owner
     * @return list<string>
     */
    private function methodNames(array $owner): array
    {
        $methods = $owner['methods'] ?? null;
        if (!is_array($methods)) {
            return [];
        }
        $names = [];
        foreach ($methods as $key => $method) {
            if (is_string($method)) {
                $names[] = $method;
            } elseif (is_array($method) && isset($method['name']) && is_string($method['name'])) {
                $names[] = $method['name'];
            } elseif (is_string($key)) {
                $names[] = $key;
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private function gateDefines(string $masked): array
    {
        if (preg_match_all('/Gate::define\s*\(\s*([\'"])([^\'"\r\n]+)\1/', $masked, $matches) === false) {
            return [];
        }

        return array_values(array_map('strval', $matches[2] ?? []));
    }

    private function normalizedPath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    private function isRoutesPath(string $path): bool
    {
        return preg_match('#(?:^|/)routes/#', $this->normalizedPath($path)) === 1;
    }

    private function isFormRequestPath(string $path): bool
    {
        return preg_match('#/Http/Requests/#i', $this->normalizedPath($path)) === 1;
    }

    /* ------------------------------------------------------------- checks */

    private function checkColumns(string $masked, string $code, string $text, array $lineStarts, array &$out): void
    {
        $pattern = '/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::(?:'
            . implode('|', self::COLUMN_METHODS) . ')\s*\(/';
        foreach ($this->calls($masked, $code, $pattern) as $call) {
            $class = (string) ($call['match'][1][0] ?? '');
            if ($class === '') {
                continue;
            }
            $model = $this->symbols->modelFor($class);
            if ($model === null) {
                continue;
            }
            $columns = $model['columns'] ?? null;
            if (!is_array($columns) || $columns === []) {
                continue;
            }
            $literal = $this->stringLiteral($call['args'][0] ?? null);
            if ($literal === null || $literal['value'] === '') {
                continue;
            }
            if (!in_array($literal['value'], $columns, true)) {
                $out[] = $this->diagnosticAt(
                    $text,
                    $lineStarts,
                    $literal['offset'],
                    strlen($literal['value']),
                    sprintf('Column "%s" does not exist on table "%s"', $literal['value'], (string) ($model['table'] ?? '?')),
                    'laravel.unknown_column'
                );
            }
        }
    }

    private function checkEnumValues(string $masked, string $code, string $text, array $lineStarts, array &$out): void
    {
        $pattern = '/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::where\s*\(/';
        foreach ($this->calls($masked, $code, $pattern) as $call) {
            $class = (string) ($call['match'][1][0] ?? '');
            $model = $class === '' ? null : $this->symbols->modelFor($class);
            if ($model === null) {
                continue;
            }
            $column = $this->stringLiteral($call['args'][0] ?? null);
            $value = $this->stringLiteral($call['args'][1] ?? null);
            if ($column === null || $value === null) {
                continue;
            }
            $enum = $this->enumForColumn($model, $column['value']);
            if ($enum === null || $enum['values'] === []) {
                continue;
            }
            if (!in_array($value['value'], $enum['values'], true)) {
                $out[] = $this->diagnosticAt(
                    $text,
                    $lineStarts,
                    $value['offset'],
                    strlen($value['value']),
                    sprintf('Value "%s" is not a case of %s', $value['value'], $enum['class']),
                    'laravel.unknown_enum_value'
                );
            }
        }
    }

    private function checkViews(string $masked, string $code, string $text, array $lineStarts, array &$out): void
    {
        $views = $this->symbols->views();
        if ($views === []) {
            return;
        }
        foreach ($this->calls($masked, $code, '/(?:(?<!Route::)\bview|View::make)\s*\(/') as $call) {
            $literal = $this->stringLiteral($call['args'][0] ?? null);
            if ($literal === null || $literal['value'] === '' || isset($views[$literal['value']])) {
                continue;
            }
            $out[] = $this->diagnosticAt(
                $text,
                $lineStarts,
                $literal['offset'],
                strlen($literal['value']),
                sprintf('View "%s" not found', $literal['value']),
                'laravel.unknown_view'
            );
        }
    }

    private function checkConfig(string $masked, string $code, string $text, array $lineStarts, array &$out): void
    {
        $config = $this->symbols->config();
        if ($config === []) {
            return;
        }
        foreach ($this->calls($masked, $code, '/\bconfig\s*\(/') as $call) {
            $literal = $this->stringLiteral($call['args'][0] ?? null);
            if ($literal === null || $literal['value'] === '' || isset($config[$literal['value']])) {
                continue;
            }
            $out[] = $this->diagnosticAt(
                $text,
                $lineStarts,
                $literal['offset'],
                strlen($literal['value']),
                sprintf('Config key "%s" not found', $literal['value']),
                'laravel.unknown_config'
            );
        }
    }

    private function checkRoutes(string $masked, string $code, string $text, array $lineStarts, array &$out): void
    {
        $routes = $this->symbols->routes();
        if ($routes === []) {
            return;
        }
        foreach ($this->calls($masked, $code, '/\broute\s*\(/') as $call) {
            $literal = $this->stringLiteral($call['args'][0] ?? null);
            if ($literal === null || $literal['value'] === '' || isset($routes[$literal['value']])) {
                continue;
            }
            $out[] = $this->diagnosticAt(
                $text,
                $lineStarts,
                $literal['offset'],
                strlen($literal['value']),
                sprintf('Route "%s" not found', $literal['value']),
                'laravel.unknown_route'
            );
        }
    }

    private function checkTranslations(string $masked, string $code, string $text, array $lineStarts, array &$out): void
    {
        $translations = $this->symbols->translations();
        if ($translations === []) {
            return;
        }
        $keys = array_map('strval', array_keys($translations));
        foreach ($this->calls($masked, $code, '/(?:\b__|\btrans_choice|\btrans|@lang)\s*\(/') as $call) {
            $literal = $this->stringLiteral($call['args'][0] ?? null);
            if ($literal === null || $literal['value'] === '') {
                continue;
            }
            if (isset($translations[$literal['value']])) {
                continue;
            }
            $known = false;
            $prefix = $literal['value'] . '.';
            foreach ($keys as $key) {
                if (str_starts_with($key, $prefix)) {
                    $known = true;
                    break;
                }
            }
            if ($known) {
                continue;
            }
            $out[] = $this->diagnosticAt(
                $text,
                $lineStarts,
                $literal['offset'],
                strlen($literal['value']),
                sprintf('Translation key "%s" not found', $literal['value']),
                'laravel.unknown_translation'
            );
        }
    }

    private function checkEnv(string $masked, string $text, string $path, array $lineStarts, array &$out): void
    {
        if (str_contains($this->normalizedPath($path), '/config/')) {
            return;
        }
        if (preg_match_all('/\benv\s*\(/', $masked, $matches, PREG_OFFSET_CAPTURE) === false) {
            return;
        }
        foreach ($matches[0] as $match) {
            $out[] = $this->diagnosticAt(
                $text,
                $lineStarts,
                (int) $match[1],
                4,
                'env() should only be used inside config files',
                'laravel.env_outside_config'
            );
        }
    }

    private function checkAbilities(string $masked, string $code, string $text, array $lineStarts, array &$out): void
    {
        $policies = $this->symbols->policies();
        $gates = $this->symbols->gates();
        if ($policies === [] && $gates === []) {
            return;
        }
        $known = [];
        foreach ($policies as $policy) {
            if (!is_array($policy)) {
                continue;
            }
            foreach ($this->methodNames($policy) as $name) {
                $known[$name] = true;
            }
        }
        foreach (array_keys($gates) as $name) {
            $known[(string) $name] = true;
        }
        foreach ($this->gateDefines($masked) as $name) {
            $known[$name] = true;
        }
        foreach ($this->calls($masked, $code, '/\b(?:authorize|can|cannot|allows|denies)\s*\(/') as $call) {
            $literal = $this->stringLiteral($call['args'][0] ?? null);
            if ($literal === null || $literal['value'] === '' || isset($known[$literal['value']])) {
                continue;
            }
            $out[] = $this->diagnosticAt(
                $text,
                $lineStarts,
                $literal['offset'],
                strlen($literal['value']),
                sprintf('Ability "%s" is not defined in any policy or gate', $literal['value']),
                'laravel.unknown_ability'
            );
        }
    }

    private function checkDisks(string $masked, string $code, string $text, array $lineStarts, array &$out): void
    {
        $config = $this->symbols->config();
        if ($config === []) {
            return;
        }
        foreach ($this->calls($masked, $code, '/\bStorage::disk\s*\(/') as $call) {
            $literal = $this->stringLiteral($call['args'][0] ?? null);
            if ($literal === null || $literal['value'] === '') {
                continue;
            }
            if (isset($config['filesystems.disks.' . $literal['value']])) {
                continue;
            }
            $out[] = $this->diagnosticAt(
                $text,
                $lineStarts,
                $literal['offset'],
                strlen($literal['value']),
                sprintf('Disk "%s" is not configured', $literal['value']),
                'laravel.unknown_disk'
            );
        }
    }

    private function checkMiddleware(string $masked, string $code, string $text, array $lineStarts, array &$out): void
    {
        $aliases = $this->symbols->middlewareAliases();
        if ($aliases === []) {
            return;
        }
        $known = [];
        foreach (array_keys($aliases) as $name) {
            $known[(string) $name] = true;
        }
        foreach (array_keys($this->symbols->middlewareGroups()) as $name) {
            $known[(string) $name] = true;
        }
        foreach (self::DEFAULT_MIDDLEWARE as $name) {
            $known[$name] = true;
        }

        foreach ($this->calls($masked, $code, '/(?:->|::)middleware\s*\(/') as $call) {
            $literals = [];
            foreach ($call['args'] as $argument) {
                if ($argument['text'] === '') {
                    continue;
                }
                if ($argument['text'][0] === '[') {
                    foreach ($this->arrayElements($masked, $code, $argument['start']) as $element) {
                        $value = $this->splitKeyValue($masked, $code, $element);
                        $literal = $this->stringLiteral($value);
                        if ($literal !== null) {
                            $literals[] = $literal;
                        }
                    }
                } else {
                    $literal = $this->stringLiteral($argument);
                    if ($literal !== null) {
                        $literals[] = $literal;
                    }
                }
            }
            foreach ($literals as $literal) {
                $raw = $literal['value'];
                if ($raw === '' || str_contains($raw, '\\') || str_contains($raw, '::')) {
                    continue;
                }
                $colon = strpos($raw, ':');
                $namePart = $colon === false ? $raw : substr($raw, 0, $colon);
                $lead = strspn($namePart, " \t");
                $name = trim($namePart);
                if ($name === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', $name) !== 1) {
                    continue;
                }
                if (isset($known[$name])) {
                    continue;
                }
                $out[] = $this->diagnosticAt(
                    $text,
                    $lineStarts,
                    $literal['offset'] + $lead,
                    strlen($name),
                    sprintf('Middleware "%s" is not defined', $name),
                    'laravel.unknown_middleware'
                );
            }
        }
    }

    /**
     * @param list<string> $tables
     */
    private function checkValidation(
        string $masked,
        string $code,
        string $text,
        string $path,
        array $tables,
        array $lineStarts,
        array &$out
    ): void {
        foreach ($this->calls($masked, $code, '/(?:\bvalidate|Validator::make)\s*\(/') as $call) {
            $head = (string) ($call['match'][0][0] ?? '');
            $index = str_contains($head, 'Validator::make') ? 1 : 0;
            $argument = $call['args'][$index] ?? null;
            if ($argument === null || $argument['text'] === '' || $argument['text'][0] !== '[') {
                continue;
            }
            $this->checkRulesArray($masked, $code, $argument['start'], $text, $tables, $lineStarts, $out, 0);
        }

        if (!$this->isFormRequestPath($path)) {
            return;
        }
        if (preg_match_all('/function\s+rules\s*\([^)]*\)[^{;]*\{/', $masked, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
            return;
        }
        foreach ($matches as $match) {
            $openBrace = (int) $match[0][1] + strlen($match[0][0]) - 1;
            $closeBrace = $this->matchingBrace($code, $openBrace);
            $bodyStart = $openBrace + 1;
            $bodyEnd = $closeBrace;
            if ($bodyEnd <= $bodyStart) {
                continue;
            }
            $brackets = [];
            if (preg_match_all('/return\s*\[/', $masked, $returns, PREG_OFFSET_CAPTURE) !== false) {
                foreach ($returns[0] as $return) {
                    $offset = (int) $return[1];
                    if ($offset >= $bodyStart && $offset < $bodyEnd) {
                        $brackets[$offset + strlen($return[0]) - 1] = true;
                    }
                }
            }
            if (preg_match_all('/\$[A-Za-z_][A-Za-z0-9_]*\s*=\s*\[/', $masked, $assignments, PREG_OFFSET_CAPTURE) !== false) {
                foreach ($assignments[0] as $assignment) {
                    $offset = (int) $assignment[1];
                    if ($offset >= $bodyStart && $offset < $bodyEnd) {
                        $brackets[$offset + strlen($assignment[0]) - 1] = true;
                    }
                }
            }
            foreach (array_keys($brackets) as $open) {
                $this->checkRulesArray($masked, $code, $open, $text, $tables, $lineStarts, $out, 0);
            }
        }
    }

    /**
     * @param list<string> $tables
     */
    private function checkRulesArray(
        string $masked,
        string $code,
        int $open,
        string $text,
        array $tables,
        array $lineStarts,
        array &$out,
        int $depth
    ): void {
        if ($depth > 8) {
            return;
        }
        foreach ($this->arrayElements($masked, $code, $open) as $element) {
            $value = $this->splitKeyValue($masked, $code, $element);
            if ($value['text'] === '') {
                continue;
            }
            if ($value['text'][0] === '[') {
                $this->checkRulesArray($masked, $code, $value['start'], $text, $tables, $lineStarts, $out, $depth + 1);
                continue;
            }
            $literal = $this->stringLiteral($value);
            if ($literal === null) {
                continue;
            }
            $this->checkRuleString($literal['value'], $literal['offset'], $text, $tables, $lineStarts, $out);
        }
    }

    /**
     * @param list<string> $tables
     */
    private function checkRuleString(
        string $content,
        int $contentOffset,
        string $text,
        array $tables,
        array $lineStarts,
        array &$out
    ): void {
        $length = strlen($content);
        $position = 0;
        while ($position <= $length) {
            $pipe = strpos($content, '|', $position);
            if ($pipe === false) {
                $pipe = $length;
            }
            $rawToken = substr($content, $position, $pipe - $position);
            $tokenBase = $contentOffset + $position;
            $position = $pipe + 1;

            $lead = strspn($rawToken, " \t");
            $token = trim($rawToken, " \t");
            if ($token === '') {
                continue;
            }
            $colon = strpos($token, ':');
            $nameRaw = $colon === false ? $token : substr($token, 0, $colon);
            $nameLead = strspn($nameRaw, " \t");
            $name = trim($nameRaw, " \t");
            if ($name === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                continue;
            }
            $nameOffset = $tokenBase + $lead + $nameLead;
            if (!isset(self::VALIDATION_RULES[$name])) {
                $out[] = $this->diagnosticAt(
                    $text,
                    $lineStarts,
                    $nameOffset,
                    strlen($name),
                    sprintf('Validation rule "%s" is not defined', $name),
                    'laravel.unknown_validation_rule'
                );
            }
            if (($name !== 'unique' && $name !== 'exists') || $colon === false || $tables === []) {
                continue;
            }
            $params = substr($token, $colon + 1);
            $comma = strpos($params, ',');
            $tableRaw = $comma === false ? $params : substr($params, 0, $comma);
            $tableLead = strspn($tableRaw, " \t");
            $table = trim($tableRaw, " \t");
            if ($table === '' || str_contains($table, '.') || str_contains($table, '$') || str_contains($table, '{') || str_contains($table, '}')) {
                continue;
            }
            if (in_array($table, $tables, true)) {
                continue;
            }
            $tableOffset = $tokenBase + $lead + $colon + 1 + $tableLead;
            $out[] = $this->diagnosticAt(
                $text,
                $lineStarts,
                $tableOffset,
                strlen($table),
                sprintf('Table "%s" does not exist', $table),
                'laravel.unknown_table'
            );
        }
    }

    /**
     * @param list<string> $tables
     */
    private function checkDbTables(string $masked, string $code, string $text, array $tables, array $lineStarts, array &$out): void
    {
        if ($tables === []) {
            return;
        }
        foreach ($this->calls($masked, $code, '/\bDB::table\s*\(/') as $call) {
            $literal = $this->stringLiteral($call['args'][0] ?? null);
            if ($literal === null || $literal['value'] === '') {
                continue;
            }
            $table = $literal['value'];
            if (str_contains($table, '.') || str_contains($table, '$') || str_contains($table, '{') || str_contains($table, '}')) {
                continue;
            }
            if (in_array($table, $tables, true)) {
                continue;
            }
            $out[] = $this->diagnosticAt(
                $text,
                $lineStarts,
                $literal['offset'],
                strlen($table),
                sprintf('Table "%s" does not exist', $table),
                'laravel.unknown_table'
            );
        }
    }

    private function checkFillable(string $masked, string $text, string $path, array $lineStarts, array &$out): void
    {
        $model = $this->symbols->modelByFile($path);
        if ($model === null) {
            return;
        }
        $columns = $model['columns'] ?? null;
        if (!is_array($columns) || $columns === []) {
            return;
        }
        $table = (string) ($model['table'] ?? '?');
        if (preg_match_all('/\$fillable\s*=\s*\[(.*?)\]/s', $masked, $blocks, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
            return;
        }
        foreach ($blocks as $block) {
            $blockText = $block[1][0] ?? '';
            $blockOffset = (int) ($block[1][1] ?? 0);
            if (preg_match_all('/([\'"])([^\'"\r\n]+)\1/', $blockText, $fields, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
                continue;
            }
            foreach ($fields as $field) {
                $value = (string) ($field[2][0] ?? '');
                if ($value === '' || in_array($value, $columns, true)) {
                    continue;
                }
                $out[] = $this->diagnosticAt(
                    $text,
                    $lineStarts,
                    $blockOffset + (int) ($field[2][1] ?? 0),
                    strlen($value),
                    sprintf('Column "%s" does not exist on table "%s"', $value, $table),
                    'laravel.unknown_fillable'
                );
            }
        }
    }

    private function checkRouteActions(string $masked, string $code, string $text, string $path, array $lineStarts, array &$out): void
    {
        if (!$this->isRoutesPath($path)) {
            return;
        }
        $controllers = $this->symbols->controllers();
        if ($controllers === []) {
            return;
        }
        $check = function (string $classToken, int $classOffset, ?string $method, int $methodOffset) use ($controllers, $text, $lineStarts, &$out): void {
            $controller = $this->symbols->controllerFor($classToken);
            if ($controller === null) {
                $out[] = $this->diagnosticAt(
                    $text,
                    $lineStarts,
                    $classOffset,
                    strlen($classToken),
                    sprintf('Controller "%s" not found', $classToken),
                    'laravel.unknown_route_action'
                );

                return;
            }
            if ($method === null || $method === '') {
                return;
            }
            if (!in_array($method, $this->methodNames($controller), true)) {
                $out[] = $this->diagnosticAt(
                    $text,
                    $lineStarts,
                    $methodOffset,
                    strlen($method),
                    sprintf('Method "%s" not found on %s', $method, Symbols::short(ltrim($classToken, '\\'))),
                    'laravel.unknown_route_action'
                );
            }
        };

        $arrayPattern = '/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::class\s*,\s*([\'"])([^\'"\r\n]*)\2/';
        if (preg_match_all($arrayPattern, $masked, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) !== false) {
            foreach ($matches as $match) {
                $class = (string) ($match[1][0] ?? '');
                if ($class === '') {
                    continue;
                }
                $method = (string) ($match[3][0] ?? '');
                $check($class, (int) ($match[1][1] ?? 0), $method, (int) ($match[3][1] ?? 0));
            }
        }

        $stringPattern = '/([\'"])(\\\\?[A-Z][A-Za-z0-9_\\\\]*)@([A-Za-z_][A-Za-z0-9_]*)\1/';
        if (preg_match_all($stringPattern, $masked, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) !== false) {
            foreach ($matches as $match) {
                $class = (string) ($match[2][0] ?? '');
                $method = (string) ($match[3][0] ?? '');
                if ($class === '') {
                    continue;
                }
                $quoteOffset = (int) ($match[1][1] ?? 0);
                $check($class, $quoteOffset + 1, $method, (int) ($match[3][1] ?? 0));
            }
        }
    }

    private function checkN1(string $masked, string $code, string $text, array $lineStarts, array &$out): void
    {
        $assignments = [];
        $count = preg_match_all(
            '/\$([A-Za-z_][A-Za-z0-9_]*)\s*=\s*([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::/',
            $code,
            $matches,
            PREG_OFFSET_CAPTURE | PREG_SET_ORDER
        );
        if ($count === false || $count === 0) {
            return;
        }
        foreach ($matches as $match) {
            $variable = (string) ($match[1][0] ?? '');
            $class = (string) ($match[2][0] ?? '');
            if ($variable === '' || $class === '') {
                continue;
            }
            $model = $this->symbols->modelFor($class);
            if ($model === null) {
                continue;
            }
            $expressionStart = (int) ($match[0][1] ?? 0) + strlen((string) ($match[0][0] ?? ''));
            $statementEnd = $this->statementEnd($code, $expressionStart);
            $expression = substr($masked, $expressionStart, max(0, $statementEnd - $expressionStart));
            if (!$this->isCollectionExpression($expression)) {
                continue;
            }
            $loaded = [];
            foreach ($this->eagerLoadedNames($expression, true) as $name) {
                $loaded[$name] = true;
            }
            $assignments[] = [
                'var' => $variable,
                'class' => $class,
                'offset' => (int) ($match[0][1] ?? 0),
                'end' => $statementEnd,
                'loaded' => $loaded,
            ];
        }
        if ($assignments === []) {
            return;
        }

        $count = preg_match_all(
            '/\bforeach\s*\(\s*\$([A-Za-z_][A-Za-z0-9_]*)\s+as\s+(?:\$([A-Za-z_][A-Za-z0-9_]*)\s*=>\s*)?\$([A-Za-z_][A-Za-z0-9_]*)\s*\)/',
            $code,
            $loops,
            PREG_OFFSET_CAPTURE | PREG_SET_ORDER
        );
        if ($count === false || $count === 0) {
            return;
        }
        $reported = [];
        foreach ($loops as $loop) {
            $sourceVar = (string) ($loop[1][0] ?? '');
            $itemVar = (string) ($loop[3][0] ?? '');
            $loopOffset = (int) ($loop[0][1] ?? 0);
            if ($sourceVar === '' || $itemVar === '') {
                continue;
            }
            $collection = null;
            foreach ($assignments as $assignment) {
                if ($assignment['var'] === $sourceVar && $assignment['offset'] < $loopOffset) {
                    if ($collection === null || $assignment['offset'] > $collection['offset']) {
                        $collection = $assignment;
                    }
                }
            }
            if ($collection === null) {
                continue;
            }
            $model = $this->symbols->modelFor($collection['class']);
            if ($model === null) {
                continue;
            }
            $relations = $this->symbols->relationsFor($collection['class']);
            if ($relations === []) {
                continue;
            }
            $loaded = $collection['loaded'];
            $gap = substr($masked, $collection['end'], max(0, $loopOffset - $collection['end']));
            foreach ($this->eagerLoadedNames($gap, false) as $name) {
                $loaded[$name] = true;
            }

            $afterHeader = (int) ($loop[0][1] ?? 0) + strlen((string) ($loop[0][0] ?? ''));
            $cursor = $afterHeader;
            $length = strlen($code);
            while ($cursor < $length && str_contains(" \t\r\n", $code[$cursor])) {
                $cursor++;
            }
            $bodyStart = $cursor;
            $bodyEnd = $cursor;
            if ($cursor < $length && $code[$cursor] === '{') {
                $bodyEnd = $this->matchingBrace($code, $cursor);
            } elseif ($cursor < $length && $code[$cursor] === ':') {
                $bodyStart = $cursor + 1;
                if (preg_match('/\bendforeach\b/', $code, $endMatch, PREG_OFFSET_CAPTURE, $bodyStart) === 1) {
                    $bodyEnd = (int) $endMatch[0][1];
                } else {
                    $bodyEnd = $length;
                }
            } else {
                $bodyEnd = $this->statementEnd($code, $cursor);
            }
            if ($bodyEnd <= $bodyStart) {
                continue;
            }
            $body = substr($code, $bodyStart, $bodyEnd - $bodyStart);
            $pattern = '/\$' . preg_quote($itemVar, '/') . '\??->([A-Za-z_][A-Za-z0-9_]*)/';
            if (preg_match_all($pattern, $body, $accesses, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
                continue;
            }
            foreach ($accesses as $access) {
                $relation = (string) ($access[1][0] ?? '');
                if ($relation === '' || !isset($relations[$relation]) || isset($loaded[$relation])) {
                    continue;
                }
                $absolute = $bodyStart + (int) ($access[1][1] ?? 0);
                if (($code[$absolute + strlen($relation)] ?? '') === '(') {
                    continue;
                }
                $key = $sourceVar . ':' . $relation;
                if (isset($reported[$key])) {
                    continue;
                }
                $reported[$key] = true;
                $out[] = $this->diagnosticAt(
                    $text,
                    $lineStarts,
                    $absolute,
                    strlen($relation),
                    sprintf(
                        'Possible N+1: relation "%s" accessed in a loop over %s. Eager load it with with(\'%s\').',
                        $relation,
                        Symbols::short($collection['class']),
                        $relation
                    ),
                    'laravel.n1'
                );
            }
        }
    }

    private function isCollectionExpression(string $expression): bool
    {
        if (str_contains($expression, '->first(') || str_contains($expression, '->find(')) {
            return false;
        }
        if (preg_match('/^\s*all\s*\(/', $expression) === 1) {
            return true;
        }

        return str_contains($expression, '->get(')
            || str_contains($expression, '->paginate(')
            || str_contains($expression, '->cursor(');
    }

    /* ----------------------------------------------------------- quick fixes */

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function candidatesFor(string $code, int $lineNo, array $lines, string $path, string $text): array
    {
        switch ($code) {
            case 'laravel.unknown_column':
                return $this->modelColumnsAround($lines, $lineNo);
            case 'laravel.unknown_fillable':
                $model = $this->symbols->modelByFile($path);
                $columns = $model['columns'] ?? [];

                return is_array($columns) ? array_values(array_map('strval', $columns)) : [];
            case 'laravel.unknown_enum_value':
                return $this->enumValuesAround($lines, $lineNo);
            case 'laravel.unknown_ability':
                $candidates = [];
                foreach ($this->symbols->policies() as $policy) {
                    if (is_array($policy)) {
                        foreach ($this->methodNames($policy) as $name) {
                            $candidates[] = $name;
                        }
                    }
                }
                foreach (array_keys($this->symbols->gates()) as $name) {
                    $candidates[] = (string) $name;
                }
                foreach ($this->gateDefines($text) as $name) {
                    $candidates[] = $name;
                }

                return $candidates;
            case 'laravel.unknown_disk':
                $disks = [];
                foreach (array_keys($this->symbols->config()) as $key) {
                    $key = (string) $key;
                    if (str_starts_with($key, 'filesystems.disks.')) {
                        $suffix = substr($key, strlen('filesystems.disks.'));
                        $disks[] = explode('.', $suffix, 2)[0];
                    }
                }

                return $disks;
            case 'laravel.unknown_view':
                return array_map('strval', array_keys($this->symbols->views()));
            case 'laravel.unknown_config':
                return array_map('strval', array_keys($this->symbols->config()));
            case 'laravel.unknown_route':
                return array_map('strval', array_keys($this->symbols->routes()));
            case 'laravel.unknown_translation':
                return array_map('strval', array_keys($this->symbols->translations()));
            case 'laravel.unknown_middleware':
                $candidates = [];
                foreach (array_keys($this->symbols->middlewareAliases()) as $name) {
                    $candidates[] = (string) $name;
                }
                foreach (array_keys($this->symbols->middlewareGroups()) as $name) {
                    $candidates[] = (string) $name;
                }

                return $candidates;
            case 'laravel.unknown_validation_rule':
                return array_map('strval', array_keys(self::VALIDATION_RULES));
            case 'laravel.unknown_table':
                return array_map('strval', $this->symbols->tables());
            default:
                return [];
        }
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function modelColumnsAround(array $lines, int $lineNo): array
    {
        for ($i = $lineNo; $i >= max(0, $lineNo - 6); $i--) {
            $line = $lines[$i] ?? '';
            if (preg_match_all('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::/', $line, $matches) === false) {
                continue;
            }
            foreach ($matches[1] as $class) {
                $model = $this->symbols->modelFor((string) $class);
                if ($model !== null) {
                    $columns = $model['columns'] ?? [];

                    return is_array($columns) ? array_values(array_map('strval', $columns)) : [];
                }
            }
        }

        return [];
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function enumValuesAround(array $lines, int $lineNo): array
    {
        $start = max(0, $lineNo - 6);
        $window = implode("\n", array_slice($lines, $start, $lineNo - $start + 1));
        $pattern = '/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::where\s*\(\s*([\'"])([^\'"\r\n]*)\2/';
        if (preg_match_all($pattern, $window, $matches, PREG_SET_ORDER) === false) {
            return [];
        }
        $values = [];
        foreach ($matches as $match) {
            $model = $this->symbols->modelFor((string) ($match[1] ?? ''));
            if ($model === null) {
                continue;
            }
            $enum = $this->enumForColumn($model, (string) ($match[3] ?? ''));
            if ($enum !== null && $enum['values'] !== []) {
                $values = $enum['values'];
            }
        }

        return $values;
    }

    /**
     * @param list<string> $candidates
     */
    private function nearest(string $value, array $candidates): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $best = null;
        $bestDistance = PHP_INT_MAX;
        $limit = max(2, (int) floor(strlen($value) / 3));
        foreach ($candidates as $candidate) {
            $candidate = (string) $candidate;
            if ($candidate === '' || $candidate === $value) {
                continue;
            }
            if (strlen($value) > 255 || strlen($candidate) > 255) {
                continue;
            }
            $distance = levenshtein($value, $candidate);
            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $best = $candidate;
            }
        }

        return ($best !== null && $bestDistance <= $limit) ? $best : null;
    }
}
