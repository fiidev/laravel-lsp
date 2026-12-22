<?php

declare(strict_types=1);

require __DIR__ . '/../src/Symbols.php';
require __DIR__ . '/../src/Inspections.php';

use LaravelLsp\Inspections;
use LaravelLsp\Symbols;

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    fwrite(STDERR, "PHP diagnostic: {$message} in {$file}:{$line}\n");
    exit(1);
});

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$userFile = '/tmp/fake/app/Models/User.php';
$formRequestFile = '/tmp/fake/app/Http/Requests/StoreUserRequest.php';

$symbolsFile = sys_get_temp_dir() . '/laravel-lsp-inspections-symbols.json';
file_put_contents($symbolsFile, json_encode([
    'project' => '/tmp/fake',
    'models' => [
        'App\\Models\\User' => [
            'table' => 'users', 'file' => $userFile, 'line' => 1,
            'columns' => ['id', 'name', 'email', 'status'],
            'columnTypes' => ['id' => 'integer', 'name' => 'varchar', 'email' => 'varchar', 'status' => 'varchar'],
            'fillable' => ['name', 'email'],
            'casts' => [],
            'enumCasts' => [
                'status' => [
                    'class' => 'App\\Enums\\Status',
                    'cases' => [
                        ['name' => 'Active', 'value' => 'active'],
                        ['name' => 'Inactive', 'value' => 'inactive'],
                    ],
                ],
            ],
            'relations' => ['posts' => ['type' => 'HasMany', 'related' => 'App\\Models\\Post']],
            'accessors' => [],
            'methods' => [],
        ],
    ],
    'controllers' => [
        'App\\Http\\Controllers\\UserController' => [
            'file' => '/tmp/fake/app/Http/Controllers/UserController.php',
            'methods' => [
                ['name' => 'index', 'signature' => 'index()', 'declaring' => 'App\\Http\\Controllers\\UserController', 'summary' => ''],
                ['name' => 'show', 'signature' => 'show($id)', 'declaring' => 'App\\Http\\Controllers\\UserController', 'summary' => ''],
            ],
        ],
    ],
    'facades' => [],
    'routes' => [
        'users.index' => ['uri' => 'users', 'methods' => ['GET'], 'action' => 'App\\Http\\Controllers\\UserController@index', 'file' => null, 'line' => null],
        'users.show' => ['uri' => 'users/{id}', 'methods' => ['GET'], 'action' => 'App\\Http\\Controllers\\UserController@show', 'file' => null, 'line' => null],
    ],
    'endpoints' => [],
    'config' => [
        'app.name' => ['file' => null, 'leaf' => true],
        'filesystems.disks.local' => ['file' => null, 'leaf' => false],
        'filesystems.disks.s3' => ['file' => null, 'leaf' => false],
    ],
    'views' => [
        'home.index' => '/tmp/fake/resources/views/home/index.blade.php',
        'users.index' => '/tmp/fake/resources/views/users/index.blade.php',
    ],
    'translations' => [
        'hello' => '/tmp/fake/lang/en/messages.php',
        'messages.apples.one' => '/tmp/fake/lang/en/messages.php',
        'messages.apples.other' => '/tmp/fake/lang/en/messages.php',
    ],
    'policies' => [
        'App\\Policies\\UserPolicy' => [
            'file' => null, 'model' => 'App\\Models\\User',
            'methods' => [
                ['name' => 'view', 'signature' => 'view()', 'declaring' => 'App\\Policies\\UserPolicy', 'summary' => ''],
                ['name' => 'update', 'signature' => 'update()', 'declaring' => 'App\\Policies\\UserPolicy', 'summary' => ''],
            ],
        ],
    ],
    'gates' => ['manage-users' => ['file' => null, 'line' => null]],
    'middlewareAliases' => [
        'role' => ['class' => 'App\\Http\\Middleware\\EnsureRole', 'file' => null, 'line' => 1],
    ],
    'middlewareGroups' => ['web' => ['EncryptCookies'], 'api' => ['throttle:api']],
    'tables' => ['users', 'posts', 'projects', 'pages'],
    'formRequests' => [],
    'enums' => [
        'App\\Enums\\Status' => [
            'file' => null,
            'cases' => [
                ['name' => 'Active', 'value' => 'active'],
                ['name' => 'Inactive', 'value' => 'inactive'],
            ],
            'methods' => [],
        ],
    ],
    'env' => [],
    'requests' => [],
    'factories' => [],
    'viewData' => [],
], JSON_UNESCAPED_SLASHES));

