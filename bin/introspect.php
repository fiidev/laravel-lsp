<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;

$project = $argv[1] ?? getcwd();
$project = rtrim(realpath($project) ?: $project, '/');

if (!is_file($project . '/vendor/autoload.php')) {
    fwrite(STDERR, "vendor/autoload.php not found in {$project}\n");
    exit(1);
}

require $project . '/vendor/autoload.php';

$app = require $project . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

function docSummary(string|false $doc): string
{
    if ($doc === false || $doc === '') {
        return '';
    }
    $doc = preg_replace('/^\/\*\*|\*\/$/m', '', $doc);
    $lines = [];
    foreach (preg_split('/\R/', $doc) ?: [] as $line) {
        $line = trim(preg_replace('/^\s*\*\s?/', '', $line) ?? '');
        if ($line === '' || str_starts_with($line, '@')) {
            continue;
        }
        $lines[] = $line;
        if (count($lines) >= 2) {
            break;
        }
    }

    return trim(implode(' ', $lines));
}

function methodInfo(ReflectionMethod $method): array
{
    $params = [];
    foreach ($method->getParameters() as $param) {
        $text = $param->hasType() ? $param->getType() . ' ' : '';
        $text .= $param->isVariadic() ? '...' : '';
        $text .= '$' . $param->getName();
        if ($param->isOptional() && !$param->isVariadic()) {
            $text .= $param->isDefaultValueAvailable()
                ? ' = ' . var_export($param->getDefaultValue(), true)
                : ' = null';
        }
        $params[] = $text;
    }
    $return = $method->hasReturnType() ? ': ' . $method->getReturnType() : '';

    return [
        'name' => $method->getName(),
        'signature' => ($method->isStatic() ? 'static ' : '')
            . $method->getName() . '(' . implode(', ', $params) . ')' . $return,
        'declaring' => $method->getDeclaringClass()->getName(),
        'summary' => docSummary($method->getDocComment()),
        'file' => $method->getFileName() ?: null,
        'line' => $method->getStartLine() ?: null,
    ];
}

function validationPairs(string $block, array &$fields, array &$rules): void
{
    if (!preg_match_all('/[\'"]([A-Za-z0-9_.*\[\]]+)[\'"]\s*=>\s*(?:\[(.*?)\]|[\'"]([^\'"]*)[\'"])/s', $block, $matches, PREG_SET_ORDER)) {
        return;
    }
    foreach ($matches as $match) {
        $field = $match[1];
        $fields[] = $field;
        if (($match[2] ?? '') !== '') {
            preg_match_all('/[\'"]([^\'"]+)[\'"]/', $match[2], $inner);
            $rules[$field] = implode('|', $inner[1]);
        } else {
            $rules[$field] = $match[3] ?? '';
        }
    }
}

function flattenTranslations(array $values, string $prefix = ''): array
{
    $flat = [];
    foreach ($values as $key => $value) {
        $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
        if (is_array($value)) {
            $flat += flattenTranslations($value, $path);
        } else {
            $flat[$path] = true;
        }
    }

    return $flat;
}

$out = ['project' => $project, 'models' => [], 'controllers' => [], 'facades' => [], 'routes' => [], 'endpoints' => [], 'config' => [], 'views' => [], 'env' => [], 'requests' => [], 'formRequests' => [], 'translations' => [], 'policies' => [], 'enums' => [], 'factories' => [], 'viewData' => []];

$modelDir = $project . '/app/Models';
$lint = static function (string $file): bool {
    $lines = [];
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $lines, $code);

    return $code === 0 && str_contains(implode("\n", $lines), 'No syntax errors detected');
};

