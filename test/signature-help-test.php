<?php

declare(strict_types=1);

require __DIR__ . '/../src/Symbols.php';
require __DIR__ . '/../src/SignatureHelp.php';

use LaravelLsp\SignatureHelp;
use LaravelLsp\Symbols;

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$symbolsFile = sys_get_temp_dir() . '/laravel-lsp-signature-symbols.json';
file_put_contents($symbolsFile, json_encode([
    'project' => '/tmp/fake',
    'models' => [
        'App\\Models\\User' => [
            'table' => 'users', 'file' => '/tmp/fake/app/Models/User.php', 'line' => 10,
            'columns' => ['id', 'email'], 'columnTypes' => ['id' => 'integer', 'email' => 'varchar'],
            'casts' => [], 'enumCasts' => [], 'relations' => [], 'accessors' => [],
            'methods' => [
                [
                    'name' => 'where',
                    'signature' => 'where($column, $operator = null, $value = null, $boolean = \'and\'): \\Illuminate\\Database\\Eloquent\\Builder',
                    'declaring' => 'Illuminate\\Database\\Eloquent\\Builder',
                    'summary' => 'Add a basic where clause to the query.',
                    'file' => '/tmp/fake/vendor/Builder.php',
                    'line' => 320,
                ],
                [
                    'name' => 'save',
                    'signature' => 'save(array $options = []): bool',
                    'declaring' => 'Illuminate\\Database\\Eloquent\\Model',
                    'summary' => 'Save the model to the database.',
                    'file' => '/tmp/fake/vendor/Model.php',
                    'line' => 1200,
                ],
                [
                    'name' => 'find',
                    'signature' => 'static find(mixed $id, array|string $columns = [\'*\']): ?\\App\\Models\\User',
                    'declaring' => 'Illuminate\\Database\\Eloquent\\Builder',
                    'summary' => 'Find a model by its primary key.',
                    'file' => null,
                    'line' => null,
                ],
                [
                    'name' => 'update',
                    'signature' => 'update(array $attributes = [], array $options = []): bool',
                    'declaring' => 'Illuminate\\Database\\Eloquent\\Model',
                    'summary' => 'Update the model in the database.',
                    'file' => null,
                    'line' => null,
                ],
            ],
        ],
    ],
    'facades' => [
        'Route' => [
            'methods' => [
                [
                    'name' => 'get',
                    'signature' => 'get(string $uri, array|string|callable|null $action = null): \\Illuminate\\Routing\\Route',
                    'declaring' => 'Illuminate\\Support\\Facades\\Route',
                    'summary' => 'Register a new GET route with the router.',
                    'file' => null,
                    'line' => null,
                ],
            ],
        ],
        'Cache' => [
            'methods' => [
                [
                    'name' => 'get',
                    'signature' => 'get(string $key, mixed $default = null): mixed',
                    'declaring' => 'Illuminate\\Support\\Facades\\Cache',
                    'summary' => 'Get an item from the cache.',
                    'file' => null,
                    'line' => null,
                ],
            ],
        ],
    ],
    'routes' => [], 'endpoints' => [], 'controllers' => [], 'config' => [], 'views' => [],
], JSON_UNESCAPED_SLASHES));

$symbols = new Symbols($symbolsFile);
$help = new SignatureHelp($symbols, '/tmp/fake');

$failures = [];

function check(string $name, bool $ok): void
{
    global $failures;
    if (!$ok) {
        $failures[] = $name;
        echo "FAIL: {$name}\n";
    }
}

/**
 * @return array{0: string, 1: int, 2: int}
 */
function at(string $marked): array
{
    $offset = strpos($marked, '|');
    if ($offset === false) {
        $offset = strlen($marked);
    }
    $before = substr($marked, 0, $offset);
    $line = substr_count($before, "\n");
    $nl = strrpos($before, "\n");
    $character = $nl === false ? strlen($before) : strlen($before) - $nl - 1;
    $text = substr($marked, 0, $offset) . substr($marked, $offset + 1);

    return [$text, $line, $character];
}

/**
 * @param array<string, mixed>|null $result
 */
function signatures(?array $result): ?array
{
    if ($result === null) {
        return null;
    }
    if (!isset($result['signatures'], $result['activeSignature'], $result['activeParameter'])) {
        return null;
    }
    if (!is_array($result['signatures']) || $result['signatures'] === []) {
        return null;
    }
    if (!is_int($result['activeSignature']) || !is_int($result['activeParameter'])) {
        return null;
    }

    return $result;
}