$inspections = new Inspections(new Symbols($symbolsFile), '/tmp/fake');

/** @param list<array<string, mixed>> $diagnostics */
$withCode = static function (array $diagnostics, string $code): array {
    return array_values(array_filter(
        $diagnostics,
        static fn(array $diagnostic): bool => ($diagnostic['code'] ?? '') === $code
    ));
};
/** @param list<array<string, mixed>> $diagnostics */
$messages = static function (array $diagnostics, string $code) use ($withCode): array {
    return array_map(
        static fn(array $diagnostic): string => (string) ($diagnostic['message'] ?? ''),
        $withCode($diagnostics, $code)
    );
};

/* ---------------------------------------------------- multi-line columns */

$text = "<?php\n"
    . "use App\\Models\\User;\n"
    . "User::where(\n"
    . "    'emali',\n"
    . "    1\n"
    . ");\n"
    . "User::where(\"emali\", 1);\n"
    . "User::where('email', 1);\n"
    . "// User::where('nope', 1);\n"
    . "/* User::where('nope2', 1); */\n";
$diagnostics = $inspections->diagnostics($text, '/tmp/fake/app/Http/Controllers/TestController.php');
$columns = $withCode($diagnostics, 'laravel.unknown_column');
$check(count($columns) === 2, 'multi-line columns: expected 2 diagnostics, got ' . count($columns));
if (count($columns) === 2) {
    $check($columns[0]['range']['start'] === ['line' => 3, 'character' => 5], 'multi-line column line/char mapping');
    $check($columns[0]['range']['end'] === ['line' => 3, 'character' => 10], 'multi-line column range end');
    $check($columns[0]['message'] === 'Column "emali" does not exist on table "users"', 'column message');
    $check($columns[1]['range']['start'] === ['line' => 6, 'character' => 13], 'double-quoted column mapping');
}
$check(count($inspections->diagnostics("User::where(\n    'emali'", '/tmp/fake/app/Http/Controllers/Broken.php')) === 1, 'broken multiline call still reports');

/* ------------------------------------------------------------- clean file */

$clean = <<<'PHP'
<?php
use App\Models\User;
use Illuminate\Support\Facades\Storage;

$users = User::with('posts')->get();
foreach ($users as $user) {
    $user->posts;
}
User::where('email', 'active');
User::where('status', 'inactive');
view('home.index');
config('app.name');
route('users.index');
__('hello');
__('messages.apples');
$this->authorize('view');
$this->authorize('manage-users');
Storage::disk('local');
Storage::disk('s3');
$request->validate([
    'email' => 'required|email|regex:/^[a-z]+$/',
    'name' => ['required', 'string', 'max:255'],
    'slug' => 'unique:users,email',
    'project' => 'exists:projects,id',
]);
Validator::make($data, ['x' => 'required|exists:pages,id']);
DB::table('users');
Route::middleware(['web', 'api', 'role:admin,user', 'auth'])->group(function () {});
PHP;
$diagnostics = $inspections->diagnostics($clean, '/tmp/fake/app/Http/Controllers/CleanController.php');
$check($diagnostics === [], 'clean sample must have no diagnostics: ' . json_encode($diagnostics));

/* ---------------------------------------------------------------- N + 1 */

