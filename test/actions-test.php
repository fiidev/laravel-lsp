<?php

declare(strict_types=1);

require __DIR__ . '/assert.php';
require __DIR__ . '/../src/Symbols.php';
require __DIR__ . '/../src/Actions.php';

use LaravelLsp\Actions;
use LaravelLsp\Symbols;

$dir = sys_get_temp_dir() . '/laravel-lsp-actions-' . getmypid();
@mkdir($dir . '/app/Http/Controllers', 0777, true);
$controllerPath = $dir . '/app/Http/Controllers/UserController.php';
$symbolsFile = $dir . '/symbols.json';

file_put_contents($symbolsFile, json_encode([
    'project' => $dir,
    'models' => [
        'App\\Models\\User' => [
            'table' => 'users',
            'file' => $dir . '/app/Models/User.php',
            'line' => 1,
            'columns' => ['id', 'name', 'email', 'password', 'role', 'age', 'active', 'status', 'provider_id', 'created_at', 'updated_at'],
            'columnTypes' => [
                'id' => 'integer', 'name' => 'varchar(255)', 'email' => 'varchar(255)',
                'password' => 'varchar(255)', 'role' => 'varchar(50)', 'age' => 'integer',
                'active' => 'boolean', 'status' => 'varchar(20)', 'provider_id' => 'bigint',
                'created_at' => 'datetime', 'updated_at' => 'datetime',
            ],
            'fillable' => ['name', 'email', 'password', 'role', 'age', 'active', 'status', 'provider_id'],
            'casts' => ['active' => 'boolean', 'email_verified_at' => 'datetime'],
            'enumCasts' => ['status' => 'App\\Enums\\Status'],
            'relations' => [], 'accessors' => [], 'methods' => [],
        ],
    ],
    'enums' => [
        'App\\Enums\\Status' => ['file' => null, 'line' => 1, 'cases' => [
            ['name' => 'Active', 'value' => 'active'],
            ['name' => 'Inactive', 'value' => 'inactive'],
        ], 'methods' => []],
    ],
    'tables' => ['users', 'providers'],
    'controllers' => [
        'App\\Http\\Controllers\\UserController' => ['file' => $controllerPath, 'methods' => []],
    ],
]));

$symbols = new Symbols($symbolsFile);
$actions = new Actions($symbols, $dir);

$store = <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function store(Request $request)
    {
        return User::create($request->all());
    }

    public function update(Request $request, User $user)
    {
        $request->validate([
            'name' => ['required', 'string'],
        ]);
        $user->update($request->validated());

        return $user;
    }
}
PHP;

$uri = 'file://' . $controllerPath;
$params = static fn (int $line): array => [
    'textDocument' => ['uri' => $uri],
    'range' => ['start' => ['line' => $line, 'character' => 0], 'end' => ['line' => $line, 'character' => 0]],
    'context' => ['diagnostics' => []],
];

// store(): no validate block -> insert one
$result = $actions->codeActions($uri, $store, $controllerPath, $params(10));
assert_count(1, $result, 'store generates one action');
$action = $result[0];
assert_same('Add validation from User', $action['title'] ?? null, 'store action title');
$edit = $action['edit']['changes'][$uri][0] ?? [];
$inserted = (string) ($edit['newText'] ?? '');
assert_contains("'name' => ['required', 'string', 'max:255']", $inserted, 'name rule with max');
assert_contains("'email' => ['required', 'email']", $inserted, 'email rule');
assert_contains("'status' => ['required', 'in:active,inactive']", $inserted, 'enum in rule');
assert_contains("'provider_id' => ['required', 'integer', 'exists:providers,id']", $inserted, 'foreign key exists rule');
assert_contains("'active' => ['required', 'boolean']", $inserted, 'boolean rule');
assert_true(!str_contains($inserted, "'created_at'"), 'timestamps skipped');
assert_same(11, $edit['range']['start']['line'] ?? null, 'inserts after opening brace');

// update(): merge missing keys into the existing block
$result = $actions->codeActions($uri, $store, $controllerPath, $params(17));
assert_count(1, $result, 'update generates one action');
$action = $result[0];
assert_contains('missing validation', $action['title'] ?? '', 'update action title');
$edit = $action['edit']['changes'][$uri][0] ?? [];
$merged = (string) ($edit['newText'] ?? '');
assert_true(!str_contains($merged, "'name' =>"), 'existing field not duplicated');
assert_contains("'email' => ['sometimes', 'email']", $merged, 'missing field merged');
assert_same(18, $edit['range']['start']['line'] ?? null, 'merge at closing bracket');

// non-controller file -> nothing
$plain = $dir . '/app/Models/User.php';
@mkdir(dirname($plain), 0777, true);
file_put_contents($plain, $store);
assert_count(0, $actions->codeActions('file://' . $plain, $store, $plain, $params(10)), 'non-controller skipped');

// caret outside any method -> nothing
assert_count(0, $actions->codeActions($uri, $store, $controllerPath, $params(1)), 'outside method skipped');

exec('rm -rf ' . escapeshellarg($dir));
exit(test_summary());
