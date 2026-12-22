<?php

declare(strict_types=1);

require __DIR__ . '/assert.php';
require __DIR__ . '/../src/Symbols.php';
require __DIR__ . '/../src/Actions.php';

use LaravelLsp\Actions;
use LaravelLsp\Symbols;

$dir = sys_get_temp_dir() . '/laravel-lsp-actions-' . getmypid();
@mkdir($dir . '/app/Http/Controllers', 0777, true);
@mkdir($dir . '/tests', 0777, true);
$controllerPath = $dir . '/app/Http/Controllers/UserController.php';
$symbolsFile = $dir . '/symbols.json';

file_put_contents($symbolsFile, json_encode([
    'project' => $dir,
    'models' => [
        'App\\Models\\Provider' => [
            'table' => 'providers', 'file' => $dir . '/app/Models/Provider.php', 'line' => 1,
            'columns' => ['id', 'name'], 'columnTypes' => ['id' => 'integer', 'name' => 'varchar(255)'],
            'casts' => [], 'enumCasts' => [], 'relations' => [], 'accessors' => [], 'methods' => [],
        ],
        'App\\Models\\Invoice' => [
            'table' => 'invoices', 'file' => $dir . '/app/Models/Invoice.php', 'line' => 1,
            'columns' => ['id', 'user_id', 'total'], 'columnTypes' => ['id' => 'integer', 'user_id' => 'bigint', 'total' => 'decimal'],
            'casts' => [], 'enumCasts' => [], 'relations' => [], 'accessors' => [], 'methods' => [],
        ],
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
    'endpoints' => [
        ['uri' => 'invoices', 'methods' => ['POST'], 'action' => 'App\\Http\\Controllers\\UserController@store', 'file' => null, 'line' => null],
        ['uri' => 'invoices/{invoice}', 'methods' => ['PUT'], 'action' => 'App\\Http\\Controllers\\UserController@update', 'file' => null, 'line' => null],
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

    public function storeAlt(Request $req)
    {
        $req->validate([
            'name' => 'required|string',
        ]);

        return User::create($req->all());
    }
}
PHP;

$uri = 'file://' . $controllerPath;
$params = static fn (int $line): array => [
    'textDocument' => ['uri' => $uri],
    'range' => ['start' => ['line' => $line, 'character' => 0], 'end' => ['line' => $line, 'character' => 0]],
    'context' => ['diagnostics' => []],
];

$find = static function (array $list, string $needle): ?array {
    foreach ($list as $entry) {
        if (str_contains((string) ($entry['title'] ?? ''), $needle)) {
            return $entry;
        }
    }

    return null;
};

// store(): no validate block -> insert one
$result = $actions->codeActions($uri, $store, $controllerPath, $params(10));
$action = $find($result, 'Add validation from User');
assert_true($action !== null, 'store generates the validation action');
assert_same('Add validation from User', $action['title'] ?? null, 'store action title');
$edit = $action['edit']['changes'][$uri][0] ?? [];
$inserted = (string) ($edit['newText'] ?? '');
assert_contains("'name' => 'required|string|max:255'", $inserted, 'name rule with max');
assert_contains("'email' => 'required|email'", $inserted, 'email rule');
assert_contains("'status' => 'required|in:active,inactive'", $inserted, 'enum in rule');
assert_contains("'provider_id' => 'required|integer|exists:providers,id'", $inserted, 'foreign key exists rule');
assert_contains("'active' => 'required|boolean'", $inserted, 'boolean rule');
assert_true(!str_contains($inserted, "'created_at'"), 'timestamps skipped');
assert_same(11, $edit['range']['start']['line'] ?? null, 'inserts after opening brace');

// store(): extraction into a FormRequest
$extract = $find($result, 'Extract validation to StoreUserRequest');
assert_true($extract !== null, 'store generates the FormRequest extraction');
$changes = $extract['edit']['documentChanges'] ?? [];
assert_same('create', $changes[0]['kind'] ?? null, 'extraction creates the request file');
assert_true(str_ends_with((string) ($changes[0]['uri'] ?? ''), '/app/Http/Requests/StoreUserRequest.php'), 'request file path');
$classText = (string) ($changes[1]['edits'][0]['newText'] ?? '');
assert_contains('class StoreUserRequest extends FormRequest', $classText, 'request class content');
assert_contains("'email' => 'required|email'", $classText, 'request rules from model');
$controllerEdits = $changes[2]['edits'] ?? [];
$controllerText = implode("\n", array_map(static fn (array $e): string => (string) ($e['newText'] ?? ''), $controllerEdits));
assert_contains('StoreUserRequest', $controllerText, 'parameter type replaced');
assert_contains('use App\\Http\\Requests\\StoreUserRequest;', $controllerText, 'import added');

// store(): feature test generation
$test = $find($result, 'Create feature test for store()');
assert_true($test !== null, 'store generates a feature test');
$testText = (string) ($test['edit']['documentChanges'][1]['edits'][0]['newText'] ?? '');
assert_contains('class UserStoreTest extends TestCase', $testText, 'test class content');
assert_contains("\$this->postJson('/invoices'", $testText, 'test http call');
assert_contains('assertSuccessful', $testText, 'test assertion');

// update(): merge missing keys into the existing block
$result = $actions->codeActions($uri, $store, $controllerPath, $params(17));
$action = $find($result, 'missing validation');
assert_true($action !== null, 'update generates the merge action');
assert_contains('missing validation', $action['title'] ?? '', 'update action title');
$edit = $action['edit']['changes'][$uri][0] ?? [];
$merged = (string) ($edit['newText'] ?? '');
assert_true(!str_contains($merged, "'name' =>"), 'existing field not duplicated');
assert_contains("'email' => 'sometimes|email'", $merged, 'missing field merged');
assert_same(18, $edit['range']['start']['line'] ?? null, 'merge at closing bracket');

$updateTest = $find($result, 'Create feature test for update()');
$updateTestText = (string) ($updateTest['edit']['documentChanges'][1]['edits'][0]['newText'] ?? '');
assert_contains("'name' => 'value'", $updateTestText, 'test payload from validation');

$extractUpdate = $find($result, 'Extract validation to UpdateUserRequest');
assert_true($extractUpdate !== null, 'update generates the FormRequest extraction');
$updateChanges = $extractUpdate['edit']['documentChanges'] ?? [];
$updateControllerEdits = end($updateChanges)['edits'] ?? [];
$updateText = implode("\n", array_map(static fn (array $e): string => (string) ($e['newText'] ?? ''), $updateControllerEdits));
assert_contains('$request->validated()', $updateText, 'validate replaced by validated()');
assert_contains('UpdateUserRequest', $updateText, 'update parameter type replaced');

// alternate request variable name is honoured
$altLine = substr_count(substr($store, 0, strpos($store, 'public function storeAlt')), "\n") + 2;
$result = $actions->codeActions($uri, $store, $controllerPath, $params($altLine));
$altExtract = $find($result, 'Extract validation to StoreAltUserRequest');
assert_true($altExtract !== null, 'extraction works with $req');
$altChanges = $altExtract['edit']['documentChanges'] ?? [];
$altLast = $altChanges === [] ? [] : end($altChanges);
$altEdits = $altLast['edits'] ?? [];
$altText = implode("\n", array_map(static fn (array $e): string => (string) ($e['newText'] ?? ''), $altEdits));
assert_contains('$req->validated()', $altText, 'validated() uses the request variable name');

// controller without a matching model still extracts the existing validation
$authPath = $dir . '/app/Http/Controllers/AuthProbeController.php';
$authText = "<?php\n\nnamespace App\\Http\\Controllers;\n\nuse Illuminate\\Http\\Request;\n\nclass AuthProbeController extends Controller\n{\n    public function login(Request \$request)\n    {\n        \$request->validate([\n            'email' => 'required|email',\n        ]);\n    }\n}\n";
file_put_contents($authPath, $authText);
$authActions = $actions->codeActions('file://' . $authPath, $authText, $authPath, $params(10));
$authExtract = $find($authActions, 'Extract validation to LoginAuthProbeRequest');
assert_true($authExtract !== null, 'extraction works without a model');

// model inferred from the method body
$dashPath = $dir . '/app/Http/Controllers/DashboardController.php';
$dashText = "<?php\n\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\User;\nuse Illuminate\\Http\\Request;\n\nclass DashboardController extends Controller\n{\n    public function index(Request \$request)\n    {\n        \$request->validate([\n            'email' => 'required|email',\n        ]);\n        \$user = User::firstWhere('email', \$request->email);\n    }\n}\n";
file_put_contents($dashPath, $dashText);
$dashActions = $actions->codeActions('file://' . $dashPath, $dashText, $dashPath, $params(10));
$dashExtract = $find($dashActions, 'Extract validation to IndexUserRequest');
assert_true($dashExtract !== null, 'model inferred from the method body');

// model file -> policy + observer generation
$modelText = "<?php\nnamespace App\\Models;\nclass User extends Model {}\n";
@mkdir($dir . '/app/Models', 0777, true);
file_put_contents($dir . '/app/Models/User.php', $modelText);
$modelActions = $actions->codeActions('file://' . $dir . '/app/Models/User.php', $modelText, $dir . '/app/Models/User.php', $params(3));
$policy = $find($modelActions, 'Create UserPolicy');
$observer = $find($modelActions, 'Create UserObserver');
assert_true($policy !== null && $observer !== null, 'model generates policy and observer actions');
$policyText = (string) ($policy['edit']['documentChanges'][1]['edits'][0]['newText'] ?? '');
assert_contains('class UserPolicy', $policyText, 'policy class content');
assert_contains('public function update(User $user, User $model): bool', $policyText, 'policy update signature');
$observerText = (string) ($observer['edit']['documentChanges'][1]['edits'][0]['newText'] ?? '');
assert_contains('class UserObserver', $observerText, 'observer class content');
assert_contains('public function created(User $model): void', $observerText, 'observer created hook');
$belongsTo = $find($modelActions, 'Add provider(): BelongsTo relation');
$hasMany = $find($modelActions, 'Add invoices(): HasMany relation');
assert_true($belongsTo !== null && $hasMany !== null, 'model generates relation actions');
$belongsToText = (string) ($belongsTo['edit']['changes']['file://' . $dir . '/app/Models/User.php'][1]['newText'] ?? '');
assert_contains('public function provider(): BelongsTo', $belongsToText, 'belongsTo method');
assert_contains('$this->belongsTo(Provider::class)', $belongsToText, 'belongsTo target');
$hasManyText = (string) ($hasMany['edit']['changes']['file://' . $dir . '/app/Models/User.php'][1]['newText'] ?? '');
assert_contains('public function invoices(): HasMany', $hasManyText, 'hasMany method');
assert_contains('$this->hasMany(Invoice::class)', $hasManyText, 'hasMany target');

// non-controller file -> nothing
$plain = $dir . '/app/Services/UserService.php';
@mkdir(dirname($plain), 0777, true);
file_put_contents($plain, $store);
assert_count(0, $actions->codeActions('file://' . $plain, $store, $plain, $params(10)), 'non-controller skipped');

// caret outside any method -> nothing
assert_count(0, $actions->codeActions($uri, $store, $controllerPath, $params(1)), 'outside method skipped');

exec('rm -rf ' . escapeshellarg($dir));
exit(test_summary());