$n1 = <<<'PHP'
<?php
$users = User::all();
foreach ($users as $user) {
    $user->posts;
}
$users2 = User::with('posts')->get();
foreach ($users2 as $u) {
    $u->posts;
}
$users3 = User::all();
$users3->load('posts');
foreach ($users3 as $u3) {
    $u3->posts;
}
$users4 = User::all();
foreach ($users4 as $u4) {
    $u4->name;
}
$first = User::first();
foreach ($first as $f) {
    $f->posts;
}
$users5 = User::all();
foreach ($users5 as $key => $u5) {
    $u5->posts;
    $u5->posts;
}
PHP;
$diagnostics = $inspections->diagnostics($n1, '/tmp/fake/app/Http/Controllers/N1Controller.php');
$n1Diagnostics = $withCode($diagnostics, 'laravel.n1');
$check(count($n1Diagnostics) === 2, 'N+1: expected 2, got ' . count($n1Diagnostics) . ' -> ' . json_encode($messages($diagnostics, 'laravel.n1')));
if (count($n1Diagnostics) === 2) {
    $first = $n1Diagnostics[0];
    $check(
        $first['message'] === 'Possible N+1: relation "posts" accessed in a loop over User. Eager load it with with(\'posts\').',
        'N+1 message: ' . $first['message']
    );
    $check($first['range']['start'] === ['line' => 3, 'character' => 11], 'N+1 range: ' . json_encode($first['range']['start']));
    $check($first['range']['end'] === ['line' => 3, 'character' => 16], 'N+1 range end');
}

/* ----------------------------------------------------------- fillable */

$fillable = "<?php\nclass User\n{\n    protected \$fillable = [\n        'name',\n        'emali',\n    ];\n}\n";
$diagnostics = $inspections->diagnostics($fillable, $userFile);
$fillableDiagnostics = $withCode($diagnostics, 'laravel.unknown_fillable');
$check(count($fillableDiagnostics) === 1, 'fillable: expected 1, got ' . count($fillableDiagnostics));
if (count($fillableDiagnostics) === 1) {
    $check($fillableDiagnostics[0]['range']['start'] === ['line' => 5, 'character' => 9], 'fillable range');
    $check($fillableDiagnostics[0]['message'] === 'Column "emali" does not exist on table "users"', 'fillable message');
    $fixes = $inspections->quickFixes('file:///tmp/fake/app/Models/User.php', $fillable, $userFile, $fillableDiagnostics);
    $check(($fixes[0]['title'] ?? '') === 'Replace "emali" with "email"', 'fillable quick fix');
}
$cleanFillable = "<?php\nclass User\n{\n    protected \$fillable = ['name', 'email'];\n}\n";
$check($inspections->diagnostics($cleanFillable, $userFile) === [], 'clean fillable');

/* -------------------------------------------------------------- abilities */

$abilityText = "<?php\n\$this->authorize('updte');\n\$this->can('view');\nGate::allows('manage-users');\n\$this->denies('nope');\n";
$diagnostics = $inspections->diagnostics($abilityText, '/tmp/fake/app/Http/Controllers/AbilityController.php');
$abilityDiagnostics = $withCode($diagnostics, 'laravel.unknown_ability');
$check(count($abilityDiagnostics) === 2, 'ability: expected 2, got ' . count($abilityDiagnostics));
$check(in_array('Ability "updte" is not defined in any policy or gate', $messages($diagnostics, 'laravel.unknown_ability'), true), 'ability message');
$fixes = $inspections->quickFixes('file:///tmp/fake/ability.php', $abilityText, '/tmp/fake/ability.php', $abilityDiagnostics);
$titles = array_map(static fn(array $action): string => (string) $action['title'], $fixes);
$check(in_array('Replace "updte" with "update"', $titles, true), 'ability quick fix');

/* --------------------------------------------------------------- disks */

$diskText = "<?php\nStorage::disk('lokl');\nStorage::disk('local');\nStorage::disk('s3');\n";
$diagnostics = $inspections->diagnostics($diskText, '/tmp/fake/app/Http/Controllers/DiskController.php');
$diskDiagnostics = $withCode($diagnostics, 'laravel.unknown_disk');
$check(count($diskDiagnostics) === 1, 'disk: expected 1, got ' . count($diskDiagnostics));
$check($diskDiagnostics[0]['message'] === 'Disk "lokl" is not configured', 'disk message');

