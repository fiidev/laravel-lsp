<?php

declare(strict_types=1);

namespace LaravelLsp;

final class References
{
    public function __construct(private Symbols $symbols, private ?string $project = null)
    {
    }

    /**
     * @return list<array{uri:string,range:array}>|null null when the caret is not on a Laravel string
     */
    public function references(
        string $uri,
        string $text,
        string $path,
        int $line,
        int $character,
        bool $includeDeclaration = true
    ): ?array {
        $found = $this->locate($text, $line, $character);
        if ($found === null) {
            return null;
        }
        $kind = (string) $found['kind'];
        $value = (string) $found['value'];

        $locations = [];
        $seen = [];
        if ($includeDeclaration) {
            $decl = $this->declaration($kind, $value, $path);
            if ($decl !== null) {
                $declUri = $this->fileUri($decl['path']);
                $key = $declUri . '|' . $this->rangeKey($decl['range']);
                $seen[$key] = true;
                $locations[] = ['uri' => $declUri, 'range' => $decl['range']];
            }
        }
        foreach ($this->collectUsages($kind, $value, $path, $text) as $usage) {
            $useUri = $this->fileUri($usage['path']);
            $key = $useUri . '|' . $this->rangeKey($usage['range']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $locations[] = ['uri' => $useUri, 'range' => $usage['range']];
        }

        return $locations;
    }

    /**
     * @return array{range:array,placeholder:string}|null
     */
    public function prepareRename(
        string $uri,
        string $text,
        string $path,
        int $line,
        int $character
    ): ?array {
        $found = $this->locate($text, $line, $character);
        if ($found === null) {
            return null;
        }

        return [
            'range' => $found['range'],
            'placeholder' => (string) $found['value'],
        ];
    }

    /**
     * @return array{changes:array<string, list<array{range:array,newText:string}>>}|null
     */
    public function rename(
        string $uri,
        string $text,
        string $path,
        int $line,
        int $character,
        string $newName
    ): ?array {
        if (!$this->validNewName($newName)) {
            return null;
        }
        $found = $this->locate($text, $line, $character);
        if ($found === null) {
            return null;
        }
        $kind = (string) $found['kind'];
        $value = (string) $found['value'];

        $changes = [];
        $seen = [];
        $add = function (string $file, array $range, string $newText) use (&$changes, &$seen): void {
            $fileUri = $this->fileUri($file);
            $key = $fileUri . '|' . $this->rangeKey($range);
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $changes[$fileUri][] = ['range' => $range, 'newText' => $newText];
        };

        $decl = $this->declaration($kind, $value, $path);
        if ($decl !== null && $decl['editable']) {
            $rawOld = (string) ($decl['rawOld'] ?? $value);
            if ($rawOld === $value) {
                $declText = $newName;
            } elseif (str_ends_with($value, '.' . $rawOld)) {
                $pos = strrpos($newName, '.');
                $declText = $pos === false ? $newName : substr($newName, $pos + 1);
            } else {
                $declText = $newName;
            }
            $add($decl['path'], $decl['range'], $declText);
        }
        foreach ($this->collectUsages($kind, $value, $path, $text) as $usage) {
            $add($usage['path'], $usage['range'], $newName);
        }

        return ['changes' => $changes];
    }

    /**
     * @return array{kind:string,value:string,range:array}|null
     */
    private function locate(string $text, int $line, int $character): ?array
    {
        if ($line < 0 || $character < 0) {
            return null;
        }
        $starts = $this->lineStarts($text);
        if (!isset($starts[$line])) {
            return null;
        }
        $lineStart = $starts[$line];
        $lineEnd = isset($starts[$line + 1]) ? $starts[$line + 1] - 1 : strlen($text);
        $lineText = substr($text, $lineStart, max(0, $lineEnd - $lineStart));
        if (str_ends_with($lineText, "\r")) {
            $lineText = substr($lineText, 0, -1);
        }
        if ($character > strlen($lineText)) {
            return null;
        }
        $comments = $this->commentRanges($text);
        if ($this->inComment($lineStart + $character, $comments)) {
            return null;
        }

        $patterns = [
            'config' => '/(?:\bconfig\s*\(|Config::(?:get|set|has)\s*\()\s*([\'"])([^\'"]+)\1/',
            'translation' => '/(?:\b(?:__|trans|trans_choice|choice)\s*\(|@lang\s*\(|Lang::(?:get|choice)\s*\()\s*([\'"])([^\'"]+)\1/',
            'route' => '/(?:\b(?:route|to_route)\s*\(|Route::has\s*\(|URL::route\s*\()\s*([\'"])([^\'"]+)\1/',
            'view' => '/(?:\b(?:view|View::make|View::first)\s*\(|@(?:include|extends|component|each|includeIf|livewire)\s*\()\s*([\'"])([^\'"]+)\1/',
        ];
        foreach ($patterns as $kind => $pattern) {
            if (!preg_match_all($pattern, $lineText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }
            foreach ($matches as $match) {
                $val = $match[2] ?? null;
                if (!is_array($val)) {
                    continue;
                }
                $start = (int) $val[1];
                $length = strlen((string) $val[0]);
                if ($character >= $start && $character <= $start + $length) {
                    return [
                        'kind' => $kind,
                        'value' => (string) $val[0],
                        'range' => [
                            'start' => ['line' => $line, 'character' => $start],
                            'end' => ['line' => $line, 'character' => $start + $length],
                        ],
                    ];
                }
            }
        }

        if (preg_match_all('/<\/?x-([A-Za-z0-9_.:-]+)/', $lineText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $name = (string) $match[1][0];
                if (in_array(strtolower($name), ['slot', 'dynamic-component'], true)) {
                    continue;
                }
                $start = (int) $match[1][1];
                $length = strlen($name);
                if ($character >= $start && $character <= $start + $length) {
                    return [
                        'kind' => 'component',
                        'value' => $name,
                        'range' => [
                            'start' => ['line' => $line, 'character' => $start],
                            'end' => ['line' => $line, 'character' => $start + $length],
                        ],
                    ];
                }
            }
        }

        return null;
    }
    private function usagePattern(string $kind, string $value): ?string
    {
        $quoted = preg_quote($value, '/');

        return match ($kind) {
            'config' => '/(?:\bconfig\s*\(|Config::(?:get|set|has)\s*\()\s*([\'"])(' . $quoted . ')\1/',
            'translation' => '/(?:\b(?:__|trans|trans_choice|choice)\s*\(|@lang\s*\(|Lang::(?:get|choice)\s*\()\s*([\'"])(' . $quoted . ')\1/',
            'route' => '/(?:\b(?:route|to_route)\s*\(|Route::has\s*\(|URL::route\s*\()\s*([\'"])(' . $quoted . ')\1/',
            'view' => '/(?:\b(?:view|View::make|View::first)\s*\(|@(?:include|extends|component|each|includeIf|livewire)\s*\()\s*([\'"])(' . $quoted . ')\1/',
            default => null,
        };
    }

    /**
     * @return list<array{path:string,range:array}>
     */
    private function collectUsages(string $kind, string $value, string $currentPath, string $currentText): array
    {
        $usages = [];
        $handle = function (string $file, string $text) use ($kind, $value, &$usages): void {
            $comments = $this->commentRanges($text);
            $starts = null;
            if ($kind === 'component') {
                $want = $this->normalizeComponent($value);
                if (!preg_match_all('/<\/?x-([A-Za-z0-9_.:-]+)/', $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                    return;
                }
                foreach ($matches as $match) {
                    $tag = (string) $match[1][0];
                    if ($this->normalizeComponent($tag) !== $want) {
                        continue;
                    }
                    $offset = (int) $match[1][1];
                    if ($this->inComment($offset, $comments)) {
                        continue;
                    }
                    $starts ??= $this->lineStarts($text);
                    $usages[] = [
                        'path' => $file,
                        'range' => $this->rangeAt($starts, $offset, strlen($tag)),
                    ];
                }

                return;
            }
            $pattern = $this->usagePattern($kind, $value);
            if ($pattern === null) {
                return;
            }
            if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                return;
            }
            foreach ($matches as $match) {
                $group = $match[2] ?? null;
                if (!is_array($group)) {
                    continue;
                }
                $offset = (int) $group[1];
                if ($this->inComment($offset, $comments)) {
                    continue;
                }
                $starts ??= $this->lineStarts($text);
                $usages[] = [
                    'path' => $file,
                    'range' => $this->rangeAt($starts, $offset, strlen((string) $group[0])),
                ];
            }
        };

        $root = $this->rootFor($currentPath);
        if ($root !== null) {
            foreach ($this->phpFiles($root) as $file) {
                if ($this->samePath($file, $currentPath)) {
                    continue;
                }
                $content = @file_get_contents($file);
                if ($content === false) {
                    continue;
                }
                $handle($file, $content);
            }
        }
        $handle($currentPath, $currentText);

        return $usages;
    }

    /**
     * @return list<array{0:int,1:int}>
     */
    private function commentRanges(string $text): array
    {
        $ranges = [];
        if (str_contains($text, '{{--') && preg_match_all('/\{\{--.*?--\}\}/s', $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $hit) {
                $ranges[] = [(int) $hit[1], (int) $hit[1] + strlen((string) $hit[0])];
            }
        }
        $tokens = @token_get_all($text);
        $offset = 0;
        foreach ($tokens as $token) {
            $raw = is_array($token) ? $token[1] : $token;
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                $ranges[] = [$offset, $offset + strlen($raw)];
            }
            $offset += strlen($raw);
        }
        if ($ranges === []) {
            return [];
        }
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $ranges;
    }

    /**
     * @param list<array{0:int,1:int}> $ranges
     */
    private function inComment(int $offset, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if ($offset < $range[0]) {
                return false;
            }
            if ($offset >= $range[0] && $offset < $range[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<int>
     */
    private function lineStarts(string $text): array
    {
        $starts = [0];
        $pos = 0;
        while (($found = strpos($text, "\n", $pos)) !== false) {
            $starts[] = $found + 1;
            $pos = $found + 1;
        }

        return $starts;
    }

    /**
     * @param list<int> $starts
     */
    private function rangeAt(array $starts, int $offset, int $length): array
    {
        $startLine = $this->lineForOffset($starts, $offset);
        $endOffset = $offset + $length;
        $endLine = $this->lineForOffset($starts, $endOffset);

        return [
            'start' => ['line' => $startLine, 'character' => $offset - $starts[$startLine]],
            'end' => ['line' => $endLine, 'character' => $endOffset - $starts[$endLine]],
        ];
    }

    /**
     * @param list<int> $starts
     */
    private function lineForOffset(array $starts, int $offset): int
    {
        $low = 0;
        $high = count($starts) - 1;
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($starts[$mid] <= $offset) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        return $low;
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $files = [];
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }
                $path = $file->getPathname();
                if (!str_ends_with($path, '.php')) {
                    continue;
                }
                $relative = substr($path, strlen($root));
                if (preg_match('~/(?:vendor|node_modules|\.git|storage|bootstrap/cache)(?:/|$)~', $relative)) {
                    continue;
                }
                $files[] = $path;
                if (count($files) >= 8000) {
                    break;
                }
            }
        } catch (\Throwable) {
            // Ignore unreadable directories and files.
        }
        sort($files);

        return $files;
    }

    private function samePath(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $realA = realpath($a);
        $realB = realpath($b);

        return $realA !== false && $realB !== false && $realA === $realB;
    }

    /**
     * @return array{path:string,range:array,editable:bool,rawOld:?string}|null
     */
    private function declaration(string $kind, string $value, ?string $currentPath): ?array
    {
        return match ($kind) {
            'config' => $this->configDeclaration($value, $currentPath),
            'translation' => $this->translationDeclaration($value),
            'route' => $this->routeDeclaration($value, $currentPath),
            'view' => $this->fileDeclaration($this->viewFile($value, $currentPath)),
            'component' => $this->fileDeclaration($this->componentFile($value, $currentPath)),
            default => null,
        };
    }

    /**
     * @return array{path:string,range:array,editable:bool,rawOld:?string}|null
     */
    private function fileDeclaration(?string $file): ?array
    {
        if ($file === null || $file === '' || !is_file($file)) {
            return null;
        }

        return [
            'path' => $file,
            'range' => [
                'start' => ['line' => 0, 'character' => 0],
                'end' => ['line' => 0, 'character' => 0],
            ],
            'editable' => false,
            'rawOld' => null,
        ];
    }

    /**
     * @return array{path:string,range:array,editable:bool,rawOld:?string}|null
     */
    private function configDeclaration(string $value, ?string $currentPath): ?array
    {
        $config = $this->symbols->config();
        $entry = $config[$value] ?? null;
        $file = null;
        if (is_array($entry) && isset($entry['file']) && is_string($entry['file']) && $entry['file'] !== '') {
            $file = $entry['file'];
        }
        if ($file === null) {
            $root = $this->rootFor($currentPath);
            if ($root !== null) {
                $top = explode('.', $value, 2)[0];
                $candidate = $root . '/config/' . $top . '.php';
                if (is_file($candidate)) {
                    $file = $candidate;
                }
            }
        }
        if ($file === null || !is_file($file)) {
            return null;
        }
        $text = @file_get_contents($file);
        if ($text === false) {
            return null;
        }
        $found = $this->findDottedKey($text, $value);
        if ($found === null) {
            return [
                'path' => $file,
                'range' => [
                    'start' => ['line' => 0, 'character' => 0],
                    'end' => ['line' => 0, 'character' => 0],
                ],
                'editable' => false,
                'rawOld' => null,
            ];
        }
        $starts = $this->lineStarts($text);

        return [
            'path' => $file,
            'range' => $this->rangeAt($starts, $found['offset'], $found['length']),
            'editable' => true,
            'rawOld' => substr($text, $found['offset'], $found['length']),
        ];
    }

    /**
     * @return array{path:string,range:array,editable:bool,rawOld:?string}|null
     */
    private function translationDeclaration(string $value): ?array
    {
        $translations = $this->symbols->translations();
        $file = null;
        if (isset($translations[$value]) && is_string($translations[$value]) && $translations[$value] !== '') {
            $file = $translations[$value];
        }
        if ($file === null) {
            $details = $this->symbols->translationDetails();
            $entry = $details[$value] ?? null;
            if (is_array($entry) && isset($entry['file']) && is_string($entry['file']) && $entry['file'] !== '') {
                $file = $entry['file'];
            }
        }
        if ($file === null || !is_file($file)) {
            return null;
        }
        $text = @file_get_contents($file);
        if ($text === false) {
            return null;
        }
        $empty = [
            'path' => $file,
            'range' => [
                'start' => ['line' => 0, 'character' => 0],
                'end' => ['line' => 0, 'character' => 0],
            ],
            'editable' => false,
            'rawOld' => null,
        ];
        if (str_ends_with(strtolower($file), '.json')) {
            $pattern = '/"(' . preg_quote($value, '/') . ')"\s*:/';
            if (!preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
                return $empty;
            }
            $offset = (int) $match[1][1];
            $length = strlen((string) $match[1][0]);
            $starts = $this->lineStarts($text);

            return [
                'path' => $file,
                'range' => $this->rangeAt($starts, $offset, $length),
                'editable' => true,
                'rawOld' => (string) $match[1][0],
            ];
        }
        $found = $this->findDottedKey($text, $value);
        if ($found === null) {
            return $empty;
        }
        $starts = $this->lineStarts($text);

        return [
            'path' => $file,
            'range' => $this->rangeAt($starts, $found['offset'], $found['length']),
            'editable' => true,
            'rawOld' => substr($text, $found['offset'], $found['length']),
        ];
    }

    /**
     * @return array{path:string,range:array,editable:bool,rawOld:?string}|null
     */
    private function routeDeclaration(string $value, ?string $currentPath): ?array
    {
        $routes = $this->symbols->routes();
        $entry = $routes[$value] ?? null;
        $files = [];
        if (is_array($entry) && !empty($entry['routeFile']) && is_string($entry['routeFile'])) {
            $files[] = $entry['routeFile'];
        }
        $root = $this->rootFor($currentPath);
        if ($root !== null && is_dir($root . '/routes')) {
            foreach ($this->phpFiles($root . '/routes') as $file) {
                $files[] = $file;
            }
        }
        $pattern = '/->name\s*\(\s*([\'"])(' . preg_quote($value, '/') . ')\1/';
        foreach (array_values(array_unique($files)) as $file) {
            $resolved = $this->resolvePath($file, $currentPath);
            if ($resolved === null) {
                continue;
            }
            $text = @file_get_contents($resolved);
            if ($text === false) {
                continue;
            }
            if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }
            $comments = $this->commentRanges($text);
            foreach ($matches as $match) {
                $offset = (int) $match[2][1];
                if ($this->inComment($offset, $comments)) {
                    continue;
                }
                $length = strlen((string) $match[2][0]);
                $starts = $this->lineStarts($text);

                return [
                    'path' => $resolved,
                    'range' => $this->rangeAt($starts, $offset, $length),
                    'editable' => true,
                    'rawOld' => (string) $match[2][0],
                ];
            }
        }
        if (is_array($entry) && !empty($entry['routeFile']) && is_string($entry['routeFile']) && is_file($entry['routeFile'])) {
            $lineNo = max(1, (int) ($entry['routeLine'] ?? 1)) - 1;

            return [
                'path' => $entry['routeFile'],
                'range' => [
                    'start' => ['line' => $lineNo, 'character' => 0],
                    'end' => ['line' => $lineNo, 'character' => 0],
                ],
                'editable' => false,
                'rawOld' => null,
            ];
        }

        return null;
    }

