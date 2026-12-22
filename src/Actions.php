<?php

declare(strict_types=1);

namespace LaravelLsp;

/**
 * Generated code actions for Laravel controllers: validation arrays derived
 * from the Eloquent model behind a controller method.
 */
final class Actions
{
    private const SKIP_COLUMNS = ['id', 'created_at', 'updated_at', 'deleted_at'];

    public function __construct(private Symbols $symbols, private ?string $project = null)
    {
    }

    /**
     * @param array<string, mixed> $params textDocument/codeAction params
     * @return list<array<string, mixed>>
     */
    public function codeActions(string $uri, string $text, string $path, array $params): array
    {
        if ($this->symbols->isEmpty() || $text === '') {
            return [];
        }
        if (!$this->isControllerPath($path)) {
            return $this->modelActions($uri, $path);
        }
        $line = (int) ($params['range']['start']['line'] ?? 0);
        $method = $this->methodAt($text, $line);
        if ($method === null) {
            return [];
        }
        $model = $this->modelForMethod($text, $method, $path);
        $body = substr($text, $method['bodyStart'], $method['bodyEnd'] - $method['bodyStart']);
        $requestVar = null;
        if (preg_match('/(?:\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*Request)\s+\$([A-Za-z_][A-Za-z0-9_]*)/', $method['signature'], $rm)) {
            $requestVar = $rm[1];
        } elseif (preg_match('/\$([A-Za-z_][A-Za-z0-9_]*)\s*->\s*(?:validate|validated|input|all|only|except|safe)\s*\(/', $body, $rm)) {
            $requestVar = $rm[1];
        }
        if ($requestVar === null) {
            return [];
        }
        $validate = $this->validateBlock($text, $method, $requestVar);
        if ($model === null && $validate === null) {
            return [];
        }
        $fqcn = $model[0] ?? '';
        $data = $model[1] ?? [];
        $short = $fqcn !== '' ? Symbols::short($fqcn) : $this->controllerPrefix($text, $path);
        $isUpdate = (bool) preg_match('/update|edit|patch|put/i', $method['name']);
        $rules = $model !== null ? $this->rulesFor($data, $isUpdate) : [];
        $lines = preg_split('/\R/', $text) ?: [];

        $actions = [];
        $extract = $this->extractFormRequestAction($uri, $text, $method, $short, $rules, $validate, $requestVar);
        if ($extract !== null) {
            $actions[] = $extract;
        }
        $test = $model !== null ? $this->testGenerationAction($text, $method, $fqcn, $validate) : null;
        if ($test !== null) {
            $actions[] = $test;
        }
        if ($validate === null) {
            $indent = $this->bodyIndent($lines, $method);
            $entries = $this->renderRules($rules, $indent . '    ');
            $insertLine = $method['openLine'] + 1;
            $newText = $indent . '$' . $requestVar . '->validate([' . "\n" . $entries . "\n" . $indent . ']);' . "\n";
            $actions[] = [
                'title' => 'Add validation from ' . $short,
                'kind' => 'quickfix',
                'isPreferred' => true,
                'edit' => ['changes' => [$uri => [[
                    'range' => [
                        'start' => ['line' => $insertLine, 'character' => 0],
                        'end' => ['line' => $insertLine, 'character' => 0],
                    ],
                    'newText' => $newText,
                ]]]],
            ];

            return $actions;
        }

        $existing = $this->existingKeys($validate['inner']);
        $missing = array_diff_key($rules, array_fill_keys($existing, true));
        if ($missing !== []) {
            $indent = $validate['indent'] !== '' ? $validate['indent'] : $this->bodyIndent($lines, $method) . '    ';
            $entries = $this->renderRules($missing, $indent);
            $insertLine = $validate['closeLine'];
            $actions[] = [
                'title' => sprintf('Add %d missing validation rule%s from %s', count($missing), count($missing) === 1 ? '' : 's', $short),
                'kind' => 'quickfix',
                'isPreferred' => true,
                'edit' => ['changes' => [$uri => [[
                    'range' => [
                        'start' => ['line' => $insertLine, 'character' => 0],
                        'end' => ['line' => $insertLine, 'character' => 0],
                    ],
                    'newText' => $entries . "\n",
                ]]]],
            ];
        }

        return $actions;
    }