/* --------------------------------------------------------- old quick fixes */

$quickText = "<?php\n"
    . "use App\\Models\\User;\n"
    . "use Illuminate\\Support\\Facades\\Storage;\n"
    . "User::where('emali', 1);\n"
    . "config('app.nam');\n"
    . "route('users.indx');\n"
    . "view('home.indx');\n"
    . "__('helo');\n"
    . "\$this->authorize('updte');\n"
    . "Storage::disk('lokl');\n";
$diagnostics = $inspections->diagnostics($quickText, '/tmp/fake/app/Http/Controllers/QuickController.php');
$check(count($diagnostics) === 7, 'quick fix text diagnostics: expected 7, got ' . count($diagnostics) . ' -> ' . json_encode(array_map(static fn(array $d): string => (string) $d['code'], $diagnostics)));
$fixes = $inspections->quickFixes('file:///tmp/fake/quick.php', $quickText, '/tmp/fake/quick.php', $diagnostics);
$titles = array_map(static fn(array $action): string => (string) $action['title'], $fixes);
$expectedTitles = [
    'Replace "emali" with "email"',
    'Replace "app.nam" with "app.name"',
    'Replace "users.indx" with "users.index"',
    'Replace "home.indx" with "home.index"',
    'Replace "helo" with "hello"',
    'Replace "updte" with "update"',
    'Replace "lokl" with "local"',
];
$check(count($titles) === count($expectedTitles), 'quick fix count: ' . json_encode($titles));
foreach ($expectedTitles as $title) {
    $check(in_array($title, $titles, true), 'missing quick fix: ' . $title);
}
$check($messages($diagnostics, 'laravel.unknown_view') === ['View "home.indx" not found'], 'view message');
$check($messages($diagnostics, 'laravel.unknown_config') === ['Config key "app.nam" not found'], 'config message');
$check($messages($diagnostics, 'laravel.unknown_route') === ['Route "users.indx" not found'], 'route message');
$check($messages($diagnostics, 'laravel.unknown_translation') === ['Translation key "helo" not found'], 'translation message');
$nonLaravel = [['code' => 'laravel.unknown_column', 'source' => 'phpactor', 'range' => $diagnostics[0]['range'], 'message' => 'x']];
$check($inspections->quickFixes('file:///tmp/fake/quick.php', $quickText, '/tmp/fake/quick.php', $nonLaravel) === [], 'foreign diagnostics ignored');

/* ---------------------------------------------------------- enum values */

$enumText = "<?php\n"
    . "use App\\Models\\User;\n"
    . "User::where('status', 'actve');\n"
    . "User::where(\n"
    . "    'status',\n"
    . "    'actve'\n"
    . ");\n"
    . "User::where('status', 'active');\n"
    . "User::where('name', 'actve');\n";
$diagnostics = $inspections->diagnostics($enumText, '/tmp/fake/app/Http/Controllers/EnumController.php');
$enumDiagnostics = $withCode($diagnostics, 'laravel.unknown_enum_value');
$check(count($enumDiagnostics) === 2, 'enum value: expected 2, got ' . count($enumDiagnostics));
$check(in_array('Value "actve" is not a case of App\\Enums\\Status', $messages($diagnostics, 'laravel.unknown_enum_value'), true), 'enum message');
$fixes = $inspections->quickFixes('file:///tmp/fake/enum.php', $enumText, '/tmp/fake/enum.php', $enumDiagnostics);
$titles = array_map(static fn(array $action): string => (string) $action['title'], $fixes);
$check(count($titles) === 2 && $titles[0] === 'Replace "actve" with "active"' && $titles[1] === 'Replace "actve" with "active"', 'enum quick fixes (incl. multiline): ' . json_encode($titles));

/* ------------------------------------------------------- validation rules */