foreach (glob($modelDir . '/*.php') ?: [] as $file) {
    if (!$lint($file)) {
        fwrite(STDERR, 'skip (syntax): ' . $file . PHP_EOL);
        continue;
    }
    $class = 'App\\Models\\' . basename($file, '.php');
    if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
        continue;
    }
    $ref = new ReflectionClass($class);
    if ($ref->isAbstract()) {
        continue;
    }
    $model = new $class();
    $entry = [
        'table' => null,
        'file' => $ref->getFileName(),
        'line' => $ref->getStartLine(),
        'columns' => [],
        'columnTypes' => [],
        'fillable' => [],
        'casts' => [],
        'enumCasts' => [],
        'relations' => [],
        'accessors' => [],
        'methods' => [],
    ];

    try {
        $entry['fillable'] = $model->getFillable();
        $entry['casts'] = $model->getCasts();
    } catch (Throwable) {
    }

    foreach ($entry['casts'] as $column => $cast) {
        if (!is_string($cast)) {
            continue;
        }
        $castClass = ltrim($cast, '\\');
        if (str_contains($castClass, '\\') && enum_exists($castClass)) {
            $cases = [];
            foreach ($castClass::cases() as $case) {
                $cases[] = [
                    'name' => $case->name,
                    'value' => $case instanceof BackedEnum ? $case->value : $case->name,
                ];
            }
            $entry['enumCasts'][$column] = ['class' => $castClass, 'cases' => $cases];
        }
    }

    try {
        $entry['table'] = $model->getTable();
    } catch (Throwable) {
    }

    try {
        if ($entry['table']) {
            $entry['columns'] = Schema::getColumnListing($entry['table']);
            if (method_exists(Schema::getFacadeRoot(), 'getColumns')) {
                foreach (Schema::getColumns($entry['table']) as $column) {
                    $entry['columnTypes'][$column['name']] = $column['type'];
                }
            }
        }
    } catch (Throwable) {
    }

    foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
            continue;
        }
        if ($method->getDeclaringClass()->getName() !== $class) {
            continue;
        }
        try {
            $relation = $model->{$method->getName()}();
            if ($relation instanceof Relation) {
                $entry['relations'][$method->getName()] = [
                    'type' => (new ReflectionClass($relation))->getShortName(),
                    'related' => get_class($relation->getRelated()),
                    'file' => $method->getFileName() ?: null,
                    'line' => $method->getStartLine() ?: null,
                ];
            }
        } catch (Throwable) {
        }
    }

    foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->getDeclaringClass()->getName() !== $class) {
            continue;
        }
        if (preg_match('/^get([A-Z][A-Za-z0-9]*)Attribute$/', $method->getName(), $accessor)) {
            $entry['accessors'][lcfirst($accessor[1])] = [
                'file' => $method->getFileName() ?: null,
                'line' => $method->getStartLine() ?: null,
                'type' => $method->hasReturnType() ? (string) $method->getReturnType() : null,
            ];
        }
    }

    $seen = [];
    foreach ([EloquentBuilder::class, QueryBuilder::class] as $builderClass) {
        foreach ((new ReflectionClass($builderClass))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || isset($seen[$method->getName()])) {
                continue;
            }
            $seen[$method->getName()] = true;
            $entry['methods'][] = methodInfo($method);
        }
    }
    foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->isConstructor() || isset($seen[$method->getName()])) {
            continue;
        }
        $seen[$method->getName()] = true;
        $entry['methods'][] = methodInfo($method);
    }

    $out['models'][$class] = $entry;
}

// Controllers, for route targets and method completion.
$controllerDir = $project . '/app/Http/Controllers';
if (is_dir($controllerDir)) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($controllerDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php') || !$lint($file->getPathname())) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($project . '/app') + 1);
        $class = 'App\\' . str_replace(['/', '.php'], ['\\', ''], $relative);
        if (!class_exists($class)) {
            continue;
        }
        $ref = new ReflectionClass($class);
        if ($ref->isAbstract()) {
            continue;
        }
        $entry = ['file' => $ref->getFileName(), 'methods' => []];
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->getDeclaringClass()->getName() !== $class) {
                continue;
            }
            $entry['methods'][] = methodInfo($method);

            $request = ['fields' => [], 'rules' => [], 'formRequest' => null];
            $source = file($file->getPathname()) ?: [];
            $body = implode('', array_slice($source, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
            if (preg_match_all('/validate\(\s*\[(.*?)\]\s*\)/s', $body, $blocks)) {
                foreach ($blocks[1] as $block) {
                    validationPairs($block, $request['fields'], $request['rules']);
                }
            }
            if (preg_match_all('/\$request->(?:input|get|post|has|filled|string|integer|boolean|date|array)\(\s*[\'"]([A-Za-z0-9_.*]+)[\'"]/', $body, $used)) {
                $request['fields'] = array_merge($request['fields'], $used[1]);
            }
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof ReflectionNamedType && !$type->isBuiltin() && str_contains($type->getName(), 'Request')) {
                    $request['formRequest'] = $type->getName();
                }
            }
            $request['fields'] = array_values(array_unique($request['fields']));
            $out['requests'][$class . '@' . $method->getName()] = $request;
        }
        $out['controllers'][$class] = $entry;
    }
}