    /**
     * @return array{offset:int,length:int}|null
     */
    private function findDottedKey(string $text, string $value): ?array
    {
        $map = $this->findArrayKeyOffsets($text);
        if (isset($map[$value])) {
            return $map[$value];
        }
        $parts = explode('.', $value);
        $tail = implode('.', array_slice($parts, 1));
        if ($tail !== '' && isset($map[$tail])) {
            return $map[$tail];
        }
        $last = (string) end($parts);
        $matches = [];
        foreach ($map as $key => $location) {
            $segments = explode('.', (string) $key);
            if (end($segments) === $last) {
                $matches[] = $location;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Offsets of array key strings (inside quotes) keyed by dotted path.
     *
     * @return array<string, array{offset:int,length:int}>
     */
    private function findArrayKeyOffsets(string $text): array
    {
        $tokens = @token_get_all($text);
        $count = count($tokens);
        $offsets = [];
        $cursor = 0;
        foreach ($tokens as $index => $token) {
            $offsets[$index] = $cursor;
            $cursor += strlen(is_array($token) ? $token[1] : $token);
        }

        $result = [];
        $frames = [['prefix' => '', 'pending' => null]];
        $brackets = [];
        $lastString = null;
        $skipArrayParen = false;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $str = is_array($token) ? $token[1] : $token;
            $start = $offsets[$i];
            $frameIndex = count($frames) - 1;

            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $frames[$frameIndex]['pending'] = null;
                $lastString = [
                    'raw' => substr($str, 1, -1),
                    'offset' => $start + 1,
                    'length' => max(0, strlen($str) - 2),
                ];
                continue;
            }
            if (is_array($token) && $token[0] === T_DOUBLE_ARROW) {
                if ($lastString !== null) {
                    $prefix = $frames[$frameIndex]['prefix'];
                    $full = $prefix === '' ? $lastString['raw'] : $prefix . '.' . $lastString['raw'];
                    if (!isset($result[$full])) {
                        $result[$full] = ['offset' => $lastString['offset'], 'length' => $lastString['length']];
                    }
                    $frames[$frameIndex]['pending'] = $full;
                }
                $lastString = null;
                continue;
            }
            if ($str === '[' || (is_array($token) && $token[0] === T_ARRAY)) {
                $prefix = $frames[$frameIndex]['pending'] ?? $frames[$frameIndex]['prefix'];
                $frames[$frameIndex]['pending'] = null;
                $frames[] = ['prefix' => $prefix, 'pending' => null];
                $brackets[] = 'array';
                if (is_array($token) && $token[0] === T_ARRAY) {
                    $skipArrayParen = true;
                }
                $lastString = null;
                continue;
            }
            if ($str === '(') {
                if ($skipArrayParen) {
                    $skipArrayParen = false;
                    continue;
                }
                $brackets[] = 'other';
                $lastString = null;
                continue;
            }
            if ($str === '{') {
                $brackets[] = 'other';
                $lastString = null;
                continue;
            }
            if ($str === ']' || $str === ')' || $str === '}') {
                $top = array_pop($brackets);
                if ($top === 'array' && count($frames) > 1) {
                    array_pop($frames);
                }
                $lastString = null;
                continue;
            }
            $frames[$frameIndex]['pending'] = null;
            $lastString = null;
        }

        return $result;
    }

    private function viewFile(string $value, ?string $currentPath): ?string
    {
        $views = $this->symbols->views();
        if (isset($views[$value]) && is_string($views[$value]) && $views[$value] !== '' && is_file($views[$value])) {
            return $views[$value];
        }
        $root = $this->rootFor($currentPath);
        if ($root !== null) {
            $candidate = $root . '/resources/views/' . str_replace('.', '/', $value) . '.blade.php';
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        if (isset($views[$value]) && is_string($views[$value]) && $views[$value] !== '') {
            return $views[$value];
        }

        return null;
    }

    private function componentFile(string $value, ?string $currentPath): ?string
    {
        $components = $this->symbols->components();
        $want = $this->normalizeComponent($value);
        $entry = null;
        $key = $value;
        foreach ($components as $name => $info) {
            if ($this->normalizeComponent((string) $name) === $want) {
                $entry = $info;
                $key = (string) $name;
                break;
            }
        }
        if (is_string($entry) && $entry !== '') {
            $resolved = $this->resolvePath($entry, $currentPath);
            if ($resolved !== null) {
                return $resolved;
            }
        }
        if (is_array($entry)) {
            foreach (['file', 'view', 'viewPath', 'path'] as $field) {
                if (!empty($entry[$field]) && is_string($entry[$field])) {
                    $resolved = $this->resolvePath($entry[$field], $currentPath);
                    if ($resolved !== null) {
                        return $resolved;
                    }
                }
            }
            if (!empty($entry['class']) && is_string($entry['class'])) {
                $classPath = $this->classFile($entry['class'], $currentPath);
                if ($classPath !== null) {
                    return $classPath;
                }
            }
        }
        $names = array_values(array_unique([
            $value,
            $key,
            str_replace('-', '.', $value),
            str_replace('.', '-', $value),
        ]));
        $views = $this->symbols->views();
        foreach ($names as $name) {
            foreach (['components.' . $name, 'components.' . str_replace('.', '/', $name)] as $viewKey) {
                if (isset($views[$viewKey]) && is_string($views[$viewKey])) {
                    $resolved = $this->resolvePath($views[$viewKey], $currentPath);
                    if ($resolved !== null) {
                        return $resolved;
                    }
                }
            }
        }
        $root = $this->rootFor($currentPath);
        if ($root !== null) {
            foreach ($names as $name) {
                $rels = array_unique([
                    $name,
                    str_replace('.', '/', $name),
                    str_replace(['.', '-'], '/', $name),
                ]);
                foreach ($rels as $rel) {
                    $candidate = $root . '/resources/views/components/' . $rel . '.blade.php';
                    if (is_file($candidate)) {
                        return $candidate;
                    }
                }
            }
            $studly = $this->studly($value);
            if ($studly !== '') {
                $classPath = $this->classFile('App\\View\\Components\\' . $studly, $currentPath);
                if ($classPath !== null) {
                    return $classPath;
                }
            }
        }

        return null;
    }

    private function resolvePath(string $file, ?string $currentPath): ?string
    {
        if (is_file($file)) {
            return $file;
        }
        if ($file !== '' && !str_starts_with($file, '/') && !preg_match('~^[A-Za-z]:[\\\\/]~', $file)) {
            $root = $this->rootFor($currentPath);
            if ($root !== null) {
                $candidate = rtrim($root, '/') . '/' . ltrim($file, '/');
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    private function classFile(string $class, ?string $currentPath): ?string
    {
        $class = ltrim($class, '\\');
        if (!str_starts_with($class, 'App\\')) {
            return null;
        }
        $root = $this->rootFor($currentPath);
        if ($root === null) {
            return null;
        }
        $candidate = $root . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';

        return is_file($candidate) ? $candidate : null;
    }

    private function studly(string $value): string
    {
        $parts = preg_split('/[._-]+/', $value) ?: [];
        $out = '';
        foreach ($parts as $part) {
            $clean = preg_replace('/[^A-Za-z0-9]/', '', $part) ?? '';
            if ($clean !== '') {
                $out .= ucfirst($clean);
            }
        }

        return $out;
    }

    private function normalizeComponent(string $name): string
    {
        return str_replace(['_', '.'], '-', strtolower($name));
    }

    private function rootFor(?string $path): ?string
    {
        if ($this->project !== null && $this->project !== '') {
            return rtrim($this->project, '/\\');
        }
        if ($path === null || $path === '') {
            return null;
        }
        $candidate = is_dir($path) ? $path : dirname($path);
        for ($i = 0; $i < 10; $i++) {
            if (is_file($candidate . '/artisan') || (is_dir($candidate . '/routes') && is_dir($candidate . '/config'))) {
                return $candidate;
            }
            $parent = dirname($candidate);
            if ($parent === $candidate || $parent === '' || $parent === '.') {
                break;
            }
            $candidate = $parent;
        }
        $fallback = is_dir($path) ? $path : dirname($path);

        return $fallback !== '' && $fallback !== '.' ? $fallback : null;
    }

    private function fileUri(string $path): string
    {
        return 'file://' . $path;
    }

    private function rangeKey(array $range): string
    {
        return (int) ($range['start']['line'] ?? 0) . ':' . (int) ($range['start']['character'] ?? 0)
            . '-' . (int) ($range['end']['line'] ?? 0) . ':' . (int) ($range['end']['character'] ?? 0);
    }

    private function validNewName(string $name): bool
    {
        if ($name === '' || trim($name) === '' || $name !== trim($name)) {
            return false;
        }

        return !preg_match('/[\s\'"`<>]/', $name);
    }
}