$validationText = "<?php\n"
    . "\$request->validate([\n"
    . "    'email' => 'required|emial',\n"
    . "    'name' => ['required', 'strng'],\n"
    . "    'ok' => 'required|email',\n"
    . "]);\n"
    . "Validator::make(\$data, [\n"
    . "    'x' => 'required|nope_rule',\n"
    . "]);\n";
$diagnostics = $inspections->diagnostics($validationText, '/tmp/fake/app/Http/Controllers/ValidationController.php');
$ruleDiagnostics = $withCode($diagnostics, 'laravel.unknown_validation_rule');
$check(count($ruleDiagnostics) === 3, 'validation rules: expected 3, got ' . count($ruleDiagnostics) . ' -> ' . json_encode($messages($diagnostics, 'laravel.unknown_validation_rule')));
if (count($ruleDiagnostics) === 3) {
    $check($ruleDiagnostics[0]['range']['start']['line'] === 2, 'validation rule line');
    $check($ruleDiagnostics[0]['range']['start']['character'] === strpos("    'email' => 'required|emial',", 'emial'), 'validation rule char mapping');
}
$fixes = $inspections->quickFixes('file:///tmp/fake/validation.php', $validationText, '/tmp/fake/validation.php', $ruleDiagnostics);
$titles = array_map(static fn(array $action): string => (string) $action['title'], $fixes);
$check(in_array('Replace "emial" with "email"', $titles, true), 'validation quick fix emial');
$check(in_array('Replace "strng" with "string"', $titles, true), 'validation quick fix strng: ' . json_encode($titles));

$formRequestText = "<?php\n"
    . "namespace App\\Http\\Requests;\n"
    . "class StoreUserRequest\n"
    . "{\n"
    . "    public function rules(): array\n"
    . "    {\n"
    . "        return [\n"
    . "            'email' => 'required|emial',\n"
    . "            'name' => ['required', 'string'],\n"
    . "            'slug' => 'unique:usrers,email',\n"
    . "        ];\n"
    . "    }\n"
    . "}\n";
$diagnostics = $inspections->diagnostics($formRequestText, $formRequestFile);
$check(count($withCode($diagnostics, 'laravel.unknown_validation_rule')) === 1, 'form request rules: emial');
$tableDiagnostics = $withCode($diagnostics, 'laravel.unknown_table');
$check(count($tableDiagnostics) === 1 && $tableDiagnostics[0]['message'] === 'Table "usrers" does not exist', 'form request unique table');
$fixes = $inspections->quickFixes('file:///tmp/fake/app/Http/Requests/StoreUserRequest.php', $formRequestText, $formRequestFile, $diagnostics);
$titles = array_map(static fn(array $action): string => (string) $action['title'], $fixes);
$check(in_array('Replace "emial" with "email"', $titles, true), 'form request quick fix rule');
$check(in_array('Replace "usrers" with "users"', $titles, true), 'form request quick fix table: ' . json_encode($titles));

$cleanForm = "<?php\nclass StoreUserRequest\n{\n    public function rules(): array\n    {\n        return [\n            'email' => 'required|email',\n            'slug' => 'unique:users,email',\n            'project' => 'exists:projects,id',\n        ];\n    }\n}\n";
$check($inspections->diagnostics($cleanForm, $formRequestFile) === [], 'clean form request');

/* ------------------------------------------------------ DB::table + tables */

$tableText = "<?php\n"
    . "\$request->validate(['slug' => 'unique:usrers,email']);\n"
    . "Validator::make(\$data, ['x' => 'exists:nope,id']);\n"
    . "DB::table('usrers');\n"
    . "DB::table('users');\n"
    . "\$request->validate(['slug' => 'unique:users,email']);\n"
    . "\$request->validate(['slug' => 'unique:mysql.users,email']);\n";