// FormRequest rules, for field and rule completion.
$requestDir = $project . '/app/Http/Requests';
if (is_dir($requestDir)) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($requestDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php') || !$lint($file->getPathname())) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($project . '/app') + 1);
        $class = 'App\\' . str_replace(['/', '.php'], ['\\', ''], $relative);
        if (!class_exists($class)) {
            continue;
        }
        $ref = new ReflectionClass($class);
        if (!$ref->hasMethod('rules')) {
            continue;
        }
        $method = $ref->getMethod('rules');
        $source = file($file->getPathname()) ?: [];
        $body = implode('', array_slice($source, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $fields = [];
        $rules = [];
        validationPairs($body, $fields, $rules);
        $out['formRequests'][$class] = [
            'file' => $ref->getFileName(),
            'fields' => array_values(array_unique($fields)),
            'rules' => $rules,
        ];
    }
}

$facadeDir = $project . '/vendor/laravel/framework/src/Illuminate/Support/Facades';
foreach (glob($facadeDir . '/*.php') ?: [] as $file) {
    $short = basename($file, '.php');
    $class = 'Illuminate\\Support\\Facades\\' . $short;
    if (!class_exists($class) || !is_subclass_of($class, Facade::class)) {
        continue;
    }
    try {
        $root = $class::getFacadeRoot();
    } catch (Throwable) {
        continue;
    }
    if (!$root) {
        continue;
    }
    $methods = [];
    $seen = [];
    $collect = static function (object $target, string $via) use (&$methods, &$seen): void {
        foreach ((new ReflectionClass($target))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || isset($seen[$method->getName()])) {
                continue;
            }
            $seen[$method->getName()] = true;
            $info = methodInfo($method);
            $info['via'] = $via;
            $methods[] = $info;
        }
    };

    $collect($root, get_class($root));

    // Managers forward through __call (Cache::get -> store()->get).
    if (method_exists($root, '__call')) {
        foreach (['driver', 'store', 'connection', 'disk', 'channel', 'queue', 'mailer', 'broker', 'schema'] as $resolver) {
            if (!method_exists($root, $resolver)) {
                continue;
            }
            try {
                $target = $root->{$resolver}();
            } catch (Throwable) {
                continue;
            }
            if (is_object($target)) {
                $collect($target, get_class($target));
            }
        }
    }

    $out['facades'][$short] = ['root' => get_class($root), 'methods' => $methods];
}

// Routes by name.
try {
    foreach (Illuminate\Support\Facades\Route::getRoutes() as $route) {
        $name = $route->getName() ?: '';
        $action = $route->getActionName();
        $file = null;
        $line = null;
        if (is_string($action) && str_contains($action, '@')) {
            [$controller, $method] = explode('@', $action, 2);
            try {
                if (class_exists($controller)) {
                    $reflection = new ReflectionMethod($controller, $method);
                    $file = $reflection->getFileName() ?: null;
                    $line = $reflection->getStartLine() ?: null;
                }
            } catch (Throwable) {
            }
        }
        $entry = [
            'name' => $name,
            'uri' => $route->uri(),
            'methods' => array_values(array_diff($route->methods(), ['HEAD'])),
            'action' => $action,
            'file' => $file,
            'line' => $line,
            'middleware' => array_values(array_filter($route->gatherMiddleware(), 'is_string')),
        ];
        $out['endpoints'][] = $entry;
        if ($name !== '') {
            $out['routes'][$name] = $entry;
        }
    }
} catch (Throwable) {
}