/**
 * @param array<string, mixed> $result
 */
function shapeOk(array $result): bool
{
    if (count($result['signatures']) > 3) {
        return false;
    }
    foreach ($result['signatures'] as $sig) {
        if (!is_array($sig) || !isset($sig['label'], $sig['parameters']) || !is_string($sig['label'])) {
            return false;
        }
        if (!isset($sig['documentation']['kind'], $sig['documentation']['value'])) {
            return false;
        }
        if ($sig['documentation']['kind'] !== 'markdown' || !is_string($sig['documentation']['value'])) {
            return false;
        }
        if (!is_array($sig['parameters'])) {
            return false;
        }
        foreach ($sig['parameters'] as $param) {
            if (!is_array($param) || !isset($param['label']) || !is_string($param['label'])) {
                return false;
            }
            if ($param['label'] === '' || !str_contains($sig['label'], $param['label'])) {
                return false;
            }
        }
    }

    return true;
}

function firstLabel(?array $result): string
{
    if ($result === null || !isset($result['signatures'][0]['label']) || !is_string($result['signatures'][0]['label'])) {
        return '';
    }

    return $result['signatures'][0]['label'];
}

// Helper: config() start
[$text, $line, $char] = at('<?php config(|');
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('config start shows signature', $r !== null && str_contains(firstLabel($r), 'config(') && $r['activeParameter'] === 0 && shapeOk($r));
check('config documentation is markdown', $r !== null && str_contains((string) $r['signatures'][0]['documentation']['value'], 'configuration'));

// Helper: view with array arg and nested comma must not advance parameter
[$text, $line, $char] = at("<?php\nview('home', ['a' => 1, 'b' => 2|");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('view ignores commas inside array', $r !== null && str_contains(firstLabel($r), 'view(') && $r['activeParameter'] === 1 && shapeOk($r));

// Helper: after first comma -> 1, after second -> 2
[$text, $line, $char] = at("<?php route('home', |");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('route after first comma', $r !== null && str_contains(firstLabel($r), 'route(') && $r['activeParameter'] === 1 && shapeOk($r));

[$text, $line, $char] = at("<?php __('.messages.welcome', [], |");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('__ after second comma', $r !== null && str_contains(firstLabel($r), '__(') && $r['activeParameter'] === 2 && shapeOk($r));
check('__ has 3 parameters', $r !== null && count($r['signatures'][0]['parameters']) === 3);

// Nested call: innermost route wins
[$text, $line, $char] = at("<?php view('home', ['x' => route('home'|");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('nested route call', $r !== null && str_contains(firstLabel($r), 'route(') && $r['activeParameter'] === 0 && shapeOk($r));

// Nested call with comma -> activeParameter 1
[$text, $line, $char] = at("<?php view('home', ['x' => route('home', |");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('nested route after comma', $r !== null && str_contains(firstLabel($r), 'route(') && $r['activeParameter'] === 1 && shapeOk($r));

// Non-call paren inside a call: walk outward to nearest call
[$text, $line, $char] = at("<?php view('home', array(1, 2|");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('array( inside view walks outward', $r !== null && str_contains(firstLabel($r), 'view(') && $r['activeParameter'] === 1 && shapeOk($r));

// if (...) is not a call
[$text, $line, $char] = at('<?php if (config(\'a\') && |');
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('if after closed call returns null', $r === null);

// Static model call from methodsFor
[$text, $line, $char] = at("<?php User::where('email', |");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('User::where signature', $r !== null && str_contains(firstLabel($r), 'where(') && $r['activeParameter'] === 1 && shapeOk($r));
check('User::where params', $r !== null && count($r['signatures'][0]['parameters']) === 4 && $r['signatures'][0]['parameters'][0]['label'] === '$column');
check('User::where documentation', $r !== null && str_contains((string) $r['signatures'][0]['documentation']['value'], 'where clause'));
check('User::where source in docs', $r !== null && str_contains((string) $r['signatures'][0]['documentation']['value'], 'Illuminate\\Database\\Eloquent\\Builder'));

// FQCN static call
[$text, $line, $char] = at("<?php \\App\\Models\\User::find(1, |");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('FQCN static call', $r !== null && str_contains(firstLabel($r), 'find(') && $r['activeParameter'] === 1 && shapeOk($r));
check('find return type contains quote default param', $r !== null && $r['signatures'][0]['parameters'][1]['label'] === "array|string \$columns = ['*']");