$diagnostics = $inspections->diagnostics($tableText, '/tmp/fake/app/Http/Controllers/TableController.php');
$tableDiagnostics = $withCode($diagnostics, 'laravel.unknown_table');
$check(count($tableDiagnostics) === 3, 'tables: expected 3, got ' . count($tableDiagnostics) . ' -> ' . json_encode($messages($diagnostics, 'laravel.unknown_table')));
$fixes = $inspections->quickFixes('file:///tmp/fake/table.php', $tableText, '/tmp/fake/table.php', $tableDiagnostics);
$titles = array_map(static fn(array $action): string => (string) $action['title'], $fixes);
$check(in_array('Replace "usrers" with "users"', $titles, true), 'table quick fix usrers: ' . json_encode($titles));

/* --------------------------------------------------------------- middleware */

$middlewareText = "<?php\n"
    . "Route::middleware('rol')->group(function () {});\n"
    . "\$router->middleware(['web', 'rol', 'auth'])->group(function () {});\n"
    . "Route::middleware('role:admin,user')->group(function () {});\n"
    . "Route::middleware('App\\\\Http\\\\Middleware\\\\Foo')->group(function () {});\n";
$diagnostics = $inspections->diagnostics($middlewareText, '/tmp/fake/routes/web.php');
$middlewareDiagnostics = $withCode($diagnostics, 'laravel.unknown_middleware');
$check(count($middlewareDiagnostics) === 2, 'middleware: expected 2, got ' . count($middlewareDiagnostics) . ' -> ' . json_encode($middlewareDiagnostics));
if (count($middlewareDiagnostics) === 2) {
    $check($middlewareDiagnostics[0]['message'] === 'Middleware "rol" is not defined', 'middleware message');
    $check($middlewareDiagnostics[0]['range']['start'] === ['line' => 1, 'character' => 19], 'middleware range: ' . json_encode($middlewareDiagnostics[0]['range']['start']));
}
$fixes = $inspections->quickFixes('file:///tmp/fake/routes/web.php', $middlewareText, '/tmp/fake/routes/web.php', $middlewareDiagnostics);
$titles = array_map(static fn(array $action): string => (string) $action['title'], $fixes);
$check(count($titles) === 2 && $titles[0] === 'Replace "rol" with "role"', 'middleware quick fixes: ' . json_encode($titles));

/* ------------------------------------------------------------ route actions */

$routeText = "<?php\n"
    . "use App\\Http\\Controllers\\UserController;\n"
    . "use App\\Http\\Controllers\\MissingController;\n"
    . "Route::get('/x', [MissingController::class, 'index']);\n"
    . "Route::get('/y', [UserController::class, 'missing']);\n"
    . "Route::get('/z', [UserController::class, 'index']);\n"
    . "Route::get('/w', 'MissingController@index');\n"
    . "Route::get('/v', 'UserController@missing');\n"
    . "Route::get('/u', 'UserController@index');\n"
    . "// Route::get('/c', [MissingController::class, 'index']);\n"
    . "Route::view('/view', 'home.index');\n"
    . "Route::fallback(function () {});\n";