// Where each route is registered, for reverse navigation.
foreach (glob($project . '/routes/*.php') ?: [] as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
        if (preg_match('/Route::(get|post|put|patch|delete|options|any)\(\s*[\'"]([^\'"]+)[\'"]/', $line, $match)) {
            $verb = strtoupper($match[1] === 'any' ? 'GET' : $match[1]);
            $uri = trim($match[2], '/');
            foreach ($out['endpoints'] as &$endpoint) {
                if (empty($endpoint['routeFile']) && $endpoint['uri'] === $uri && in_array($verb, $endpoint['methods'], true)) {
                    $endpoint['routeFile'] = $file;
                    $endpoint['routeLine'] = $index + 1;
                }
            }
            unset($endpoint);
        }
        if (preg_match('/\[\s*([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::class\s*,\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*\]/', $line, $match)) {
            $action = $match[1] . '@' . $match[2];
            foreach ($out['endpoints'] as &$endpoint) {
                if (empty($endpoint['routeFile']) && str_ends_with((string) ($endpoint['action'] ?? ''), $action)) {
                    $endpoint['routeFile'] = $file;
                    $endpoint['routeLine'] = $index + 1;
                }
            }
            unset($endpoint);
        }
        if (preg_match('/[\'"]([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)@([A-Za-z0-9_]+)[\'"]/', $line, $match)) {
            $action = $match[1] . '@' . $match[2];
            foreach ($out['endpoints'] as &$endpoint) {
                if (empty($endpoint['routeFile']) && str_ends_with((string) ($endpoint['action'] ?? ''), $action)) {
                    $endpoint['routeFile'] = $file;
                    $endpoint['routeLine'] = $index + 1;
                }
            }
            unset($endpoint);
        }
        if (preg_match('/->name\(\s*[\'"]([^\'"]+)[\'"]/', $line, $match) && isset($out['routes'][$match[1]])) {
            $out['routes'][$match[1]]['routeFile'] = $file;
            $out['routes'][$match[1]]['routeLine'] = $index + 1;
            foreach ($out['endpoints'] as &$endpoint) {
                if (($endpoint['name'] ?? '') === $match[1]) {
                    $endpoint['routeFile'] = $file;
                    $endpoint['routeLine'] = $index + 1;
                }
            }
            unset($endpoint);
        }
    }
}

// Every config key, branches and leaves, each pointing at its config file.
try {
    $walk = static function (array $values, string $prefix) use (&$walk, &$out, $project): void {
        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            $top = explode('.', $path, 2)[0];
            $file = $project . '/config/' . $top . '.php';
            $out['config'][$path] = [
                'file' => is_file($file) ? $file : null,
                'leaf' => !is_array($value),
            ];
            if (is_array($value)) {
                $walk($value, $path);
            }
        }
    };
    $walk($app['config']->all(), '');
} catch (Throwable) {
}

// Blade views by dotted name.
$viewDir = $project . '/resources/views';
if (is_dir($viewDir)) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || !str_ends_with($file->getFilename(), '.blade.php')) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($viewDir) + 1);
        $name = str_replace(['/', '.blade.php'], ['.', ''], $relative);
        $out['views'][$name] = $file->getPathname();
    }
}

// Environment keys.
foreach (['.env', '.env.example'] as $envFile) {
    $path = $project . '/' . $envFile;
    if (!is_file($path)) {
        continue;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^([A-Z][A-Z0-9_]*)=/', $line, $match)) {
            $out['env'][$match[1]] = true;
        }
    }
}