    /**
     * Extracts the method's validation into a FormRequest class and rewires
     * the controller (parameter type, import, validated()).
     *
     * @param array{name:string, startLine:int, openLine:int, bodyStart:int, bodyEnd:int, signature:string} $method
     * @param array<string, list<string>> $modelRules
     * @param array{inner:string, closeLine:int, indent:string, open:int, close:int, statementStart:int, statementEnd:int}|null $validate
     * @return array<string, mixed>|null
     */
    private function extractFormRequestAction(string $uri, string $text, array $method, string $classPrefix, array $modelRules, ?array $validate, string $requestVar = 'request'): ?array
    {
        if ($this->project === null || !is_dir($this->project . '/app')) {
            return null;
        }
        if (!preg_match('/\b(?:\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)\s+\$' . preg_quote($requestVar, '/') . '\b/', $method['signature'], $paramMatch, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $paramText = (string) $paramMatch[0][0];
        if (!str_ends_with(trim(explode(' ', trim($paramText))[0] ?? ''), 'Request')) {
            return null;
        }
        $typeText = trim(explode(' ', trim($paramText))[0] ?? '');
        if ($typeText !== 'Request' && !str_ends_with($typeText, '\\Request')) {
            return null;
        }

        $class = ucfirst($method['name']) . $classPrefix . 'Request';
        $namespace = 'App\\Http\\Requests';
        $requestPath = $this->project . '/app/Http/Requests/' . $class . '.php';
        $requestUri = 'file://' . $requestPath;
        $requestExists = is_file($requestPath);

        $existingRules = $validate !== null ? $this->parseValidateRules($validate['inner']) : [];
        $rules = $existingRules;
        foreach ($modelRules as $field => $list) {
            if (!isset($rules[$field])) {
                $rules[$field] = $list;
            }
        }
        if ($rules === []) {
            return null;
        }

        $signatureOffset = $this->lineOffset($text, $method['startLine'])
            + (int) strpos((string) (preg_split('/\R/', $text)[$method['startLine']] ?? ''), 'function');
        $paramOffset = $signatureOffset + (int) $paramMatch[0][1];
        $typeOffset = $paramOffset + (int) strpos($paramText, $typeText);
        [$typeLine, $typeChar] = $this->positionAt($text, $typeOffset);

        $edits = [];
        $edits[] = [
            'range' => [
                'start' => ['line' => $typeLine, 'character' => $typeChar],
                'end' => ['line' => $typeLine, 'character' => $typeChar + strlen($typeText)],
            ],
            'newText' => $class,
        ];
        $importLine = $this->importInsertLine($text);
        $edits[] = [
            'range' => [
                'start' => ['line' => $importLine, 'character' => 0],
                'end' => ['line' => $importLine, 'character' => 0],
            ],
            'newText' => 'use ' . $namespace . '\\' . $class . ";\n",
        ];
        if ($validate !== null) {
            [$startLine, $startChar] = $this->positionAt($text, $validate['statementStart']);
            [$endLine, $endChar] = $this->positionAt($text, $validate['statementEnd']);
            $edits[] = [
                'range' => [
                    'start' => ['line' => $startLine, 'character' => $startChar],
                    'end' => ['line' => $endLine, 'character' => $endChar],
                ],
                'newText' => '$' . $requestVar . '->validated()',
            ];
        }

        $documentChanges = [];
        if (!$requestExists) {
            $documentChanges[] = ['kind' => 'create', 'uri' => $requestUri, 'options' => ['ignoreIfExists' => true]];
            $documentChanges[] = [
                'textDocument' => ['uri' => $requestUri, 'version' => null],
                'edits' => [[
                    'range' => [
                        'start' => ['line' => 0, 'character' => 0],
                        'end' => ['line' => 0, 'character' => 0],
                    ],
                    'newText' => $this->renderRequestClass($class, $rules),
                ]],
            ];
        }
        $documentChanges[] = [
            'textDocument' => ['uri' => $uri, 'version' => null],
            'edits' => $edits,
        ];

        return [
            'title' => 'Extract validation to ' . $class,
            'kind' => 'refactor.extract',
            'isPreferred' => false,
            'edit' => ['documentChanges' => $documentChanges],
        ];
    }

    /**
     * Feature test for a controller method, driven by its route and validation.
     *
     * @param array{name:string, startLine:int, openLine:int, bodyStart:int, bodyEnd:int, signature:string} $method
     * @param array{inner:string, closeLine:int, indent:string, open:int, close:int, statementStart:int, statementEnd:int}|null $validate
     * @return array<string, mixed>|null
     */
    private function testGenerationAction(string $text, array $method, string $fqcn, ?array $validate): ?array
    {
        if ($this->project === null || !is_dir($this->project . '/tests')) {
            return null;
        }
        $controllerClass = $this->classFromFile($text, '');
        if ($controllerClass === null) {
            return null;
        }
        $routes = $this->symbols->routesForAction($controllerClass, $method['name']);
        if ($routes === []) {
            return null;
        }
        $route = $routes[0];
        if (!is_array($route)) {
            return null;
        }
        $short = Symbols::short($fqcn);
        $class = $short . ucfirst($method['name']) . 'Test';
        $testPath = $this->project . '/tests/Feature/' . $class . '.php';
        if (is_file($testPath)) {
            return null;
        }
        $verbs = array_map('strtoupper', (array) ($route['methods'] ?? ['GET']));
        $verb = $verbs[0] ?? 'GET';
        $httpMethod = match ($verb) {
            'POST' => 'postJson',
            'PUT' => 'putJson',
            'PATCH' => 'patchJson',
            'DELETE' => 'deleteJson',
            default => 'getJson',
        };
        $uriPath = '/' . ltrim((string) ($route['uri'] ?? ''), '/');
        $uriPath = (string) preg_replace('/\{([^}?]+)\??\}/', '1', $uriPath);
        $rules = $validate !== null ? $this->parseValidateRules($validate['inner']) : [];
        $payloadLines = [];
        foreach ($rules as $field => $list) {
            $payloadLines[] = "            '" . $field . "' => " . $this->sampleValue($list) . ',';
        }
        $payload = $payloadLines === [] ? '' : ", [\n" . implode("\n", $payloadLines) . "\n        ]";

        return $this->createFileAction(
            'Create feature test for ' . $method['name'] . '()',
            'refactor',
            $testPath,
            $this->renderFeatureTest($class, $httpMethod, $uriPath, (string) $verb, $payload, $short)
        );
    }

    /**
     * @param list<string> $rules
     */
    private function sampleValue(array $rules): string
    {
        foreach ($rules as $rule) {
            $rule = (string) $rule;
            $name = strtolower((string) preg_split('/:/', $rule)[0]);
            if ($name === 'email') {
                return "'user@example.com'";
            }
            if (in_array($name, ['integer', 'numeric'], true)) {
                return '1';
            }
            if ($name === 'boolean') {
                return 'true';
            }
            if ($name === 'date') {
                return "'2026-01-01'";
            }
            if ($name === 'array') {
                return '[]';
            }
            if ($name === 'in') {
                $values = explode(',', substr($rule, 3));
                $first = trim($values[0] ?? '');

                return $first !== '' ? "'" . $first . "'" : "'value'";
            }
            if ($name === 'exists') {
                return '1';
            }
        }

        return "'value'";
    }

    private function renderFeatureTest(string $class, string $httpMethod, string $path, string $verb, string $payload, string $model): string
    {
        $comment = $verb === 'GET' ? 'index' : strtolower($verb);

        return <<<PHP
<?php

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class {$class} extends TestCase
{
    use RefreshDatabase;

    public function test_{$comment}_works(): void
    {
        \$response = \$this->{$httpMethod}('{$path}'{$payload});

        \$response->assertSuccessful();
    }
}

PHP;
    }


    /**
     * @param array<string, list<string>> $rules
     */
    private function renderRequestClass(string $class, array $rules): string
    {
        $lines = [];
        foreach ($rules as $field => $list) {
            $lines[] = "            '" . $field . "' => '" . implode('|', $list) . "',";
        }
        $ruleLines = implode("\n", $lines);

        return <<<PHP
<?php

namespace App\\Http\\Requests;

use Illuminate\\Foundation\\Http\\FormRequest;

class {$class} extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
{$ruleLines}
        ];
    }
}

PHP;
    }

    /**
     * Parses `'field' => 'rule|rule'` / `'field' => ['rule', ...]` entries.
     *
     * @return array<string, list<string>>
     */
    private function parseValidateRules(string $inner): array
    {
        $rules = [];
        foreach ($this->splitTopLevel($inner) as $entry) {
            if (!preg_match('/^\s*[\'"]([^\'"]+)[\'"]\s*=>\s*(.+?)\s*$/s', $entry, $match)) {
                continue;
            }
            $field = $match[1];
            $raw = trim($match[2]);
            $list = [];
            if (str_starts_with($raw, '[')) {
                $parts = $this->splitTopLevel(substr($raw, 1, strrpos($raw, ']') !== false ? strrpos($raw, ']') - 1 : null));
                foreach ($parts as $part) {
                    $part = trim($part);
                    if ($part !== '') {
                        $list[] = trim($part, " \t'\"");
                    }
                }
            } else {
                foreach (explode('|', trim($raw, " \t'\"")) as $part) {
                    if (trim($part) !== '') {
                        $list[] = trim($part);
                    }
                }
            }
            if ($list !== []) {
                $rules[$field] = $list;
            }
        }

        return $rules;
    }

    private function lineOffset(string $text, int $line): int
    {
        $lines = preg_split('/\R/', $text) ?: [];
        $offset = 0;
        for ($i = 0; $i < $line && isset($lines[$i]); $i++) {
            $offset += strlen($lines[$i]) + 1;
        }

        return $offset;
    }

    private function importInsertLine(string $text): int
    {
        $lines = preg_split('/\R/', $text) ?: [];
        $line = 0;
        foreach ($lines as $index => $content) {
            if (preg_match('/^use\s+[A-Za-z_\\\\][A-Za-z0-9_\\\\]*(?:\s+as\s+[A-Za-z_][A-Za-z0-9_]*)?\s*;/', $content)) {
                $line = $index + 1;
            }
            if (preg_match('/^(namespace|class)\b/', $content) && $line > 0) {
                break;
            }
        }
        if ($line === 0) {
            foreach ($lines as $index => $content) {
                if (preg_match('/^namespace\b/', $content)) {
                    return $index + 2;
                }
            }
        }

        return $line;
    }

    private function isControllerPath(string $path): bool
    {
        if (str_contains(str_replace('\\', '/', $path), '/Http/Controllers/')) {
            return true;
        }
        foreach ($this->symbols->controllers() as $controller) {
            $file = $controller['file'] ?? null;
            if (is_string($file) && (realpath($file) ?: $file) === (realpath($path) ?: $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * File-generation actions for a model file: policy and observer.
     *
     * @return list<array<string, mixed>>
     */
    private function modelActions(string $uri, string $path): array
    {
        unset($uri);
        if ($this->project === null || !is_dir($this->project . '/app')) {
            return [];
        }
        $model = $this->symbols->modelByFile($path);
        if ($model === null) {
            return [];
        }
        $fqcn = null;
        $realPath = realpath($path) ?: $path;
        foreach ($this->symbols->models() as $key => $entry) {
            $file = is_array($entry) ? ($entry['file'] ?? null) : null;
            if (is_string($file) && (realpath($file) ?: $file) === $realPath) {
                $fqcn = (string) $key;
                break;
            }
        }
        if ($fqcn === null) {
            return [];
        }
        $short = Symbols::short($fqcn);
        $text = (string) @file_get_contents($path);
        $actions = [];
        $policyPath = $this->project . '/app/Policies/' . $short . 'Policy.php';
        if (!is_file($policyPath)) {
            $actions[] = $this->createFileAction(
                'Create ' . $short . 'Policy',
                'refactor',
                $policyPath,
                $this->renderPolicy($short, $fqcn)
            );
        }
        $observerPath = $this->project . '/app/Observers/' . $short . 'Observer.php';
        if (!is_file($observerPath)) {
            $actions[] = $this->createFileAction(
                'Create ' . $short . 'Observer',
                'refactor',
                $observerPath,
                $this->renderObserver($short, $fqcn)
            );
        }
        if ($text !== '') {
            $actions = array_merge($actions, $this->relationActions($text, $path, $fqcn, $model));
        }

        return $actions;
    }

    /**
     * Relation stubs for a model: belongsTo from its own `*_id` columns and
     * hasMany for other models pointing at it.
     *
     * @param array<string, mixed> $model
     * @return list<array<string, mixed>>
     */
    private function relationActions(string $text, string $path, string $fqcn, array $model): array
    {
        $actions = [];
        $existing = is_array($model['relations'] ?? null) ? $model['relations'] : [];
        $columns = is_array($model['columns'] ?? null) ? $model['columns'] : [];
        foreach ($columns as $column) {
            $column = (string) $column;
            if (!str_ends_with($column, '_id') || $column === 'id') {
                continue;
            }
            $stem = substr($column, 0, -3);
            if ($stem === '') {
                continue;
            }
            $name = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $stem))));
            if (isset($existing[$name])) {
                continue;
            }
            $related = $this->modelClassForStem($stem);
            if ($related === null || $related === $fqcn) {
                continue;
            }
            $actions[] = $this->insertMethodAction(
                'Add ' . $name . '(): BelongsTo relation',
                $text,
                $path,
                $this->renderRelation($name, 'BelongsTo', $related),
                ['Illuminate\\Database\\Eloquent\\Relations\\BelongsTo', $related]
            );
            if (count($actions) >= 4) {
                break;
            }
        }
        $short = Symbols::short($fqcn);
        foreach ($this->symbols->models() as $otherFqcn => $other) {
            $otherFqcn = (string) $otherFqcn;
            if ($otherFqcn === $fqcn || !is_array($other)) {
                continue;
            }
            $otherColumns = is_array($other['columns'] ?? null) ? $other['columns'] : [];
            $foreignKey = null;
            foreach ($otherColumns as $candidate) {
                $candidate = (string) $candidate;
                if (str_ends_with($candidate, '_id') && strcasecmp(substr($candidate, 0, -3), $short) === 0) {
                    $foreignKey = $candidate;
                    break;
                }
            }
            if ($foreignKey === null) {
                continue;
            }
            $name = (string) ($other['table'] ?? '');
            if ($name === '') {
                $name = lcfirst(Symbols::short($otherFqcn)) . 's';
            }
            if (isset($existing[$name])) {
                continue;
            }
            $actions[] = $this->insertMethodAction(
                'Add ' . $name . '(): HasMany relation',
                $text,
                $path,
                $this->renderRelation($name, 'HasMany', $otherFqcn),
                ['Illuminate\\Database\\Eloquent\\Relations\\HasMany', $otherFqcn]
            );
            if (count($actions) >= 6) {
                break;
            }
        }

        return $actions;
    }

    private function modelClassForStem(string $stem): ?string
    {
        $wanted = strtolower($stem);
        foreach ($this->symbols->models() as $fqcn => $model) {
            $short = strtolower(Symbols::short((string) $fqcn));
            $table = strtolower((string) (is_array($model) ? ($model['table'] ?? '') : ''));
            if ($short === $wanted || $short === $wanted . 's' || $table === $wanted || $table === $wanted . 's') {
                return (string) $fqcn;
            }
        }

        return null;
    }

    private function renderRelation(string $name, string $type, string $related): string
    {
        $relatedShort = Symbols::short($related);

        return <<<PHP
    public function {$name}(): {$type}
    {
        return \$this->{$this->relationMethod($type)}({$relatedShort}::class);
    }
PHP;
    }

    private function relationMethod(string $type): string
    {
        return match ($type) {
            'HasMany' => 'hasMany',
            'HasOne' => 'hasOne',
            'BelongsToMany' => 'belongsToMany',
            default => 'belongsTo',
        };
    }

    /**
     * Action inserting a method before the final closing brace, adding any
     * missing imports.
     *
     * @param list<string> $imports
     * @return array<string, mixed>
     */
    private function insertMethodAction(string $title, string $text, string $path, string $method, array $imports): array
    {
        $uri = 'file://' . $path;
        $lines = preg_split('/\R/', $text) ?: [];
        $braceLine = 0;
        foreach ($lines as $index => $line) {
            if (rtrim($line) === '}') {
                $braceLine = $index;
            }
        }
        $missing = [];
        foreach ($imports as $import) {
            if (!str_contains($text, 'use ' . $import . ';')) {
                $missing[] = 'use ' . $import . ';';
            }
        }
        $edits = [];
        if ($missing !== []) {
            $importLine = $this->importInsertLine($text);
            $edits[] = [
                'range' => [
                    'start' => ['line' => $importLine, 'character' => 0],
                    'end' => ['line' => $importLine, 'character' => 0],
                ],
                'newText' => implode("\n", $missing) . "\n",
            ];
        }
        $edits[] = [
            'range' => [
                'start' => ['line' => $braceLine, 'character' => 0],
                'end' => ['line' => $braceLine, 'character' => 0],
            ],
            'newText' => $method . "\n\n",
        ];

        return [
            'title' => $title,
            'kind' => 'refactor',
            'edit' => ['changes' => [$uri => $edits]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createFileAction(string $title, string $kind, string $filePath, string $content): array
    {
        $fileUri = 'file://' . $filePath;

        return [
            'title' => $title,
            'kind' => $kind,
            'edit' => ['documentChanges' => [
                ['kind' => 'create', 'uri' => $fileUri, 'options' => ['ignoreIfExists' => true]],
                [
                    'textDocument' => ['uri' => $fileUri, 'version' => null],
                    'edits' => [[
                        'range' => [
                            'start' => ['line' => 0, 'character' => 0],
                            'end' => ['line' => 0, 'character' => 0],
                        ],
                        'newText' => $content,
                    ]],
                ],
            ]],
        ];
    }

    private function renderPolicy(string $short, string $fqcn): string
    {
        $model = '\\' . ltrim($fqcn, '\\');

        return <<<PHP
<?php

namespace App\\Policies;

use {$model};
use App\\Models\\User;

class {$short}Policy
{
    public function viewAny(User \$user): bool
    {
        return true;
    }

    public function view(User \$user, {$short} \$model): bool
    {
        return true;
    }

    public function create(User \$user): bool
    {
        return true;
    }

    public function update(User \$user, {$short} \$model): bool
    {
        return true;
    }

    public function delete(User \$user, {$short} \$model): bool
    {
        return true;
    }

    public function restore(User \$user, {$short} \$model): bool
    {
        return true;
    }

    public function forceDelete(User \$user, {$short} \$model): bool
    {
        return true;
    }
}

PHP;
    }

    private function renderObserver(string $short, string $fqcn): string
    {
        $model = '\\' . ltrim($fqcn, '\\');

        return <<<PHP
<?php

namespace App\\Observers;

use {$model};

class {$short}Observer
{
    public function created({$short} \$model): void
    {
    }

    public function updated({$short} \$model): void
    {
    }

    public function deleted({$short} \$model): void
    {
    }

    public function restored({$short} \$model): void
    {
    }

    public function forceDeleted({$short} \$model): void
    {
    }
}

PHP;
    }

    /**
     * Method whose signature/body contains $line.
     *
     * @return array{name:string, startLine:int, openLine:int, bodyStart:int, bodyEnd:int, signature:string}|null
     */
    private function methodAt(string $text, int $line): ?array
    {
        $lines = preg_split('/\R/', $text) ?: [];
        $offset = 0;
        $lineStarts = [];
        foreach ($lines as $index => $content) {
            $lineStarts[$index] = $offset;
            $offset += strlen($content) + 1;
        }
        $candidate = null;
        for ($i = min($line, count($lines) - 1); $i >= 0; $i--) {
            if (preg_match('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $lines[$i], $match)) {
                $candidate = ['name' => $match[1], 'startLine' => $i];
                break;
            }
        }
        if ($candidate === null) {
            return null;
        }
        $startOffset = $lineStarts[$candidate['startLine']] + (int) strpos($lines[$candidate['startLine']], 'function');
        $open = strpos($text, '{', $startOffset);
        if ($open === false) {
            return null;
        }
        $close = $this->matchingBrace($text, $open);
        if ($close === null) {
            return null;
        }
        [$openLine] = $this->positionAt($text, $open);
        $signatureEnd = strrpos(substr($text, $startOffset, $open - $startOffset), ')');
        $signature = $signatureEnd === false ? '' : substr($text, $startOffset, $signatureEnd + 1);

        return [
            'name' => $candidate['name'],
            'startLine' => $candidate['startLine'],
            'openLine' => $openLine,
            'bodyStart' => $open + 1,
            'bodyEnd' => $close,
            'signature' => $signature,
        ];
    }

    /**
     * @param array{name:string, startLine:int, openLine:int, bodyStart:int, bodyEnd:int, signature:string} $method
     * @return array{0:string, 1:array<string, mixed>}|null
     */
    private function modelForMethod(string $text, array $method, string $path): ?array
    {
        if (preg_match_all('/([A-Z][A-Za-z0-9_\\\\]*)\s+\$[A-Za-z_][A-Za-z0-9_]*/', $method['signature'], $matches)) {
            foreach ($matches[1] as $class) {
                $model = $this->symbols->modelFor($class);
                if ($model !== null) {
                    return [$this->canonicalModelClass($class), $model];
                }
            }
        }
        $controllerClass = $this->classFromFile($text, $path);
        if ($controllerClass !== null) {
            $short = Symbols::short($controllerClass);
            if (str_ends_with($short, 'Controller')) {
                $guess = substr($short, 0, -strlen('Controller'));
                $model = $this->symbols->modelFor($guess);
                if ($model !== null) {
                    return [$this->canonicalModelClass($guess), $model];
                }
            }
        }
        // Last resort: the first model referenced in the method body.
        $body = substr($text, $method['bodyStart'], $method['bodyEnd'] - $method['bodyStart']);
        if (preg_match_all('/([A-Z][A-Za-z0-9_\\\\]*)::/', $body, $uses)) {
            foreach (array_unique($uses[1]) as $class) {
                $model = $this->symbols->modelFor($class);
                if ($model !== null) {
                    return [$this->canonicalModelClass($class), $model];
                }
            }
        }

        return null;
    }

    private function controllerPrefix(string $text, string $path): string
    {
        $class = $this->classFromFile($text, $path);
        $short = $class !== null ? Symbols::short($class) : 'Controller';

        return str_ends_with($short, 'Controller') ? substr($short, 0, -strlen('Controller')) : $short;
    }

    private function canonicalModelClass(string $class): string
    {
        $class = ltrim($class, '\\');
        foreach ($this->symbols->models() as $fqcn => $model) {
            if (strcasecmp((string) $fqcn, $class) === 0 || strcasecmp(Symbols::short((string) $fqcn), Symbols::short($class)) === 0) {
                return (string) $fqcn;
            }
        }

        return $class;
    }

    private function classFromFile(string $text, string $path): ?string
    {
        if (preg_match('/\bclass\s+([A-Za-z_][A-Za-z0-9_]*)/', $text, $class)
            && preg_match('/\bnamespace\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*;/', $text, $namespace)) {
            return $namespace[1] . '\\' . $class[1];
        }
        unset($path);

        return null;
    }

    /**
     * Rules derived from the model columns and types.
     *
     * @param array<string, mixed> $model
     * @return array<string, list<string>>
     */
    private function rulesFor(array $model, bool $isUpdate): array
    {
        $columns = is_array($model['columns'] ?? null) ? $model['columns'] : [];
        $types = is_array($model['columnTypes'] ?? null) ? $model['columnTypes'] : [];
        $casts = is_array($model['casts'] ?? null) ? $model['casts'] : [];
        $enumCasts = is_array($model['enumCasts'] ?? null) ? $model['enumCasts'] : [];
        $fillable = is_array($model['fillable'] ?? null) ? $model['fillable'] : [];
        $tables = $this->symbols->tables();
        $rules = [];
        foreach ($columns as $column) {
            $column = (string) $column;
            if (in_array($column, self::SKIP_COLUMNS, true)) {
                continue;
            }
            if ($fillable !== [] && !in_array($column, $fillable, true)) {
                continue;
            }
            $type = strtolower((string) ($types[$column] ?? ''));
            $base = (string) preg_replace('/\(.*/', '', $type);
            $cast = strtolower((string) ($casts[$column] ?? ''));

            if (isset($enumCasts[$column]) && is_string($enumCasts[$column]) && $enumCasts[$column] !== '') {
                $values = [];
                $enum = $this->symbols->enums()[ltrim($enumCasts[$column], '\\')] ?? null;
                if ($enum === null) {
                    foreach ($this->symbols->enums() as $fqcn => $entry) {
                        if (Symbols::short((string) $fqcn) === Symbols::short($enumCasts[$column])) {
                            $enum = $entry;
                            break;
                        }
                    }
                }
                foreach ($enum['cases'] ?? [] as $case) {
                    if (is_array($case) && isset($case['value'])) {
                        $values[] = (string) $case['value'];
                    }
                }
                $rules[$column] = $values === []
                    ? ['required', 'string']
                    : ['required', 'in:' . implode(',', $values)];
                continue;
            }

            $rule = ['required'];
            if (str_contains($column, 'email')) {
                $rule[] = 'email';
            } elseif (str_ends_with($column, '_url') || $column === 'url') {
                $rule[] = 'url';
            } elseif (str_contains($column, 'password')) {
                $rule[] = 'string';
                $rule[] = 'min:8';
            } elseif (str_ends_with($column, '_id')) {
                $rule[] = 'integer';
                $stem = substr($column, 0, -3);
                $tableGuess = $stem === '' ? '' : $stem . 's';
                if ($tableGuess !== '' && ($tables === [] || in_array($tableGuess, $tables, true))) {
                    $rule[] = 'exists:' . $tableGuess . ',id';
                }
            } elseif ($cast !== '' && str_contains($cast, 'datetime')) {
                $rule[] = 'date';
            } elseif ($cast !== '' && str_contains($cast, 'boolean')) {
                $rule[] = 'boolean';
            } else {
                $rule[] = match ($base) {
                    'int', 'integer', 'bigint', 'smallint', 'tinyint', 'mediumint' => 'integer',
                    'decimal', 'float', 'double', 'real' => 'numeric',
                    'bool', 'boolean' => 'boolean',
                    'date', 'datetime', 'timestamp' => 'date',
                    'json', 'jsonb' => 'array',
                    default => 'string',
                };
                if (preg_match('/varchar\((\d+)\)/', $type, $length)) {
                    $rule[] = 'max:' . $length[1];
                }
            }
            if ($isUpdate) {
                $required = array_search('required', $rule, true);
                if ($required !== false) {
                    $rule[$required] = 'sometimes';
                } else {
                    $rule[] = 'sometimes';
                }
            }
            $rules[$column] = $rule;
        }

        return $rules;
    }

    /**
     * @param array{0:int, 1:int} $position
     */
    private function positionAt(string $text, int $offset): array
    {
        $before = substr($text, 0, max(0, $offset));
        $line = substr_count($before, "\n");
        $last = strrpos($before, "\n");

        return [$line, $last === false ? strlen($before) : strlen($before) - $last - 1];
    }

    private function matchingBrace(string $text, int $open): ?int
    {
        $depth = 0;
        $length = strlen($text);
        for ($i = $open; $i < $length; $i++) {
            $ch = $text[$i];
            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Existing `$request->validate([...])` (or Validator::make) in the method.
     *
     * @param array{bodyStart:int, bodyEnd:int} $method
     * @return array{inner:string, closeLine:int, indent:string}|null
     */
    private function validateBlock(string $text, array $method, string $requestVar = 'request'): ?array
    {
        $body = substr($text, $method['bodyStart'], $method['bodyEnd'] - $method['bodyStart']);
        if (!preg_match('/\$' . preg_quote($requestVar, '/') . '\s*->\s*validate\s*\(\s*\[/', $body, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $statementStart = $method['bodyStart'] + (int) $match[0][1];
        $open = $statementStart + strlen((string) $match[0][0]) - 1;
        $close = $this->matchBracket($text, $open);
        if ($close === null) {
            return null;
        }
        $statementEnd = $close + 1;
        $length = strlen($text);
        while ($statementEnd < $length && ctype_space($text[$statementEnd])) {
            $statementEnd++;
        }
        if (($text[$statementEnd] ?? '') === ')') {
            $statementEnd++;
            while ($statementEnd < $length && ctype_space($text[$statementEnd])) {
                $statementEnd++;
            }
            if (($text[$statementEnd] ?? '') === ';') {
                $statementEnd++;
            }
        }
        $inner = substr($text, $open + 1, $close - $open - 1);
        [$closeLine] = $this->positionAt($text, $close);
        $indent = '';
        $lines = preg_split('/\R/', $inner) ?: [];
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $indent = (string) (preg_match('/^\s*/', $line, $m) ? $m[0] : '');
                break;
            }
        }

        return [
            'inner' => $inner,
            'closeLine' => $closeLine,
            'indent' => $indent,
            'open' => $open,
            'close' => $close,
            'statementStart' => $statementStart,
            'statementEnd' => $statementEnd,
        ];
    }

    private function matchBracket(string $text, int $open): ?int
    {
        $openChar = $text[$open] ?? '';
        $closeChar = $openChar === '[' ? ']' : ($openChar === '(' ? ')' : ($openChar === '{' ? '}' : ''));
        if ($closeChar === '') {
            return null;
        }
        $depth = 0;
        $length = strlen($text);
        $quote = null;
        for ($i = $open; $i < $length; $i++) {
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
                continue;
            }
            if ($ch === $openChar) {
                $depth++;
            } elseif ($ch === $closeChar) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function existingKeys(string $inner): array
    {
        $keys = [];
        foreach ($this->splitTopLevel($inner) as $entry) {
            if (preg_match('/^\s*[\'"]([^\'"]+)[\'"]\s*=>/', $entry, $match)) {
                $keys[] = $match[1];
            }
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function splitTopLevel(string $value): array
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
            } elseif ($ch === '[' || $ch === '(' || $ch === '{') {
                $depth++;
            } elseif (($ch === ']' || $ch === ')' || $ch === '}') && $depth > 0) {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        if (trim($current) !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    /**
     * @param array<string, list<string>> $rules
     */
    private function renderRules(array $rules, string $indent): string
    {
        $lines = [];
        foreach ($rules as $field => $list) {
            $lines[] = $indent . "'" . $field . "' => '" . implode('|', $list) . "',";
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<string> $lines
     * @param array{openLine:int} $method
     */
    private function bodyIndent(array $lines, array $method): string
    {
        $methodLine = $lines[$method['openLine']] ?? '';
        $base = (string) (preg_match('/^\s*/', $methodLine, $m) ? $m[0] : '');
        for ($i = $method['openLine'] + 1; $i < count($lines); $i++) {
            $line = $lines[$i];
            if (trim($line) === '') {
                continue;
            }
            $indent = (string) (preg_match('/^\s*/', $line, $m) ? $m[0] : '');

            return strlen($indent) > strlen($base) ? $indent : $base . '    ';
        }

        return $base . '    ';
    }
}