$routePath = '/tmp/fake/routes/web.php';
$diagnostics = $inspections->diagnostics($routeText, $routePath);
$routeDiagnostics = $withCode($diagnostics, 'laravel.unknown_route_action');
$check(count($routeDiagnostics) === 4, 'route actions: expected 4, got ' . count($routeDiagnostics) . ' -> ' . json_encode($routeDiagnostics));
if (count($routeDiagnostics) === 4) {
    $lines = explode("\n", $routeText);
    $check($routeDiagnostics[0]['range']['start'] === ['line' => 3, 'character' => strpos($lines[3], 'MissingController')], 'missing controller array range');
    $check($routeDiagnostics[1]['range']['start'] === ['line' => 4, 'character' => strpos($lines[4], 'missing')], 'missing method array range');
    $check($routeDiagnostics[2]['range']['start'] === ['line' => 6, 'character' => strpos($lines[6], 'MissingController')], 'missing controller string range: ' . json_encode($routeDiagnostics[2]['range']['start']));
    $check($routeDiagnostics[3]['range']['start'] === ['line' => 7, 'character' => strpos($lines[7], 'missing')], 'missing method string range: ' . json_encode($routeDiagnostics[3]['range']['start']));
    $check($routeDiagnostics[0]['message'] === 'Controller "MissingController" not found', 'route action controller message');
    $check($routeDiagnostics[1]['message'] === 'Method "missing" not found on UserController', 'route action method message');
}
$check($inspections->quickFixes('file://' . $routePath, $routeText, $routePath, $routeDiagnostics) === [], 'route action quick fixes are skipped');
$check($withCode($inspections->diagnostics($routeText, '/tmp/fake/app/Http/Controllers/RouteTest.php'), 'laravel.unknown_route_action') === [], 'route action gated to routes/ path');
$cleanRoute = "<?php\nRoute::get('/z', [App\\Http\\Controllers\\UserController::class, 'index']);\nRoute::get('/u', 'App\\Http\\Controllers\\UserController@show');\nRoute::view('/v', 'home.index');\n";
$check($inspections->diagnostics($cleanRoute, $routePath) === [], 'clean routes');

/* -------------------------------------------------------------------- env */

$envText = "<?php\n\$key = env ('APP_KEY');\n\$other = getenv('APP_KEY');\n";
$diagnostics = $inspections->diagnostics($envText, '/tmp/fake/app/Support/Helper.php');
$envDiagnostics = $withCode($diagnostics, 'laravel.env_outside_config');
$check(count($envDiagnostics) === 1, 'env: expected 1, got ' . count($envDiagnostics));
if (count($envDiagnostics) === 1) {
    $check($envDiagnostics[0]['range']['start'] === ['line' => 1, 'character' => 7], 'env range');
    $check($envDiagnostics[0]['range']['end'] === ['line' => 1, 'character' => 11], 'env range end');
    $check($envDiagnostics[0]['message'] === 'env() should only be used inside config files', 'env message');
}
$check($withCode($inspections->diagnostics($envText, '/tmp/fake/config/app.php'), 'laravel.env_outside_config') === [], 'env allowed in config dir');

/* ------------------------------------------------------- empty sections guard */

$emptySymbolsFile = sys_get_temp_dir() . '/laravel-lsp-inspections-empty.json';
file_put_contents($emptySymbolsFile, json_encode([
    'project' => '/tmp/fake',
    'models' => [], 'config' => [], 'views' => [], 'routes' => [], 'translations' => [],
    'policies' => [], 'gates' => [], 'middlewareAliases' => [], 'middlewareGroups' => [],
    'tables' => [], 'controllers' => [], 'enums' => [], 'facades' => [],
]));
$empty = new Inspections(new Symbols($emptySymbolsFile), '/tmp/fake');
$guardText = "<?php\n"
    . "User::where('whatever', 1);\n"
    . "view('whatever');\n"
    . "config('whatever');\n"
    . "route('whatever');\n"
    . "__('whatever');\n"
    . "\$this->authorize('whatever');\n"
    . "Storage::disk('whatever');\n"
    . "Route::middleware('whatever')->group(function () {});\n"
    . "\$request->validate(['x' => 'required|email', 'y' => 'unique:whatever,x']);\n"
    . "DB::table('whatever');\n";
$check($empty->diagnostics($guardText, '/tmp/fake/routes/web.php') === [], 'empty symbol sections must not produce diagnostics');
@unlink($emptySymbolsFile);

/* --------------------------------------------------- broken PHP never warns */

$broken = "<?php\n/* unclosed comment\nUser::where(\n    'emali'\n\"unterminated string";
$inspections->diagnostics($broken, '/tmp/fake/app/Broken.php');
$check(true, 'broken PHP handled');
$inspections->diagnostics("<?php\nUser::where('email', 1);\n", '/tmp/fake/app/Ok.php', 'blade');
$check(true, 'language id accepted');

@unlink($symbolsFile);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    echo "failed\n";
    exit(1);
}
echo "all good\n";