// Translation keys by dotted name.
foreach ([$project . '/lang', $project . '/resources/lang'] as $langDir) {
    if (!is_dir($langDir)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($langDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $name = $file->getFilename();
        if (str_ends_with($name, '.php')) {
            try {
                $values = require $file->getPathname();
            } catch (Throwable) {
                continue;
            }
            if (is_array($values)) {
                foreach (array_keys(flattenTranslations($values)) as $key) {
                    $out['translations'][(string) $key] = $file->getPathname();
                }
            }
        } elseif (str_ends_with($name, '.json')) {
            $values = json_decode((string) file_get_contents($file->getPathname()), true);
            if (is_array($values)) {
                foreach (array_keys($values) as $key) {
                    $out['translations'][(string) $key] = $file->getPathname();
                }
            }
        }
    }
}

// Policies: abilities and the model they guard.
$policyDir = $project . '/app/Policies';
foreach (glob($policyDir . '/*.php') ?: [] as $file) {
    if (!$lint($file)) {
        continue;
    }
    $class = 'App\\Policies\\' . basename($file, '.php');
    if (!class_exists($class)) {
        continue;
    }
    $ref = new ReflectionClass($class);
    if ($ref->isAbstract()) {
        continue;
    }
    $base = (string) preg_replace('/Policy$/', '', $ref->getShortName());
    $entry = ['file' => $ref->getFileName(), 'model' => null, 'methods' => []];
    $candidate = 'App\\Models\\' . $base;
    if (class_exists($candidate)) {
        $entry['model'] = $candidate;
    }
    foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->isConstructor() || $method->getDeclaringClass()->getName() !== $class) {
            continue;
        }
        $entry['methods'][] = methodInfo($method);
    }
    $out['policies'][$class] = $entry;
}

// Factories and their states, by the model they build.
$factoryDir = $project . '/database/factories';
if (is_dir($factoryDir)) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($factoryDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php') || !$lint($file->getPathname())) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($factoryDir) + 1);
        $class = 'Database\\Factories\\' . str_replace(['/', '.php'], ['\\', ''], $relative);
        if (!class_exists($class)) {
            continue;
        }
        $ref = new ReflectionClass($class);
        if ($ref->isAbstract()) {
            continue;
        }
        $model = null;
        try {
            $instance = $ref->newInstance();
            if (method_exists($instance, 'modelName')) {
                $model = $instance->modelName();
            }
        } catch (Throwable) {
        }
        if (!is_string($model) || $model === '') {
            $guess = 'App\\Models\\' . (string) preg_replace('/Factory$/', '', $ref->getShortName());
            if (class_exists($guess)) {
                $model = $guess;
            }
        }
        if ($model === null) {
            continue;
        }
        $methods = [];
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->getDeclaringClass()->getName() !== $class) {
                continue;
            }
            $methods[] = methodInfo($method);
        }
        $out['factories'][$model] = ['class' => $class, 'file' => $ref->getFileName(), 'methods' => $methods];
    }
}

// Enums, from app/Enums and from every enum cast.
$enumDir = $project . '/app/Enums';
if (is_dir($enumDir)) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($enumDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php') || !$lint($file->getPathname())) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($project . '/app') + 1);
        $class = 'App\\' . str_replace(['/', '.php'], ['\\', ''], $relative);
        if (!enum_exists($class)) {
            continue;
        }
        $cases = [];
        foreach ($class::cases() as $case) {
            $cases[] = ['name' => $case->name, 'value' => $case instanceof BackedEnum ? $case->value : $case->name];
        }
        $out['enums'][$class] = ['file' => (new ReflectionEnum($class))->getFileName(), 'cases' => $cases];
    }
}
foreach ($out['models'] as $model) {
    foreach ($model['enumCasts'] ?? [] as $enum) {
        $out['enums'][$enum['class']] ??= ['file' => null, 'cases' => $enum['cases']];
    }
}

// Variables each Blade view receives from view('name', [...]).
$appDir = $project . '/app';
if (is_dir($appDir)) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        if (!str_contains($source, 'view(')) {
            continue;
        }
        if (preg_match_all('/view\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*\[(.*?)\]\s*\)/s', $source, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $keys = [];
                if (preg_match_all('/[\'"]([A-Za-z0-9_]+)[\'"]\s*=>/', $match[2], $keyMatch)) {
                    $keys = $keyMatch[1];
                }
                if (preg_match_all('/compact\(\s*([^)]*)\)/', $match[2], $compact)) {
                    foreach ($compact[1] as $list) {
                        if (preg_match_all('/[\'"]([A-Za-z0-9_]+)[\'"]/', $list, $names)) {
                            $keys = array_merge($keys, $names[1]);
                        }
                    }
                }
                foreach (array_unique($keys) as $key) {
                    $out['viewData'][$match[1]][$key] = true;
                }
            }
        }
    }
}
foreach ($out['viewData'] as $name => $keys) {
    $out['viewData'][$name] = array_keys($keys);
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