// Facade static call
[$text, $line, $char] = at("<?php Route::get('home', |");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('Route::get signature', $r !== null && str_contains(firstLabel($r), 'get(') && $r['activeParameter'] === 1 && shapeOk($r));

// Instance: new Model
[$text, $line, $char] = at("<?php\n\$user = new User();\n\$user->save(|");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('new User instance save', $r !== null && str_contains(firstLabel($r), 'save(') && $r['activeParameter'] === 0 && shapeOk($r));

// Instance: static assignment
[$text, $line, $char] = at("<?php\n\$user = User::find(1);\n\$user->update([], |");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('assigned User instance update', $r !== null && str_contains(firstLabel($r), 'update(') && $r['activeParameter'] === 1 && shapeOk($r));

// Instance: @var docblock
[$text, $line, $char] = at("<?php\n/** @var \\App\\Models\\User \$user */\n\$user->save(|");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('@var instance save', $r !== null && str_contains(firstLabel($r), 'save(') && shapeOk($r));

// Instance: parameter type hint
[$text, $line, $char] = at("<?php\nfunction handle(User \$user) {\n    \$user->save(|");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('parameter type hint save', $r !== null && str_contains(firstLabel($r), 'save(') && shapeOk($r));

// Instance: $this inside a model class
$modelFile = sys_get_temp_dir() . '/laravel-lsp-signature-User.php';
[$text, $line, $char] = at("<?php\nnamespace App\\Models;\nclass User {\n    public function persist() {\n        \$this->save(|");
$r = signatures($help->help($text, $modelFile, $line, $char));
check('$this instance save', $r !== null && str_contains(firstLabel($r), 'save(') && shapeOk($r));

// Unknown method / unknown receiver -> null
[$text, $line, $char] = at('<?php User::nope(');
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('unknown method returns null', $r === null);

[$text, $line, $char] = at('<?php $stranger->save(');
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('unknown receiver returns null', $r === null);

// Plain code / no call
[$text, $line, $char] = at('<?php $x = 1 + 2;|');
check('plain code returns null', $help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char) === null);

[$text, $line, $char] = at('<?php config("a")|');
check('closed call returns null', $help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char) === null);

// Strings and comments must not be treated as calls
[$text, $line, $char] = at("<?php\n// config(\n\$x = 1;|");
check('comment call ignored', $help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char) === null);

[$text, $line, $char] = at("<?php\n\$s = \"config(1, 2\";|");
check('string call ignored', $help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char) === null);

// Comma inside nested call/string ignored
[$text, $line, $char] = at("<?php collect([1, 2, 3|");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('array literal commas ignored', $r !== null && str_contains(firstLabel($r), 'collect(') && $r['activeParameter'] === 0 && shapeOk($r));

[$text, $line, $char] = at("<?php config('a,b', |");
$r = signatures($help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char));
check('comma inside string ignored', $r !== null && $r['activeParameter'] === 1);

// Malformed text must not warn
foreach ([
    '<?php ((((route(',
    '<?php function (',
    '<?php $x = "unterminated',
    '<?php view(\'a\', [1, ',
    "<?php\n/* unclosed comment\nconfig(",
    '<?php new User(',
    '<?php foo(',
    '',
] as $idx => $bad) {
    [$text, $line, $char] = at($bad);
    $res = $help->help($text, '/tmp/fake/app/Http/Controllers/HomeController.php', $line, $char);
    check('malformed #' . $idx . ' returns null or array', $res === null || signatures($res) !== null);
    if ($res !== null && signatures($res) !== null) {
        check('malformed #' . $idx . ' shape', shapeOk($res));
    }
}
check('new User( is not a helper call', ($help->help('<?php new User(', '/tmp/fake/app/Http/Controllers/HomeController.php', 0, 15) ?? null) === null);
check('unknown function foo( returns null', ($help->help('<?php foo(', '/tmp/fake/app/Http/Controllers/HomeController.php', 0, 10) ?? null) === null);

// Invalid positions are safe
check('negative line returns null', $help->help('<?php config(', '/tmp/fake/app/Http/Controllers/HomeController.php', -1, 0) === null);
check('line out of range returns null', $help->help('<?php config(', '/tmp/fake/app/Http/Controllers/HomeController.php', 99, 0) === null);

@unlink($symbolsFile);

if ($failures === []) {
    echo "all good\n";
    exit(0);
}

echo count($failures) . " failure(s)\n";
exit(1);
