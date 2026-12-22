<?php

declare(strict_types=1);

namespace LaravelLsp;

final class Blade
{
    private const MAX_ITEMS = 200;

    /** @var array<string, string> */
    private const DIRECTIVES = [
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
        'use' => 'Import a class in a view', 'inject' => 'Inject a service into the view',
        'hasSection' => 'Check whether a section is defined',
        'sectionMissing' => 'Check whether a section is missing',
        'endhasSection' => 'End hasSection block', 'each' => 'Render a view for each item',
        'prepend' => 'Prepend to a stack', 'endprepend' => 'End prepend',
        'verbatim' => 'Skip Blade compilation', 'endverbatim' => 'End verbatim block',
        'continue' => 'Continue a loop', 'isset' => 'Check whether a variable is set',
        'endisset' => 'End isset block', 'endenv' => 'End environment check',
        'canany' => 'Authorize any of the abilities', 'elsecan' => 'Else branch for @can',
        'elsecanany' => 'Else branch for @canany', 'elsecannot' => 'Else branch for @cannot',
        'elseauth' => 'Else branch for @auth', 'elseguest' => 'Else branch for @guest',
        'endauth' => 'End auth block', 'endguest' => 'End guest block',
        'readonly' => 'readonly attribute', 'required' => 'required attribute',
        'includeWhen' => 'Include a view when a condition is true',
        'includeUnless' => 'Include a view unless a condition is true',
        'includeFirst' => 'Include the first existing view',
        'componentFirst' => 'Render the first existing component',
        'pushIf' => 'Push to a stack when a condition is true',
        'endpushIf' => 'End conditional push', 'fragment' => 'Start a fragment',
        'endfragment' => 'End a fragment', 'dd' => 'Dump and die', 'dump' => 'Dump a value',
        'choice' => 'Translate a pluralized string', 'endcan' => 'End authorization block',
        'endcannot' => 'End inverse authorization block', 'endcanany' => 'End canany block',
        'endempty' => 'End empty block', 'stop' => 'Stop and render the section',
        'show' => 'Render the section and end it', 'parent' => 'Render the parent section content',
        'append' => 'Append to a section', 'overwrite' => 'Overwrite a section',
    ];

    /** @var array<string, string> */
    private const COLLECTION_METHODS = [
        'first' => 'First item', 'last' => 'Last item', 'map' => 'Transform each item',
        'filter' => 'Keep matching items', 'each' => 'Run a callback per item',
        'pluck' => 'Values of one key', 'count' => 'Number of items',
        'isEmpty' => 'Whether it is empty', 'toArray' => 'As a PHP array',
        'sortBy' => 'Sort by a key', 'groupBy' => 'Group by a key',
        'take' => 'Take the first N', 'skip' => 'Skip the first N', 'values' => 'Reindex',
        'sum' => 'Sum of values', 'avg' => 'Average', 'contains' => 'Whether it contains a value',
        'where' => 'Filter by key', 'unique' => 'Remove duplicates',
        'merge' => 'Merge another collection', 'reverse' => 'Reverse the order',
        'slice' => 'A slice', 'push' => 'Append an item',
    ];

    /** @var list<string> */
    private const MANY_RELATIONS = ['HasMany', 'BelongsToMany', 'MorphMany', 'MorphToMany', 'HasManyThrough'];

    /** @var array<string, string> open => close */
    private const PAIRED_OPEN = [
        'foreach' => 'endforeach', 'forelse' => 'endforelse', 'for' => 'endfor',
        'while' => 'endwhile', 'if' => 'endif', 'unless' => 'endunless',
        'auth' => 'endauth', 'guest' => 'endguest', 'can' => 'endcan',
        'cannot' => 'endcannot', 'isset' => 'endisset', 'switch' => 'endswitch',
        'php' => 'endphp',
    ];

    public function __construct(
        private Symbols $symbols,
        private ?string $project = null,
        private ?Eloquent $eloquent = null
    ) {
    }

    /**
     * @param array<array-key, mixed> $documentVariables
     * @return list<array<string, mixed>>|null
     */
    public function complete(string $text, int $line, int $character, string $path, array $documentVariables = []): ?array
    {
        $lines = preg_split('/\R/', $text) ?: [];
        $lineText = $lines[$line] ?? '';
        $char = max(0, min($character, strlen($lineText)));
        $before = substr($lineText, 0, $char);

        if (preg_match('/@(includeWhen|includeUnless|includeFirst|componentFirst|includeIf|include|extends|component|each|livewire)\s*\(\s*\[?\s*([\'"])([^\'"]*)$/i', $before, $match)) {
            $items = $this->viewCompletionItems($match[3], strtolower($match[1]), $line, $character);
            return $items !== [] ? $items : null;
        }

        if (preg_match('/<\/?(x-[A-Za-z0-9_.:-]*)$/', $before, $match)) {
            $items = $this->componentCompletionItems($match[1], $line, $character);
            return $items !== [] ? $items : null;
        }

        $offset = $this->offsetAt($text, $line, $character);
        $tag = $this->openComponentTagBefore($text, $offset);
        if ($tag !== null) {
            $component = $this->symbols->componentFor($tag['name']);
            $token = $tag['token'];
            if ($component === null || ($token !== '' && ($token[0] === ':' || $token[0] === '@'))) {
                return null;
            }
            $items = $this->propCompletionItems($component, $token, $line, $character);
            return $items !== [] ? $items : null;
        }

        $memberCtx = $this->parseMemberContext($before);
        if ($memberCtx !== null) {
            return $this->memberCompletion($text, $line, $character, $path, $memberCtx, $documentVariables);
        }

        if (preg_match('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Za-z0-9_]*)$/', $before, $match)) {
            $enum = $this->enumInfo($match[1]);
            if ($enum !== null) {
                $items = $this->enumCompletionItems($enum, $match[2], $line, $character);
                return $items !== [] ? $items : null;
            }
        }

        if (preg_match('/(?<![A-Za-z0-9_$])\$([A-Za-z0-9_]*)$/', $before, $match)) {
            $vars = $this->variables($text, $path);
            $vars = $this->mergeDocumentVariables($vars, $documentVariables);
            $items = $this->variableCompletionItems($vars, $match[1], $line, $character);
            return $items !== [] ? $items : null;
        }

        if (!$this->insideQuote($before) && preg_match('/(?<![A-Za-z0-9_@])@([A-Za-z_][A-Za-z0-9_]*)?$/', $before, $match)) {
            $items = $this->directiveCompletionItems($match[1] ?? '', $line, $character);
            return $items !== [] ? $items : null;
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function directiveCompletionItems(string $prefix, int $line, int $character): array
    {
        $lower = strtolower($prefix);
        $start = max(0, $character - strlen($prefix) - 1);
        $map = self::DIRECTIVES;
        foreach ($this->symbols->customDirectives() as $name => $entry) {
            $name = (string) $name;
            if (!isset($map[$name])) {
                $doc = 'Custom Blade directive';
                if (is_array($entry) && !empty($entry['file'])) {
                    $doc .= ' · ' . basename((string) $entry['file']);
                    if (!empty($entry['line'])) {
                        $doc .= ':' . (int) $entry['line'];
                    }
                }
                $map[$name] = $doc;
            }
        }
        $items = [];
        foreach ($map as $name => $doc) {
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
                'sortText' => (strtolower($name) === $lower ? '0-' : '1-') . strtolower($name),
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function viewCompletionItems(string $prefix, string $directive, int $line, int $character): array
    {
        $views = $this->symbols->views();
        $entries = [];
        foreach ($views as $name => $path) {
            $entries[(string) $name] = (string) $path;
        }
        if (in_array($directive, ['component', 'componentfirst'], true)) {
            foreach ($this->symbols->components() as $name => $component) {
                $name = (string) $name;
                if (isset($entries[$name])) {
                    continue;
                }
                $detail = is_array($component)
                    ? (string) (($component['view'] ?? null) ?: ($component['class'] ?? null) ?: 'component')
                    : 'component';
                $entries[$name] = $detail;
            }
        }
        $lower = strtolower($prefix);
        $start = max(0, $character - strlen($prefix));
        $items = [];
        foreach ($entries as $name => $detail) {
            if ($lower !== '' && !str_starts_with(strtolower($name), $lower)) {
                continue;
            }
            $items[] = [
                'label' => $name,
                'kind' => 9,
                'detail' => $detail,
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => $name,
                ],
                'sortText' => (strtolower($name) === $lower ? '0-' : '1-') . strtolower($name),
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function componentCompletionItems(string $prefix, int $line, int $character): array
    {
        $lower = strtolower($prefix);
        $start = max(0, $character - strlen($prefix));
        $items = [];
        foreach ($this->symbols->components() as $name => $component) {
            $label = 'x-' . (string) $name;
            if ($lower !== '' && !str_starts_with(strtolower($label), $lower)) {
                continue;
            }
            $detail = 'Component';
            if (is_array($component)) {
                if (($component['type'] ?? '') === 'class' || !empty($component['class'])) {
                    $detail = (string) ($component['class'] ?? 'class component');
                } elseif (!empty($component['view'])) {
                    $detail = (string) $component['view'];
                }
            }
            $items[] = [
                'label' => $label,
                'kind' => 7,
                'detail' => $detail,
                'documentation' => ['kind' => 'markdown', 'value' => "**`<{$label}>`**\n\n{$detail}"],
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => $label,
                ],
                'sortText' => (strtolower($label) === $lower ? '0-' : '1-') . strtolower($label),
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @param array<string, mixed> $component
     * @return list<string>
     */
    private function componentProps(array $component): array
    {
        $props = $component['props'] ?? [];
        if (!is_array($props)) {
            return [];
        }
        $names = [];
        foreach ($props as $key => $value) {
            if (is_int($key)) {
                if (is_string($value) && $value !== '') {
                    $names[] = $value;
                } elseif (is_array($value) && isset($value['name'])) {
                    $names[] = (string) $value['name'];
                }
            } elseif (is_string($key) && $key !== '') {
                $names[] = $key;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param array<string, mixed> $component
     * @return list<array<string, mixed>>
     */
    private function propCompletionItems(array $component, string $prefix, int $line, int $character): array
    {
        $lower = strtolower($prefix);
        $start = max(0, $character - strlen($prefix));
        $items = [];
        foreach ($this->componentProps($component) as $prop) {
            if ($lower !== '' && !str_starts_with(strtolower($prop), $lower)) {
                continue;
            }
            $items[] = [
                'label' => $prop,
                'kind' => 10,
                'detail' => 'Component prop',
                'documentation' => ['kind' => 'markdown', 'value' => "Component prop `{$prop}`"],
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => $prop,
                ],
                'sortText' => (strtolower($prop) === $lower ? '0-' : '1-') . strtolower($prop),
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @param array<string, array{type: ?string, doc: string}> $vars
     * @return list<array<string, mixed>>
     */
    private function variableCompletionItems(array $vars, string $prefix, int $line, int $character): array
    {
        $lower = strtolower($prefix);
        $start = max(0, $character - strlen($prefix) - 1);
        $items = [];
        foreach ($vars as $name => $info) {
            $name = (string) $name;
            if ($lower !== '' && !str_starts_with(strtolower($name), $lower)) {
                continue;
            }
            $type = $info['type'] ?? null;
            $doc = (string) ($info['doc'] ?? '');
            $detail = ($type !== null && $type !== '') ? $type : ($doc !== '' ? $doc : 'variable');
            $markdown = "**\${$name}**";
            if ($type !== null && $type !== '') {
                $markdown .= "\n\nType: `{$type}`";
            }
            if ($doc !== '') {
                $markdown .= "\n\n{$doc}";
            }
            $items[] = [
                'label' => '$' . $name,
                'kind' => 6,
                'detail' => $detail,
                'documentation' => ['kind' => 'markdown', 'value' => $markdown],
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $line, 'character' => $start],
                        'end' => ['line' => $line, 'character' => $character],
                    ],
                    'newText' => '$' . $name,
                ],
                'sortText' => (strtolower($name) === $lower ? '0-' : '1-') . strtolower($name),
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @return array<string, array{type: ?string, doc: string}>
     */
    public function variables(string $text, string $path): array
    {
        $vars = $this->baseVariables($path);

        foreach ($this->arrayDirectiveKeys($text, 'props') as $name) {
            if (!isset($vars[$name])) {
                $vars[$name] = ['type' => null, 'doc' => 'Component prop'];
            }
        }
        foreach ($this->arrayDirectiveKeys($text, 'aware') as $name) {
            if (!isset($vars[$name])) {
                $vars[$name] = ['type' => null, 'doc' => 'Aware component data'];
            }
        }

        foreach ($this->loopVariables($text, $vars) as $entry) {
            if ($entry['key'] !== null) {
                $vars[$entry['key']] = ['type' => null, 'doc' => 'Loop key'];
            }
            $vars[$entry['item']] = ['type' => $entry['type'], 'doc' => 'Loop item'];
        }

        foreach ($this->phpAssignments($text) as $name) {
            if (!isset($vars[$name])) {
                $vars[$name] = ['type' => null, 'doc' => 'Assigned in @php block'];
            }
        }

        return $vars;
    }

    /**
     * @return array<string, array{type: ?string, doc: string}>
     */
    private function baseVariables(string $path): array
    {
        $vars = [
            'loop' => ['type' => null, 'doc' => 'The @foreach loop variable'],
            'errors' => ['type' => 'Illuminate\\Support\\ViewErrorBag', 'doc' => 'Validation error bag'],
            'message' => ['type' => 'string|null', 'doc' => 'Session status message'],
            'component' => ['type' => null, 'doc' => 'Current component data'],
            'slot' => ['type' => 'Illuminate\\Support\\HtmlString', 'doc' => 'Component slot'],
            'attributes' => ['type' => 'Illuminate\\View\\ComponentAttributeBag', 'doc' => 'Component attributes'],
            '__env' => ['type' => 'Illuminate\\View\\Factory', 'doc' => 'The view environment'],
        ];

        $view = $this->symbols->viewNameForFile($path) ?? $this->deriveViewName($path);
        if ($view !== null) {
            foreach ($this->symbols->viewData()[$view] ?? [] as $name) {
                $name = (string) $name;
                if ($name !== '' && !isset($vars[$name])) {
                    $vars[$name] = ['type' => null, 'doc' => 'Passed by the controller'];
                }
            }
            foreach ($this->symbols->viewDataTypes()[$view] ?? [] as $name => $info) {
                $name = (string) $name;
                if ($name === '') {
                    continue;
                }
                $type = null;
                $doc = 'Passed by the controller';
                if (is_array($info)) {
                    if (isset($info['type']) && is_string($info['type']) && trim($info['type']) !== '') {
                        $type = ltrim(trim($info['type']), '\\');
                    }
                    if (!empty($info['file'])) {
                        $doc = 'Passed from ' . basename((string) $info['file'])
                            . (!empty($info['line']) ? ':' . (int) $info['line'] : '');
                    }
                } elseif (is_string($info) && trim($info) !== '') {
                    $type = ltrim(trim($info), '\\');
                }
                $vars[$name] = ['type' => $type, 'doc' => $doc];
            }
        }

        return $vars;
    }

    private function deriveViewName(string $path): ?string
    {
        $normalized = str_replace('\\', '/', $path);
        if (preg_match('#(?:^|/)resources/views/(.+)\.blade\.php$#', $normalized, $match)) {
            return str_replace('/', '.', $match[1]);
        }
        if (preg_match('#(?:^|/)resources/views/(.+)\.php$#', $normalized, $match)) {
            return str_replace('/', '.', $match[1]);
        }

        return null;
    }

    /**
     * @param array<string, array{type: ?string, doc: string}> $vars
     * @param array<array-key, mixed> $documentVariables
     * @return array<string, array{type: ?string, doc: string}>
     */
    private function mergeDocumentVariables(array $vars, array $documentVariables): array
    {
        foreach ($documentVariables as $key => $value) {
            $name = null;
            $type = null;
            $doc = 'Document variable';
            if (is_int($key)) {
                if (is_string($value)) {
                    $name = $value;
                } elseif (is_array($value)) {
                    $name = isset($value['name']) ? (string) $value['name'] : null;
                    $type = isset($value['type']) && is_string($value['type']) ? ltrim($value['type'], '\\') : null;
                    $doc = isset($value['doc']) && is_string($value['doc']) ? $value['doc'] : $doc;
                }
            } elseif (is_string($key)) {
                $name = $key;
                if (is_string($value)) {
                    $type = ltrim($value, '\\');
                } elseif (is_array($value)) {
                    $type = isset($value['type']) && is_string($value['type']) ? ltrim($value['type'], '\\') : null;
                    $doc = isset($value['doc']) && is_string($value['doc']) ? $value['doc'] : $doc;
                }
            }
            if ($name === null) {
                continue;
            }
            $name = ltrim($name, '$');
            if ($name === '') {
                continue;
            }
            $vars[$name] = ['type' => $type, 'doc' => $doc];
        }

        return $vars;
    }

    /**
     * Keys of `@props([...])` / `@aware([...])`.
     *
     * @return list<string>
     */
    private function arrayDirectiveKeys(string $text, string $directive): array
    {
        $keys = [];
        if (!preg_match_all('/@' . preg_quote($directive, '/') . '\s*\(\s*\[(.*?)]\s*\)/s', $text, $matches)) {
            return [];
        }
        foreach ($matches[1] as $list) {
            $parts = $this->splitTopLevel($list, ',');
            foreach ($parts as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }
                $arrow = strpos($part, '=>');
                $left = $arrow === false ? $part : trim(substr($part, 0, $arrow));
                $left = trim($left, " \t\n\r\0\x0B'\"");
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $left)) {
                    $keys[] = $left;
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return list<string>
     */
    private function splitTopLevel(string $value, string $separator): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $quote = null;
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $ch = $value[$i];
            if ($quote !== null) {
                $current .= $ch;
                if ($ch === '\\' && $i + 1 < $length) {
                    $current .= $value[++$i];
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $quote = $ch;
                $current .= $ch;
                continue;
            }
            if ($ch === '[' || $ch === '(') {
                $depth++;
            } elseif (($ch === ']' || $ch === ')') && $depth > 0) {
                $depth--;
            }
            if ($ch === $separator && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $parts[] = $current;

        return $parts;
    }

    /**
     * @param array<string, array{type: ?string, doc: string}> $baseVars
     * @return list<array{key: ?string, item: string, type: ?string}>
     */
    private function loopVariables(string $text, array $baseVars = []): array
    {
        $result = [];
        $vars = $baseVars;
        $length = strlen($text);
        $offset = 0;
        while ($offset < $length) {
            if (!preg_match('/@(foreach|forelse)\b/i', $text, $match, PREG_OFFSET_CAPTURE, $offset)) {
                break;
            }
            $dirStart = (int) $match[0][1];
            $afterDir = $dirStart + strlen($match[0][0]);
            $parenPos = $afterDir;
            while ($parenPos < $length && ctype_space($text[$parenPos])) {
                $parenPos++;
            }
            if ($parenPos >= $length || $text[$parenPos] !== '(') {
                $offset = $afterDir;
                continue;
            }
            $close = $this->matchingParen($text, $parenPos);
            if ($close === null) {
                $offset = $afterDir;
                continue;
            }
            $inner = substr($text, $parenPos + 1, $close - $parenPos - 1);
            $offset = $close + 1;
            if (!preg_match('/^(.*?)\s+as\s+(.+)$/is', $inner, $parts)) {
                continue;
            }
            $source = trim($parts[1]);
            $target = trim($parts[2]);
            $keyName = null;
            $itemName = null;
            if (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)\s*=>\s*\$([A-Za-z_][A-Za-z0-9_]*)$/', $target, $tm)) {
                $keyName = $tm[1];
                $itemName = $tm[2];
            } elseif (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)$/', $target, $tm)) {
                $itemName = $tm[1];
            }
            if ($itemName === null) {
                continue;
            }
            $type = $this->loopItemType($source, $vars);
            $result[] = ['key' => $keyName, 'item' => $itemName, 'type' => $type];
            if ($keyName !== null) {
                $vars[$keyName] = ['type' => null, 'doc' => 'Loop key'];
            }
            $vars[$itemName] = ['type' => $type, 'doc' => 'Loop item'];
        }

        return $result;
    }

    private function matchingParen(string $text, int $openPos): ?int
    {
        $length = strlen($text);
        $depth = 0;
        $quote = null;
        for ($i = $openPos; $i < $length; $i++) {
            $ch = $text[$i];
            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, array{type: ?string, doc: string}> $vars
     */
    private function loopItemType(string $source, array $vars): ?string
    {
        $source = trim($source);
        if ($source === '') {
            return null;
        }
        if (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)$/', $source, $m)) {
            return $this->elementType($vars[$m[1]]['type'] ?? null);
        }
        if (preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::(?:all|get|query|where|orderBy|latest|with)\(/', $source, $m)) {
            $model = $this->symbols->modelFor($m[1]);
            if ($model !== null) {
                return $this->canonicalModelClass($m[1]) ?? ltrim($m[1], '\\');
            }
        }
        if (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)->([A-Za-z_][A-Za-z0-9_]*)$/', $source, $m)) {
            $type = $vars[$m[1]]['type'] ?? null;
            $model = $type !== null ? $this->symbols->modelFor($type) : null;
            if ($model !== null) {
                $relation = $model['relations'][$m[2]] ?? null;
                if (is_array($relation)) {
                    $related = $relation['related'] ?? null;
                    if (is_string($related) && $related !== '') {
                        return $this->canonicalModelClass($related) ?? ltrim($related, '\\');
                    }
                }
            }
        }

        return null;
    }

    private function elementType(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        $type = trim($type);
        if ($type === '') {
            return null;
        }
        if (str_ends_with($type, '[]')) {
            return ltrim(substr($type, 0, -2), '\\');
        }
        if (preg_match('/^(?:array|list|iterable)<(?:[^,<>]+,)?\s*([^<>]+)>$/', $type, $m)) {
            return ltrim(trim($m[1]), '\\');
        }
        if (preg_match('/Collection<([^<>]+)>$/', $type, $m)) {
            return ltrim(trim($m[1]), '\\');
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function phpAssignments(string $text): array
    {
        $names = [];
        $blocks = [];
        if (preg_match_all('/@php(?!\s*\()(.*?)@endphp/s', $text, $matches)) {
            foreach ($matches[1] as $block) {
                $blocks[] = $block;
            }
        }
        if (preg_match_all('/@php\s*\(([^)]*)\)/s', $text, $matches)) {
            foreach ($matches[1] as $block) {
                $blocks[] = $block;
            }
        }
        foreach ($blocks as $block) {
            if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)\s*=(?!=|>)/', $block, $assign)) {
                foreach ($assign[1] as $name) {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function insideQuote(string $before): bool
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
                }
                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $quote = $ch;
            }
        }

        return $quote !== null;
    }

    private function offsetAt(string $text, int $line, int $character): int
    {
        $lines = preg_split('/\R/', $text, -1, PREG_SPLIT_OFFSET_CAPTURE);
        if (!is_array($lines)) {
            return 0;
        }
        if (!isset($lines[$line]) || !is_array($lines[$line])) {
            return strlen($text);
        }
        $lineText = (string) $lines[$line][0];
        $lineOffset = (int) $lines[$line][1];

        return $lineOffset + max(0, min($character, strlen($lineText)));
    }

    /**
     * @return array{name: string, token: string}|null
     */
    private function openComponentTagBefore(string $text, int $offset): ?array
    {
        $before = substr($text, 0, $offset);
        $lt = strrpos($before, '<');
        if ($lt === false) {
            return null;
        }
        $fragment = substr($before, $lt);
        if (str_contains($fragment, '>')) {
            return null;
        }
        if (!preg_match('/^<x-([A-Za-z0-9_.:-]+)(.*)$/s', $fragment, $match)) {
            return null;
        }
        $afterName = $match[2];
        if ($afterName === '' || !preg_match('/^\s+/', $afterName)) {
            return null;
        }
        if ($this->insideQuote($afterName)) {
            return null;
        }
        if (!preg_match('/(?:^|\s)([A-Za-z0-9_:@.-]*)$/', $afterName, $tokenMatch)) {
            return null;
        }
        $token = $tokenMatch[1];
        if ($token === '' && !preg_match('/\s$/', $afterName)) {
            return null;
        }

        return ['name' => $match[1], 'token' => $token];
    }

    /**
     * @return array{var: string, segments: list<array{name: string, called: bool}>, prefix: string}|null
     */
    private function parseMemberContext(string $before): ?array
    {
        $normalized = str_replace('?->', '->', $before);
        if (!preg_match('/\$([A-Za-z_][A-Za-z0-9_]*)((?:\s*->\s*[A-Za-z_][A-Za-z0-9_]*(?:\s*\([^()]*\))?)*)\s*->\s*([A-Za-z_][A-Za-z0-9_]*)?$/', $normalized, $match)) {
            return null;
        }
        $segments = [];
        if ($match[2] !== '') {
            if (preg_match_all('/->\s*([A-Za-z_][A-Za-z0-9_]*)\s*(\([^()]*\))?/', $match[2], $sm, PREG_SET_ORDER)) {
                foreach ($sm as $seg) {
                    $segments[] = ['name' => $seg[1], 'called' => isset($seg[2]) && $seg[2] !== ''];
                }
            }
        }

        return ['var' => $match[1], 'segments' => $segments, 'prefix' => $match[3] ?? ''];
    }

    /**
     * @param array{var: string, segments: list<array{name: string, called: bool}>, prefix: string} $ctx
     * @param array<array-key, mixed> $documentVariables
     * @return list<array<string, mixed>>|null
     */
    private function memberCompletion(string $text, int $line, int $character, string $path, array $ctx, array $documentVariables): ?array
    {
        $vars = $this->mergeDocumentVariables($this->variables($text, $path), $documentVariables);
        $state = $this->stateFromType($vars[$ctx['var']]['type'] ?? null);
        foreach ($ctx['segments'] as $segment) {
            $state = $this->advanceState($state, $segment['name'], $segment['called']);
            if ($state['kind'] === 'unknown') {
                break;
            }
        }
        $prefix = $ctx['prefix'];
        $ownKnown = $this->stateIsKnown($state);

        $eloquent = $this->eloquentChain($text, $line, $character, $path);
        if ($eloquent !== null && isset($eloquent['state']) && is_array($eloquent['state'])) {
            $chainState = $this->normalizeState(
                (string) ($eloquent['state']['kind'] ?? 'unknown'),
                (string) ($eloquent['state']['class'] ?? '')
            );
            if ($this->stateIsKnown($chainState)) {
                $state = $chainState;
                $prefix = isset($eloquent['prefix']) && is_string($eloquent['prefix']) ? $eloquent['prefix'] : $prefix;
                $ownKnown = true;
            }
        }
        if (!$ownKnown) {
            return null;
        }
        $items = $this->memberItems($state, $prefix, $line, $character);

        return $items !== [] ? $items : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function eloquentChain(string $text, int $line, int $character, string $path): ?array
    {
        if ($this->eloquent === null || !class_exists(Eloquent::class)) {
            return null;
        }
        try {
            $result = $this->eloquent->chainAt($text, $line, $character, $path);
        } catch (\Throwable) {
            return null;
        }

        return is_array($result) ? $result : null;
    }

    /**
     * @param array<array-key, mixed> $map
     */
    private function canonicalClass(string $class, array $map): ?string
    {
        $class = ltrim(trim($class), '\\');
        if ($class === '') {
            return null;
        }
        if (isset($map[$class])) {
            return $class;
        }
        foreach (array_keys($map) as $key) {
            $key = (string) $key;
            if (Symbols::short($key) === $class || Symbols::short($class) === $key) {
                return $key;
            }
        }

        return null;
    }

    private function canonicalModelClass(string $class): ?string
    {
        $class = ltrim(trim($class), '\\');
        if ($class === '' || $this->symbols->modelFor($class) === null) {
            return null;
        }

        return $class;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function enumInfo(string $class): ?array
    {
        $canonical = $this->canonicalClass($class, $this->symbols->enums());
        if ($canonical === null) {
            return null;
        }
        $enums = $this->symbols->enums();
        $entry = $enums[$canonical] ?? [];
        if (!is_array($entry)) {
            $entry = [];
        }
        $entry['class'] = $canonical;
        $entry['cases'] = is_array($entry['cases'] ?? null) ? $entry['cases'] : [];

        return $entry;
    }

    /**
     * @return array{kind: string, class: string, cases?: array<array-key, mixed>}
     */
    private function stateFromType(?string $type): array
    {
        if ($type === null) {
            return ['kind' => 'unknown', 'class' => ''];
        }
        $type = trim($type);
        if ($type === '' || $type === 'mixed' || $type === 'void') {
            return ['kind' => 'unknown', 'class' => ''];
        }
        $type = ltrim($type, '?');
        if (str_contains($type, '|')) {
            $chosen = null;
            foreach (explode('|', $type) as $part) {
                $part = trim($part);
                if ($part !== '' && $part !== 'null' && $part !== 'false') {
                    $chosen = $part;
                    break;
                }
            }
            if ($chosen === null) {
                return ['kind' => 'unknown', 'class' => ''];
            }
            $type = $chosen;
        }
        $element = $this->elementType($type);
        if ($element !== null) {
            return ['kind' => 'collection', 'class' => ltrim($element, '\\')];
        }
        $type = ltrim($type, '\\');
        $lower = strtolower($type);
        if (in_array($lower, ['string', 'int', 'integer', 'float', 'double', 'bool', 'boolean', 'array', 'object', 'callable', 'iterable', 'resource', 'null', 'true', 'false'], true)) {
            return ['kind' => 'unknown', 'class' => ''];
        }
        if ($this->symbols->modelFor($type) !== null) {
            return ['kind' => 'model', 'class' => $type];
        }
        $enum = $this->enumInfo($type);
        if ($enum !== null) {
            return ['kind' => 'enum', 'class' => (string) $enum['class'], 'cases' => $enum['cases']];
        }
        $class = preg_replace('/<.*>$/', '', $type) ?? $type;
        $class = ltrim(trim($class), '\\');
        if ($class === '') {
            return ['kind' => 'unknown', 'class' => ''];
        }

        return ['kind' => 'class', 'class' => $class];
    }

    /**
     * @param array{kind: string, class: string} $state
     */
    private function stateIsKnown(array $state): bool
    {
        if ($state['kind'] === 'collection') {
            return true;
        }
        if ($state['class'] === '') {
            return false;
        }

        return in_array($state['kind'], ['model', 'enum', 'class', 'builder', 'request'], true);
    }

    /**
     * @return array{kind: string, class: string}
     */
    private function normalizeState(string $kind, string $class): array
    {
        $class = ltrim(trim($class), '\\');
        if ($kind === 'collection') {
            return ['kind' => 'collection', 'class' => $class];
        }
        if ($class === '') {
            return ['kind' => 'unknown', 'class' => ''];
        }
        if ($kind === 'enum' || $this->enumInfo($class) !== null) {
            return ['kind' => 'enum', 'class' => $class];
        }
        if ($kind === 'model' || $kind === 'builder' || $this->symbols->modelFor($class) !== null) {
            return ['kind' => 'model', 'class' => $class];
        }
        if (in_array($kind, ['unknown', 'scalar'], true)) {
            return ['kind' => 'unknown', 'class' => ''];
        }

        return ['kind' => 'class', 'class' => $class];
    }

    /**
     * @param array{kind: string, class: string, cases?: array<array-key, mixed>} $state
     * @return array{kind: string, class: string, cases?: array<array-key, mixed>}
     */
    private function advanceState(array $state, string $name, bool $called): array
    {
        $unknown = ['kind' => 'unknown', 'class' => ''];
        $kind = $state['kind'];
        $class = $state['class'];
        if ($kind === 'collection') {
            if (!$called) {
                return $unknown;
            }
            $single = ['first', 'last', 'pop', 'shift', 'find', 'findOrFail', 'firstOrFail', 'sole'];
            if (in_array($name, $single, true)) {
                if ($class === '') {
                    return $unknown;
                }
                return $this->stateFromType($class);
            }
            if (in_array($name, ['pluck', 'map', 'filter', 'sortBy', 'groupBy', 'take', 'skip', 'values', 'unique', 'merge', 'reverse', 'slice', 'push', 'where'], true)) {
                return ['kind' => 'collection', 'class' => $name === 'pluck' || $name === 'map' ? '' : $class];
            }
            return $unknown;
        }
        if ($kind === 'enum') {
            return $unknown;
        }
        if ($kind !== 'model' && $kind !== 'builder' && $kind !== 'class' && $kind !== 'request') {
            return $unknown;
        }
        $model = $this->symbols->modelFor($class);
        if ($model !== null) {
            $relation = $model['relations'][$name] ?? null;
            if (is_array($relation)) {
                $related = $relation['related'] ?? null;
                if (!is_string($related) || trim($related) === '') {
                    return $unknown;
                }
                $related = ltrim(trim($related), '\\');
                $type = (string) ($relation['type'] ?? '');
                if (in_array($type, self::MANY_RELATIONS, true)) {
                    return ['kind' => 'collection', 'class' => $related];
                }
                return $this->stateFromType($related);
            }
            $enumCast = $model['enumCasts'][$name] ?? null;
            if (is_array($enumCast) && !empty($enumCast['class'])) {
                return [
                    'kind' => 'enum',
                    'class' => ltrim((string) $enumCast['class'], '\\'),
                    'cases' => is_array($enumCast['cases'] ?? null) ? $enumCast['cases'] : [],
                ];
            }
            if (is_string($enumCast) && $enumCast !== '') {
                return $this->stateFromType($enumCast);
            }
            $cast = $model['casts'][$name] ?? null;
            if (is_string($cast) && $cast !== '') {
                $castState = $this->stateFromType($cast);
                if ($castState['kind'] !== 'unknown') {
                    return $castState;
                }
            }
            $accessor = $model['accessors'][$name] ?? null;
            if (is_array($accessor)) {
                $accType = $accessor['type'] ?? null;
                if (is_string($accType) && trim($accType) !== '') {
                    return $this->stateFromType($accType);
                }
                return $unknown;
            }
            if (in_array($name, is_array($model['columns'] ?? null) ? $model['columns'] : [], true)) {
                return $unknown;
            }
        }
        foreach ($this->symbols->methodsFor($class) as $method) {
            if (($method['name'] ?? null) !== $name) {
                continue;
            }
            $signature = (string) ($method['signature'] ?? '');
            if ($signature !== '' && preg_match('/\)\s*:\s*(.+)$/', $signature, $tm)) {
                $return = trim($tm[1]);
                if (in_array(strtolower($return), ['static', 'self', '$this'], true)) {
                    return $state;
                }
                return $this->stateFromType($return);
            }
            return $unknown;
        }

        return $unknown;
    }

    private function exportValue(mixed $value): string
    {
        if (is_string($value) || is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return var_export($value, true);
        }
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded === false ? 'null' : $encoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function memberItem(string $name, int $kind, string $detail, string $markdown, int $line, int $character, string $prefix): array
    {
        $start = max(0, $character - strlen($prefix));
        $lower = strtolower($prefix);

        return [
            'label' => $name,
            'kind' => $kind,
            'detail' => $detail,
            'documentation' => ['kind' => 'markdown', 'value' => $markdown],
            'textEdit' => [
                'range' => [
                    'start' => ['line' => $line, 'character' => $start],
                    'end' => ['line' => $line, 'character' => $character],
                ],
                'newText' => $name,
            ],
            'sortText' => (strtolower($name) === $lower ? '0-' : '1-') . strtolower($name),
        ];
    }

    /**
     * @param array{kind: string, class: string, cases?: array<array-key, mixed>} $state
     * @return list<array<string, mixed>>
     */
    private function memberItems(array $state, string $prefix, int $line, int $character): array
    {
        $lower = strtolower($prefix);
        $items = [];
        $seen = [];
        $add = function (string $name, int $kind, string $detail, string $markdown) use (&$items, &$seen, $lower, $line, $character, $prefix): void {
            if ($name === '' || isset($seen[$name])) {
                return;
            }
            if ($lower !== '' && !str_starts_with(strtolower($name), $lower)) {
                return;
            }
            $seen[$name] = true;
            $items[] = $this->memberItem($name, $kind, $detail, $markdown, $line, $character, $prefix);
        };

        $kind = $state['kind'];
        $class = $state['class'];
        if ($kind === 'collection') {
            foreach (self::COLLECTION_METHODS as $name => $doc) {
                $add($name, 2, 'Collection method', "**`{$name}()`**\n\nCollection method: {$doc}");
            }
        } elseif ($kind === 'enum') {
            $enum = null;
            if (!empty($state['cases']) && is_array($state['cases'])) {
                $enum = ['class' => $class, 'cases' => $state['cases']];
            } else {
                $enum = $this->enumInfo($class);
            }
            if ($enum !== null) {
                $enumClass = (string) ($enum['class'] ?? $class);
                foreach ($enum['cases'] ?? [] as $case) {
                    if (!is_array($case)) {
                        continue;
                    }
                    $caseName = (string) ($case['name'] ?? '');
                    if ($caseName === '') {
                        continue;
                    }
                    $value = $case['value'] ?? null;
                    $exported = $this->exportValue($value);
                    $detail = "{$enumClass}::{$caseName} = {$exported}";
                    $markdown = "**`{$enumClass}::{$caseName}`**\n\nValue: `{$exported}`";
                    $add($caseName, 20, $detail, $markdown);
                }
            }
        } elseif ($this->stateIsKnown($state)) {
            $model = $this->symbols->modelFor($class);
            if ($model !== null) {
                $relations = $this->symbols->relationsFor($class);
                foreach ($relations as $name => $relation) {
                    if (!is_array($relation)) {
                        continue;
                    }
                    $type = (string) ($relation['type'] ?? 'Relation');
                    $related = (string) ($relation['related'] ?? '');
                    $detail = $type . ($related !== '' ? ' → ' . $related : '');
                    $markdown = "**`{$name}`**\n\nRelation: `{$detail}`";
                    if (!empty($relation['file'])) {
                        $markdown .= "\n\nDefined in: `" . basename((string) $relation['file'])
                            . (!empty($relation['line']) ? ':' . (int) $relation['line'] : '') . '`';
                    }
                    $add((string) $name, 7, $detail, $markdown);
                }
                $columns = is_array($model['columns'] ?? null) ? $model['columns'] : [];
                $columnTypes = is_array($model['columnTypes'] ?? null) ? $model['columnTypes'] : [];
                $casts = is_array($model['casts'] ?? null) ? $model['casts'] : [];
                $enumCasts = is_array($model['enumCasts'] ?? null) ? $model['enumCasts'] : [];
                foreach ($columns as $column) {
                    $column = (string) $column;
                    if ($column === '') {
                        continue;
                    }
                    $cast = $casts[$column] ?? null;
                    $enumCast = $enumCasts[$column] ?? null;
                    $detail = is_string($cast) && $cast !== ''
                        ? $cast
                        : (is_array($enumCast) && !empty($enumCast['class'])
                            ? (string) $enumCast['class']
                            : (string) ($columnTypes[$column] ?? 'column'));
                    $markdown = "**`{$column}`**\n\nColumn: `{$detail}`";
                    $add($column, 5, $detail, $markdown);
                }
                $accessors = is_array($model['accessors'] ?? null) ? $model['accessors'] : [];
                foreach ($accessors as $key => $accessor) {
                    $name = is_int($key)
                        ? (is_array($accessor) ? (string) ($accessor['name'] ?? '') : '')
                        : (string) $key;
                    if ($name === '') {
                        continue;
                    }
                    $type = is_array($accessor) ? (string) ($accessor['type'] ?? 'accessor') : 'accessor';
                    $markdown = "**`{$name}`**\n\nAccessor: `{$type}`";
                    if (is_array($accessor) && !empty($accessor['summary'])) {
                        $markdown .= "\n\n" . (string) $accessor['summary'];
                    }
                    $add($name, 5, $type, $markdown);
                }
            }
            foreach ($this->symbols->methodsFor($class) as $method) {
                if (!is_array($method)) {
                    continue;
                }
                $name = (string) ($method['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $signature = (string) ($method['signature'] ?? $name);
                $markdown = "```php\n{$signature}\n```";
                if (($method['summary'] ?? '') !== '') {
                    $markdown .= "\n\n" . (string) $method['summary'];
                }
                if (($method['declaring'] ?? '') !== '') {
                    $markdown .= "\n\nFrom `" . (string) $method['declaring'] . '`';
                }
                $add($name, 2, $signature, $markdown);
            }
        }

        usort($items, static fn (array $a, array $b): int => $a['sortText'] <=> $b['sortText']);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @param array<string, mixed> $enum
     * @return list<array<string, mixed>>
     */
    private function enumCompletionItems(array $enum, string $prefix, int $line, int $character): array
    {
        return $this->memberItems(
            ['kind' => 'enum', 'class' => (string) ($enum['class'] ?? ''), 'cases' => is_array($enum['cases'] ?? null) ? $enum['cases'] : []],
            $prefix,
            $line,
            $character
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function hover(string $text, int $line, int $character, string $path): ?array
    {
        $lines = preg_split('/\R/', $text) ?: [];
        $lineText = $lines[$line] ?? '';
        $views = $this->symbols->views();

        if (preg_match_all('/(?<!@)@(includeWhen|includeUnless|includeFirst|componentFirst|includeIf|include|extends|component|each)\s*\(\s*\[?\s*([\'"])([^\'"]*)\2/', $lineText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $start = (int) $match[3][1];
                $name = (string) $match[3][0];
                $end = $start + strlen($name);
                if ($character < $start || $character > $end) {
                    continue;
                }
                $file = $views[$name] ?? null;
                if ($file === null && in_array(strtolower((string) $match[1][0]), ['component', 'componentfirst'], true)) {
                    $component = $this->symbols->componentFor($name);
                    if ($component !== null) {
                        $file = $component['view'] ?? null;
                        if ($file === null && !empty($component['file'])) {
                            $file = $component['file'];
                        }
                    }
                }
                if ($file === null) {
                    return null;
                }
                $markdown = "**`{$name}`**\n\nView: `" . (string) $file . '`';

                return $this->hoverResult($markdown, $line, $start, $end);
            }
        }

        if (preg_match_all('/(<\/?x-)([A-Za-z0-9_.:-]+)/', $lineText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $start = (int) $match[0][1];
                $name = (string) $match[2][0];
                $end = $start + strlen($match[0][0]);
                if ($character < $start || $character > $end) {
                    continue;
                }
                $component = $this->symbols->componentFor($name);
                if ($component === null) {
                    return null;
                }
                $isClass = (($component['type'] ?? '') === 'class') || !empty($component['class']);
                $parts = ["**`<x-{$name}>`**", $isClass ? 'Class component' : 'Anonymous component'];
                if (!empty($component['class'])) {
                    $parts[] = 'Class: `' . (string) $component['class'] . '`';
                }
                if (!empty($component['view'])) {
                    $parts[] = 'View: `' . (string) $component['view'] . '`';
                }
                $props = $this->componentProps($component);
                if ($props !== []) {
                    $parts[] = 'Props: ' . implode(', ', array_map(static fn (string $p): string => '`' . $p . '`', $props));
                }

                return $this->hoverResult(implode("\n\n", $parts), $line, $start, $end);
            }
        }

        if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)((?:\s*\??->\s*[A-Za-z_][A-Za-z0-9_]*(?:\s*\([^()]*\))?)*)/', $lineText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            $vars = $this->variables($text, $path);
            foreach ($matches as $match) {
                $varStart = (int) $match[0][1];
                $varName = (string) $match[1][0];
                $varNameStart = (int) $match[1][1];
                $varNameEnd = $varNameStart + strlen($varName);
                if ($character >= $varStart && $character <= $varNameEnd) {
                    $info = $vars[$varName] ?? null;
                    if ($info === null) {
                        return null;
                    }
                    $markdown = "**\${$varName}**";
                    if (($info['type'] ?? null) !== null && $info['type'] !== '') {
                        $markdown .= "\n\nType: `{$info['type']}`";
                    }
                    if (($info['doc'] ?? '') !== '') {
                        $markdown .= "\n\n{$info['doc']}";
                    }

                    return $this->hoverResult($markdown, $line, $varStart, $varNameEnd);
                }
                $segments = $this->chainSegments((string) $match[2][0]);
                if ($segments === []) {
                    continue;
                }
                $segBase = (int) $match[2][1];
                $state = $this->stateFromType($vars[$varName]['type'] ?? null);
                foreach ($segments as $segment) {
                    $segStart = $segBase + $segment['start'];
                    $segEnd = $segBase + $segment['end'];
                    if ($character >= $segStart && $character <= $segEnd) {
                        return $this->hoverMember($state, $segment['name'], $line, $segStart, $segEnd);
                    }
                    $state = $this->advanceState($state, $segment['name'], $segment['called']);
                    if ($state['kind'] === 'unknown') {
                        break;
                    }
                }
                if ($character >= $varStart && $character <= (int) $match[0][1] + strlen((string) $match[0][0])) {
                    return null;
                }
            }
        }

        if (preg_match_all('/(?<!@)@([A-Za-z_][A-Za-z0-9_]*)/', $lineText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $start = (int) $match[0][1];
                $name = (string) $match[1][0];
                $end = $start + strlen($match[0][0]);
                if ($character < $start || $character > $end) {
                    continue;
                }
                $doc = $this->directiveDoc($name);
                if ($doc === null) {
                    return null;
                }
                $markdown = "**`@{$name}`**\n\n{$doc}";

                return $this->hoverResult($markdown, $line, $start, $end);
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function definition(string $text, int $line, int $character, string $path): ?array
    {
        $lines = preg_split('/\R/', $text) ?: [];
        $lineText = $lines[$line] ?? '';

        if (preg_match_all('/(?<!@)@(includeWhen|includeUnless|includeFirst|componentFirst|includeIf|include|extends|component|each)\s*\(\s*\[?\s*([\'"])([^\'"]*)\2/', $lineText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $start = (int) $match[3][1];
                $name = (string) $match[3][0];
                $end = $start + strlen($name);
                if ($character < $start || $character > $end) {
                    continue;
                }
                $file = $this->symbols->views()[$name] ?? null;
                if ($file === null && in_array(strtolower((string) $match[1][0]), ['component', 'componentfirst'], true)) {
                    $component = $this->symbols->componentFor($name);
                    if ($component !== null) {
                        if (!empty($component['view'])) {
                            $file = (string) $component['view'];
                        } elseif (!empty($component['file'])) {
                            return $this->location((string) $component['file'], max(0, (int) ($component['line'] ?? 1) - 1));
                        }
                    }
                }
                if ($file === null) {
                    return null;
                }

                return $this->location((string) $file, 0);
            }
        }

        if (preg_match_all('/(<\/?x-)([A-Za-z0-9_.:-]+)/', $lineText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $start = (int) $match[0][1];
                $name = (string) $match[2][0];
                $end = $start + strlen($match[0][0]);
                if ($character < $start || $character > $end) {
                    continue;
                }
                $component = $this->symbols->componentFor($name);
                if ($component === null) {
                    return null;
                }

                return $this->componentLocation($component);
            }
        }

        if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)((?:\s*\??->\s*[A-Za-z_][A-Za-z0-9_]*(?:\s*\([^()]*\))?)*)/', $lineText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            $vars = $this->variables($text, $path);
            foreach ($matches as $match) {
                $segments = $this->chainSegments((string) $match[2][0]);
                if ($segments === []) {
                    continue;
                }
                $segBase = (int) $match[2][1];
                $varName = (string) $match[1][0];
                $state = $this->stateFromType($vars[$varName]['type'] ?? null);
                foreach ($segments as $segment) {
                    $segStart = $segBase + $segment['start'];
                    $segEnd = $segBase + $segment['end'];
                    if ($character >= $segStart && $character <= $segEnd) {
                        return $this->definitionMember($state, $segment['name']);
                    }
                    $state = $this->advanceState($state, $segment['name'], $segment['called']);
                    if ($state['kind'] === 'unknown') {
                        break;
                    }
                }
            }
        }

        if (preg_match_all('/(?<!@)@([A-Za-z_][A-Za-z0-9_]*)/', $lineText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            $custom = $this->symbols->customDirectives();
            foreach ($matches as $match) {
                $start = (int) $match[0][1];
                $name = (string) $match[1][0];
                $end = $start + strlen($match[0][0]);
                if ($character < $start || $character > $end) {
                    continue;
                }
                $entry = $custom[$name] ?? null;
                if (is_array($entry) && !empty($entry['file'])) {
                    return $this->location((string) $entry['file'], max(0, (int) ($entry['line'] ?? 1) - 1));
                }
                return null;
            }
        }

        return null;
    }

    /**
     * @return list<array{name: string, called: bool, start: int, end: int}>
     */
    private function chainSegments(string $chainPart): array
    {
        $segments = [];
        if ($chainPart === '') {
            return [];
        }
        if (preg_match_all('/(\??->)\s*([A-Za-z_][A-Za-z0-9_]*)(\s*\([^()]*\))?/', $chainPart, $sm, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($sm as $seg) {
                $name = (string) $seg[2][0];
                $start = (int) $seg[2][1];
                $segments[] = [
                    'name' => $name,
                    'called' => isset($seg[3]) && $seg[3][0] !== '',
                    'start' => $start,
                    'end' => $start + strlen($name),
                ];
            }
        }

        return $segments;
    }

    /**
     * @param array{kind: string, class: string, cases?: array<array-key, mixed>} $state
     * @return array<string, mixed>|null
     */
    private function hoverMember(array $state, string $name, int $line, int $start, int $end): ?array
    {
        $kind = $state['kind'];
        $class = $state['class'];
        if ($kind === 'enum') {
            $enum = !empty($state['cases']) && is_array($state['cases'])
                ? ['class' => $class, 'cases' => $state['cases']]
                : $this->enumInfo($class);
            if ($enum !== null) {
                $enumClass = (string) ($enum['class'] ?? $class);
                foreach ($enum['cases'] ?? [] as $case) {
                    if (!is_array($case) || (string) ($case['name'] ?? '') !== $name) {
                        continue;
                    }
                    $exported = $this->exportValue($case['value'] ?? null);
                    $markdown = "**`{$enumClass}::{$name}`**\n\nValue: `{$exported}`";

                    return $this->hoverResult($markdown, $line, $start, $end);
                }
            }
            return null;
        }
        if ($kind === 'collection') {
            if (isset(self::COLLECTION_METHODS[$name])) {
                $markdown = "**`{$name}()`**\n\nCollection method: " . self::COLLECTION_METHODS[$name];

                return $this->hoverResult($markdown, $line, $start, $end);
            }
            return null;
        }
        if (!in_array($kind, ['model', 'builder', 'class', 'request'], true) || $class === '') {
            return null;
        }
        $model = $this->symbols->modelFor($class);
        if ($model !== null) {
            $relation = $model['relations'][$name] ?? null;
            if (is_array($relation)) {
                $type = (string) ($relation['type'] ?? 'Relation');
                $related = (string) ($relation['related'] ?? '');
                $markdown = "**`{$name}`**\n\nRelation: `{$type}" . ($related !== '' ? " → {$related}" : '') . '`';
                if (!empty($relation['file'])) {
                    $markdown .= "\n\nDefined in: `" . basename((string) $relation['file'])
                        . (!empty($relation['line']) ? ':' . (int) $relation['line'] : '') . '`';
                }

                return $this->hoverResult($markdown, $line, $start, $end);
            }
            $accessor = $model['accessors'][$name] ?? null;
            if (is_array($accessor)) {
                $type = (string) ($accessor['type'] ?? 'accessor');
                $markdown = "**`{$name}`**\n\nAccessor: `{$type}`";
                if (!empty($accessor['summary'])) {
                    $markdown .= "\n\n" . (string) $accessor['summary'];
                }

                return $this->hoverResult($markdown, $line, $start, $end);
            }
            $columns = is_array($model['columns'] ?? null) ? $model['columns'] : [];
            $columnTypes = is_array($model['columnTypes'] ?? null) ? $model['columnTypes'] : [];
            $casts = is_array($model['casts'] ?? null) ? $model['casts'] : [];
            $enumCasts = is_array($model['enumCasts'] ?? null) ? $model['enumCasts'] : [];
            if (in_array($name, $columns, true) || isset($columnTypes[$name]) || isset($casts[$name]) || isset($enumCasts[$name])) {
                $columnType = (string) ($columnTypes[$name] ?? ($enumCasts[$name]['class'] ?? ($casts[$name] ?? 'column')));
                $markdown = "**`{$name}`**\n\nColumn: `{$columnType}`";
                $cast = $casts[$name] ?? null;
                if (is_string($cast) && $cast !== '' && $cast !== $columnType) {
                    $markdown .= "\n\nCast: `{$cast}`";
                }
                if (is_array($enumCasts[$name] ?? null) && !empty($enumCasts[$name]['class'])) {
                    $markdown .= "\n\nEnum: `" . (string) $enumCasts[$name]['class'] . '`';
                }

                return $this->hoverResult($markdown, $line, $start, $end);
            }
        }
        foreach ($this->symbols->methodsFor($class) as $method) {
            if (is_array($method) && ($method['name'] ?? null) === $name) {
                return $this->hoverResult($this->methodMarkdown($method), $line, $start, $end);
            }
        }

        return null;
    }

    /**
     * @param array{kind: string, class: string} $state
     * @return array<string, mixed>|null
     */
    private function definitionMember(array $state, string $name): ?array
    {
        if (!in_array($state['kind'], ['model', 'builder', 'class', 'request', 'enum'], true) || $state['class'] === '') {
            return null;
        }
        if ($state['kind'] === 'enum') {
            $enum = $this->enumInfo($state['class']);
            if ($enum !== null && !empty($enum['file'])) {
                return $this->location((string) $enum['file'], 0);
            }
            return null;
        }
        $class = $state['class'];
        $model = $this->symbols->modelFor($class);
        if ($model !== null) {
            $relation = $model['relations'][$name] ?? null;
            if (is_array($relation) && !empty($relation['file'])) {
                return $this->location((string) $relation['file'], max(0, (int) ($relation['line'] ?? 1) - 1));
            }
            $accessor = $model['accessors'][$name] ?? null;
            if (is_array($accessor) && !empty($accessor['file'])) {
                return $this->location((string) $accessor['file'], max(0, (int) ($accessor['line'] ?? 1) - 1));
            }
        }
        foreach ($this->symbols->methodsFor($class) as $method) {
            if (is_array($method) && ($method['name'] ?? null) === $name && !empty($method['file'])) {
                return $this->location((string) $method['file'], max(0, (int) ($method['line'] ?? 1) - 1));
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $method
     */
    private function methodMarkdown(array $method): string
    {
        $signature = (string) ($method['signature'] ?? $method['name'] ?? '');
        $parts = ["```php\n{$signature}\n```"];
        if (($method['summary'] ?? '') !== '') {
            $parts[] = (string) $method['summary'];
        }
        if (!empty($method['declaring'])) {
            $parts[] = 'From `' . (string) $method['declaring'] . '`';
        }
        if (!empty($method['file'])) {
            $parts[] = 'File: `' . basename((string) $method['file'])
                . (!empty($method['line']) ? ':' . (int) $method['line'] : '') . '`';
        }

        return implode("\n\n", $parts);
    }

    private function directiveDoc(string $name): ?string
    {
        if (isset(self::DIRECTIVES[$name])) {
            return self::DIRECTIVES[$name];
        }
        $lower = strtolower($name);
        foreach (self::DIRECTIVES as $key => $doc) {
            if (strtolower($key) === $lower) {
                return $doc;
            }
        }
        foreach ($this->symbols->customDirectives() as $key => $entry) {
            if ((string) $key !== $name) {
                continue;
            }
            $doc = 'Custom Blade directive';
            if (is_array($entry) && !empty($entry['file'])) {
                $doc .= ' · ' . basename((string) $entry['file']);
                if (!empty($entry['line'])) {
                    $doc .= ':' . (int) $entry['line'];
                }
            }
            return $doc;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function hoverResult(string $markdown, int $line, int $start, int $end): array
    {
        return [
            'contents' => ['kind' => 'markdown', 'value' => $markdown],
            'range' => [
                'start' => ['line' => $line, 'character' => max(0, $start)],
                'end' => ['line' => $line, 'character' => max(0, $end)],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function location(string $file, int $line0): array
    {
        $line0 = max(0, $line0);

        return [
            'uri' => 'file://' . $file,
            'range' => [
                'start' => ['line' => $line0, 'character' => 0],
                'end' => ['line' => $line0, 'character' => 200],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $component
     * @return array<string, mixed>|null
     */
    private function componentLocation(array $component): ?array
    {
        $isClass = (($component['type'] ?? '') === 'class') || !empty($component['class']);
        if ($isClass && !empty($component['file'])) {
            return $this->location((string) $component['file'], max(0, (int) ($component['line'] ?? 1) - 1));
        }
        if (!empty($component['view'])) {
            return $this->location((string) $component['view'], 0);
        }
        if (!empty($component['file'])) {
            return $this->location((string) $component['file'], max(0, (int) ($component['line'] ?? 1) - 1));
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function diagnostics(string $text, string $path): array
    {
        $masked = $this->maskDiagnostics($text);
        $lineStarts = $this->lineStarts($text);
        $diagnostics = [];

        $components = $this->symbols->components();
        if ($components !== [] && preg_match_all('/<x-([A-Za-z0-9_.:-]+)/', $masked, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $name = (string) $match[1][0];
                if ($name === 'slot' || str_starts_with($name, 'slot:') || $name === 'dynamic-component') {
                    continue;
                }
                if ($this->symbols->componentFor($name) !== null) {
                    continue;
                }
                $start = (int) $match[0][1];
                $end = $start + strlen((string) $match[0][0]);
                $diagnostics[] = $this->makeDiagnostic(
                    $this->rangeFromOffsets($lineStarts, $start, $end),
                    'laravel.blade_unknown_component',
                    'Component "x-' . $name . '" not found'
                );
            }
        }

        $views = $this->symbols->views();
        if ($views !== []) {
            if (preg_match_all('/(?<!@)@(includeWhen|includeUnless|includeIf|include|extends|component|each)\s*\(\s*([\'"])([^\'"]+)\2/', $masked, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $name = (string) $match[3][0];
                    if (isset($views[$name])) {
                        continue;
                    }
                    $start = (int) $match[3][1];
                    $end = $start + strlen($name);
                    $diagnostics[] = $this->makeDiagnostic(
                        $this->rangeFromOffsets($lineStarts, $start, $end),
                        'laravel.blade_unknown_view',
                        'View "' . $name . '" not found'
                    );
                }
            }
            if (preg_match_all('/(?<![A-Za-z0-9_>:\-])view\s*\(\s*([\'"])([^\'"]+)\1/', $masked, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $name = (string) $match[2][0];
                    if (isset($views[$name])) {
                        continue;
                    }
                    $start = (int) $match[2][1];
                    $end = $start + strlen($name);
                    $diagnostics[] = $this->makeDiagnostic(
                        $this->rangeFromOffsets($lineStarts, $start, $end),
                        'laravel.blade_unknown_view',
                        'View "' . $name . '" not found'
                    );
                }
            }
        }

        $stack = [];
        if (preg_match_all('/(?<!@)@(section|endsection|show|stop|push|endpush)\b/', $masked, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $token = (string) $match[1][0];
                $offset = (int) $match[0][1];
                $tokenEnd = $offset + strlen((string) $match[0][0]);
                if ($token === 'section') {
                    $rest = substr($masked, $tokenEnd);
                    if (preg_match('/^\s*\(\s*([\'"])([^\'"]+)\1\s*\)/', $rest, $args)) {
                        $stack[] = [
                            'type' => 'section',
                            'name' => (string) $args[2],
                            'start' => $offset,
                            'end' => $tokenEnd + strlen((string) $args[0]),
                        ];
                    }
                } elseif ($token === 'push') {
                    $rest = substr($masked, $tokenEnd);
                    if (preg_match('/^\s*\(\s*([\'"])([^\'"]+)\1/', $rest, $args)) {
                        $stack[] = [
                            'type' => 'push',
                            'name' => (string) $args[2],
                            'start' => $offset,
                            'end' => $tokenEnd + strlen((string) $args[0]),
                        ];
                    }
                } elseif ($token === 'endsection' || $token === 'show' || $token === 'stop') {
                    $this->closeStackEntry($stack, 'section');
                } elseif ($token === 'endpush') {
                    $this->closeStackEntry($stack, 'push');
                }
            }
        }
        foreach ($stack as $entry) {
            $diagnostics[] = $this->makeDiagnostic(
                $this->rangeFromOffsets($lineStarts, $entry['start'], $entry['end']),
                'laravel.blade_unclosed_section',
                'Unclosed @' . $entry['type'] . ' "' . $entry['name'] . '"'
            );
        }

        $closeToOpen = array_flip(self::PAIRED_OPEN);
        $tokens = array_values(array_unique(array_merge(array_keys($closeToOpen), array_keys(self::PAIRED_OPEN))));
        $pairStack = [];
        if (preg_match_all('/(?<!@)@(' . implode('|', $tokens) . ')\b/', $masked, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $token = (string) $match[1][0];
                $offset = (int) $match[0][1];
                $length = strlen((string) $match[0][0]);
                if (isset($closeToOpen[$token])) {
                    $open = (string) $closeToOpen[$token];
                    $top = $pairStack !== [] ? $pairStack[count($pairStack) - 1] : null;
                    if (is_array($top) && $top['type'] === $open) {
                        array_pop($pairStack);
                    } else {
                        $diagnostics[] = $this->makeDiagnostic(
                            $this->rangeFromOffsets($lineStarts, $offset, $offset + $length),
                            'laravel.blade_unbalanced_directive',
                            'Unmatched @' . $token
                        );
                    }
                    continue;
                }
                if ($token === 'php') {
                    $rest = substr($masked, $offset + $length);
                    if (preg_match('/^\s*\(/', $rest)) {
                        continue;
                    }
                }
                $pairStack[] = ['type' => $token, 'close' => self::PAIRED_OPEN[$token], 'offset' => $offset, 'length' => $length];
            }
        }
        foreach ($pairStack as $entry) {
            $diagnostics[] = $this->makeDiagnostic(
                $this->rangeFromOffsets($lineStarts, $entry['offset'], $entry['offset'] + $entry['length']),
                'laravel.blade_unbalanced_directive',
                'Unclosed @' . $entry['type'] . ' (missing @' . $entry['close'] . ')'
            );
        }

        usort($diagnostics, static function (array $a, array $b): int {
            $lineCompare = ($a['range']['start']['line'] ?? 0) <=> ($b['range']['start']['line'] ?? 0);
            if ($lineCompare !== 0) {
                return $lineCompare;
            }
            return ($a['range']['start']['character'] ?? 0) <=> ($b['range']['start']['character'] ?? 0);
        });

        return $diagnostics;
    }

    private function maskDiagnostics(string $text): string
    {
        $masked = preg_replace_callback('/\{\{--.*?--\}\}/s', static function (array $match): string {
            return preg_replace('/[^\r\n]/', ' ', $match[0]) ?? $match[0];
        }, $text) ?? $text;
        $masked = preg_replace_callback('/(@verbatim\b)(.*?)(@endverbatim\b)/s', static function (array $match): string {
            return $match[1] . (preg_replace('/[^\r\n]/', ' ', $match[2]) ?? $match[2]) . $match[3];
        }, $masked) ?? $masked;

        return $masked;
    }

    /**
     * @param list<string> $starts
     * @return array{line: int, character: int}
     */
    private function positionFromOffset(array $starts, int $offset): array
    {
        $line = 0;
        foreach ($starts as $index => $start) {
            if ($start <= $offset) {
                $line = $index;
            } else {
                break;
            }
        }
        $lineStart = $starts[$line] ?? 0;

        return ['line' => $line, 'character' => max(0, $offset - $lineStart)];
    }

    /**
     * @return list<int>
     */
    private function lineStarts(string $text): array
    {
        $starts = [0];
        if (preg_match_all('/\R/', $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $starts[] = (int) $match[1] + strlen((string) $match[0]);
            }
        }

        return $starts;
    }

    /**
     * @param list<int> $starts
     * @return array{start: array{line: int, character: int}, end: array{line: int, character: int}}
     */
    private function rangeFromOffsets(array $starts, int $start, int $end): array
    {
        return [
            'start' => $this->positionFromOffset($starts, $start),
            'end' => $this->positionFromOffset($starts, $end),
        ];
    }

    /**
     * @param array{start: array{line: int, character: int}, end: array{line: int, character: int}} $range
     * @return array<string, mixed>
     */
    private function makeDiagnostic(array $range, string $code, string $message, int $severity = 2): array
    {
        return [
            'range' => $range,
            'severity' => $severity,
            'source' => 'laravel-lsp',
            'code' => $code,
            'message' => $message,
        ];
    }

    /**
     * @param list<array{type: string, name: string, start: int, end: int}> $stack
     */
    private function closeStackEntry(array &$stack, string $type): void
    {
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if ($stack[$i]['type'] === $type) {
                array_splice($stack, $i, 1);
                return;
            }
        }
    }
}
