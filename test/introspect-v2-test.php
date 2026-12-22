<?php

declare(strict_types=1);

// Introspection v2 test: builds a throwaway Laravel fixture and validates bin/introspect.php output.
$lsp = dirname(__DIR__);
$source = '/home/fiidev/Projects/01_MODULE_SERVER/backend';
$fixture = '/tmp/opencode/introspect-v2-fixture';
$marker = $fixture . '/.introspect-v2';
$version = 'v2';
$failures = [];

function runCmd(array $cmd, ?string &$stderr = null): array
{
    $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return ['code' => 1, 'out' => '', 'err' => 'spawn failed'];
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    $stderr = $err;

    return ['code' => $code, 'out' => (string) $out, 'err' => (string) $err];
}

function check(bool $cond, string $message, array &$failures): void
{
    if (!$cond) {
        $failures[] = $message;
    }
}

function put(string $path, string $content): void
{
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $content);
}

if (!is_file($source . '/vendor/autoload.php')) {
    fwrite(STDERR, "source project not found: {$source}\n");
    exit(1);
}

if (!is_file($marker) || trim((string) file_get_contents($marker)) !== $version) {
    if (is_dir($fixture)) {
        exec('rm -rf ' . escapeshellarg($fixture));
    }
    mkdir($fixture, 0777, true);
    exec('cp -a ' . escapeshellarg($source . '/.') . ' ' . escapeshellarg($fixture . '/'), $copyOut, $copyCode);
    if ($copyCode !== 0) {
        fwrite(STDERR, "fixture copy failed\n");
        exit(1);
    }
    file_put_contents($marker, $version);
}

$pdo = new PDO('sqlite:' . $fixture . '/database/database.sqlite');
$pdo->exec('CREATE TABLE IF NOT EXISTS invoices (id integer primary key autoincrement, user_id integer, number varchar, total numeric, status varchar, internal_note text, created_at datetime, updated_at datetime)');

put($fixture . '/app/Enums/InvoiceStatus.php', <<<'PHP'
<?php

namespace App\Enums;

enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Paid = 'paid';
    case Overdue = 'overdue';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public static function open(): array
    {
        return [self::Draft, self::Overdue];
    }
}
PHP);

put($fixture . '/app/Models/Billing/Invoice.php', <<<'PHP'
<?php

namespace App\Models\Billing;

use App\Enums\InvoiceStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Invoice extends Model
{
    protected $table = 'invoices';

    protected $guarded = ['id'];

    protected $hidden = ['internal_note'];

    protected $appends = ['total_label'];

    protected $casts = [
        'total' => 'decimal:2',
        'status' => InvoiceStatus::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopePaid($query)
    {
        return $query->where('status', 'paid');
    }

    public function scopeOverdue($query, string $date)
    {
        return $query->where('status', 'overdue');
    }

    public function getDisplayNameAttribute(): string
    {
        return '#' . $this->id;
    }

    public function totalWithTax(): Attribute
    {
        return Attribute::make(get: fn (): float => $this->total * 1.1);
    }
}
PHP);

put($fixture . '/app/Http/Requests/StoreInvoiceRequest.php', <<<'PHP'
<?php

namespace App\Http\Requests;

use App\Enums\InvoiceStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'number' => ['required', 'string', 'max:32'],
            'status' => ['required', Rule::enum(InvoiceStatus::class)],
            'kind' => ['required', Rule::in(['invoice', 'credit'])],
            'items' => ['required', 'array'],
            'items.*.name' => 'required|string',
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'meta.notes' => ['nullable', 'string'],
            'user_id' => ['required', 'exists:users,id'],
        ];
    }
}
PHP);

put($fixture . '/app/Http/Controllers/InvoiceController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreInvoiceRequest;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function index(Request $request)
    {
        $invoices = Invoice::with('user')->get();
        $title = 'Invoices';

        return view('invoices.index', compact('invoices', 'title'));
    }

    public function store(StoreInvoiceRequest $request)
    {
        $data = $request->validated();
        $invoice = Invoice::create($data);

        return view('invoices.show', ['invoice' => $invoice, 'status' => $invoice->status]);
    }

    public function show(string $invoice)
    {
        return response()->view('invoices.show', ['invoice' => Invoice::findOrFail($invoice)]);
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate(['total' => 'required|numeric']);
        $only = $request->only(['number', 'status']);
        $safe = $request->safe()->only(['number']);

        return view('invoices.edit', ['invoice' => Invoice::findOrFail($id)]);
    }

    public function destroy(string $id)
    {
        Invoice::findOrFail($id)->delete();

        return response()->json(['ok' => true]);
    }

    public function preview(int $invoice, ?string $format = null)
    {
        return view('invoices.preview', ['invoice' => Invoice::findOrFail($invoice), 'format' => $format]);
    }
}
PHP);

put($fixture . '/app/Policies/InvoicePolicy.php', <<<'PHP'
<?php

namespace App\Policies;

use App\Models\Billing\Invoice;
use App\Models\User;

class InvoicePolicy
{
    public function view(User $user, Invoice $invoice): bool
    {
        return true;
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return true;
    }
}
PHP);

put($fixture . '/app/Providers/AppServiceProvider.php', <<<'PHP'
<?php

namespace App\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
    }

    public function boot(): void
    {
        Gate::define('manage-invoices', fn ($user) => true);
        Blade::directive('datetime', fn ($expression) => "<?php echo ({$expression}); ?>");
        View::share('appName', 'Fixture');
    }
}
PHP);

put($fixture . '/app/View/Components/Forms/Input.php', <<<'PHP'
<?php

namespace App\View\Components\Forms;

use Illuminate\View\Component;

class Input extends Component
{
    public function __construct(public string $name, public string $type = 'text')
    {
    }

    public function render()
    {
        return view('components.forms.input');
    }
}
PHP);

put($fixture . '/resources/views/components/alert.blade.php', <<<'BLADE'
@props(['type' => 'info', 'message'])
<div class="alert alert-{{ $type }}">{{ $message }}</div>
BLADE);

put($fixture . '/resources/views/components/forms/input.blade.php', <<<'BLADE'
<input name="{{ $name }}" type="{{ $type }}">
BLADE);

foreach (['index', 'show', 'edit', 'preview'] as $view) {
    put($fixture . '/resources/views/invoices/' . $view . '.blade.php', '<h1>Invoice {{ $title ?? "" }}</h1>');
}

put($fixture . '/routes/web.php', <<<'PHP'
<?php

use App\Http\Controllers\InvoiceController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/invoices/{invoice}/preview/{format?}', [InvoiceController::class, 'preview'])->name('invoices.preview');
Route::apiResource('invoices', InvoiceController::class);
PHP);

put($fixture . '/lang/en/messages.php', <<<'PHP'
<?php

return [
    'hello' => 'Hello',
    'nested' => ['greeting' => 'Hi'],
    'apples' => ['one' => 'one apple', 'other' => ':count apples'],
];
PHP);

put($fixture . '/lang/id/messages.php', <<<'PHP'
<?php

return [
    'hello' => 'Halo',
    'farewell' => 'Selamat tinggal',
];
PHP);

// Refresh autoload only when the fixture's new classes are not resolvable.
$autoloadCheck = runCmd([PHP_BINARY, '-r', 'require ' . var_export($fixture . '/vendor/autoload.php', true) . '; echo (class_exists("App\\\\Models\\\\Billing\\\\Invoice") && enum_exists("App\\\\Enums\\\\InvoiceStatus")) ? "1" : "0";']);
if (trim($autoloadCheck['out']) !== '1' && trim((string) shell_exec('command -v composer')) !== '') {
    runCmd(['composer', 'dump-autoload', '--no-scripts', '--working-dir=' . $fixture]);
}

$result = runCmd([PHP_BINARY, $lsp . '/bin/introspect.php', $fixture], $stderr);
check($result['code'] === 0, 'introspect exit code: ' . $result['code'] . ' ' . substr($result['err'], 0, 300), $failures);
$data = json_decode($result['out'], true);
check(is_array($data), 'output is not valid JSON', $failures);
if (!is_array($data)) {
    echo "failed:\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}

$requiredKeys = ['project', 'models', 'controllers', 'facades', 'routes', 'endpoints', 'config', 'views', 'env', 'requests', 'formRequests', 'translations', 'policies', 'enums', 'factories', 'viewData', 'tables', 'middlewareAliases', 'middlewareGroups', 'gates', 'components', 'customDirectives', 'translationDetails', 'viewDataTypes'];
foreach ($requiredKeys as $key) {
    check(array_key_exists($key, $data), 'missing top-level key ' . $key, $failures);
}

check(in_array('invoices', $data['tables'] ?? [], true), 'tables missing invoices', $failures);
check(($data['middlewareAliases']['role']['class'] ?? null) === 'App\\Http\\Middleware\\EnsureRole', 'middlewareAliases missing role', $failures);
check(is_file((string) ($data['middlewareAliases']['role']['file'] ?? '')), 'middlewareAliases role file missing', $failures);
check(isset($data['middlewareGroups']['web'], $data['middlewareGroups']['api']), 'middlewareGroups missing web/api', $failures);
check(($data['gates']['manage-invoices']['file'] ?? null) !== null, 'gates missing manage-invoices', $failures);
check(($data['customDirectives']['datetime']['file'] ?? null) !== null, 'customDirectives missing datetime', $failures);

$model = $data['models']['App\\Models\\Billing\\Invoice'] ?? null;
check(is_array($model), 'recursive model App\\Models\\Billing\\Invoice missing', $failures);
if (is_array($model)) {
    check(($model['table'] ?? null) === 'invoices', 'model table wrong', $failures);
    check(in_array('number', $model['columns'] ?? [], true), 'model columns missing number', $failures);
    check(($model['columnTypes']['total'] ?? null) !== null, 'model columnTypes missing total', $failures);
    check(($model['guarded'] ?? null) === ['id'], 'model guarded wrong', $failures);
    check(in_array('internal_note', $model['hidden'] ?? [], true), 'model hidden missing internal_note', $failures);
    check(in_array('total_label', $model['appends'] ?? [], true), 'model appends missing total_label', $failures);
    check(isset($model['scopes']['paid'], $model['scopes']['overdue']), 'model scopes missing paid/overdue', $failures);
    check(($model['scopes']['paid']['name'] ?? null) === 'paid' && str_contains((string) ($model['scopes']['paid']['signature'] ?? ''), 'scopePaid'), 'scope name/signature wrong', $failures);
    check(isset($model['accessors']['displayName']), 'old-style accessor missing', $failures);
    check(isset($model['accessors']['totalWithTax']), 'new-style Attribute accessor missing', $failures);
    check(($model['relations']['user']['related'] ?? null) === 'App\\Models\\User', 'relation related wrong', $failures);
    check(($model['relations']['user']['foreignKey'] ?? null) === 'user_id', 'relation foreignKey wrong', $failures);
    check(($model['relations']['user']['file'] ?? null) !== null && ($model['relations']['user']['line'] ?? null) !== null, 'relation file/line missing', $failures);
    check(($model['enumCasts']['status']['class'] ?? null) === 'App\\Enums\\InvoiceStatus', 'enumCasts status missing', $failures);
}

$fr = $data['formRequests']['App\\Http\\Requests\\StoreInvoiceRequest'] ?? null;
check(is_array($fr), 'form request missing', $failures);
if (is_array($fr)) {
    foreach (['number', 'status', 'kind', 'items', 'items.*.name', 'items.*.qty', 'meta.notes', 'user_id'] as $field) {
        check(in_array($field, $fr['fields'] ?? [], true), 'formRequest field missing ' . $field, $failures);
    }
    check(str_contains((string) ($fr['rules']['status'] ?? ''), 'in:draft,paid,overdue'), 'Rule::enum not converted: ' . ($fr['rules']['status'] ?? 'null'), $failures);
    check(str_contains((string) ($fr['rules']['kind'] ?? ''), 'in:invoice,credit'), 'Rule::in not converted', $failures);
    check(($fr['rules']['status'] ?? '') === 'required|in:draft,paid,overdue', 'array rule syntax wrong', $failures);
    check(($fr['rules']['items.*.name'] ?? '') === 'required|string', 'wildcard rule wrong', $failures);
    check(str_contains((string) ($fr['rules']['user_id'] ?? ''), 'exists:users,id'), 'exists rule wrong', $failures);
}

$store = $data['requests']['App\\Http\\Controllers\\InvoiceController@store'] ?? null;
check(is_array($store) && ($store['formRequest'] ?? null) === 'App\\Http\\Requests\\StoreInvoiceRequest', 'controller FormRequest not detected', $failures);
if (is_array($store)) {
    check(in_array('number', $store['fields'] ?? [], true) && in_array('items.*.name', $store['fields'] ?? [], true), 'FormRequest merge into controller request missing fields', $failures);
    check(($store['rules']['status'] ?? null) === 'required|in:draft,paid,overdue', 'FormRequest merge into controller request missing rules', $failures);
}
$update = $data['requests']['App\\Http\\Controllers\\InvoiceController@update'] ?? null;
if (is_array($update)) {
    foreach (['total', 'number', 'status'] as $field) {
        check(in_array($field, $update['fields'] ?? [], true), 'update request field missing ' . $field, $failures);
    }
    check(($update['rules']['total'] ?? null) === 'required|numeric', 'update validate rule missing', $failures);
}

$enum = $data['enums']['App\\Enums\\InvoiceStatus'] ?? null;
check(is_array($enum), 'enum missing', $failures);
if (is_array($enum)) {
    check(count($enum['cases'] ?? []) === 3, 'enum cases wrong', $failures);
    check(isset($enum['methods']['label'], $enum['methods']['open']), 'enum methods missing', $failures);
}

check(isset($data['translationDetails']['messages.hello']), 'translationDetails messages.hello missing', $failures);
check(($data['translationDetails']['messages.hello']['locale'] ?? null) === 'id' && ($data['translationDetails']['messages.hello']['value'] ?? null) === 'Halo', 'translation locale/value wrong', $failures);
check(($data['translationDetails']['messages.nested.greeting']['value'] ?? null) === 'Hi', 'nested translation missing', $failures);
check(($data['translationDetails']['messages.apples.other']['value'] ?? null) === ':count apples', 'plural translation missing', $failures);
check(($data['translationDetails']['messages.farewell']['locale'] ?? null) === 'id', 'id locale translation missing', $failures);

$alert = $data['components']['alert'] ?? null;
check(is_array($alert) && ($alert['type'] ?? null) === 'anonymous' && in_array('type', $alert['props'] ?? [], true) && in_array('message', $alert['props'] ?? [], true), 'anonymous component alert wrong', $failures);
$input = $data['components']['forms.input'] ?? null;
check(is_array($input) && ($input['type'] ?? null) === 'class' && ($input['class'] ?? null) === 'App\\View\\Components\\Forms\\Input', 'class component forms.input wrong', $failures);
if (is_array($input)) {
    check(in_array('name', $input['props'] ?? [], true) && in_array('type', $input['props'] ?? [], true), 'class component props wrong', $failures);
    check(is_string($input['view'] ?? null) && str_ends_with((string) $input['view'], 'components/forms/input.blade.php'), 'class component view wrong', $failures);
}
check(isset($data['views']['components.alert'], $data['views']['invoices.index']), 'views map incomplete', $failures);

check(($data['viewDataTypes']['invoices.index']['invoices']['type'] ?? null) === 'App\\Models\\Billing\\Invoice[]', 'viewDataTypes invoices.index.invoices wrong: ' . json_encode($data['viewDataTypes']['invoices.index']['invoices'] ?? null), $failures);
check(($data['viewDataTypes']['invoices.index']['title']['type'] ?? null) === 'string', 'viewDataTypes invoices.index.title wrong', $failures);
check(($data['viewDataTypes']['invoices.show']['status']['type'] ?? null) === 'App\\Enums\\InvoiceStatus', 'viewDataTypes enum property wrong', $failures);
check(($data['viewDataTypes']['invoices.preview']['format']['type'] ?? null) === 'string|null', 'viewDataTypes nullable param wrong', $failures);
check(in_array('invoices', $data['viewData']['invoices.index'] ?? [], true), 'viewData compact missing', $failures);

$route = $data['routes']['invoices.preview'] ?? null;
check(is_array($route), 'named route invoices.preview missing', $failures);
if (is_array($route)) {
    $params = $route['parameters'] ?? [];
    check(($params[0]['name'] ?? null) === 'invoice' && ($params[0]['optional'] ?? null) === false, 'route parameter invoice wrong', $failures);
    check(($params[1]['name'] ?? null) === 'format' && ($params[1]['optional'] ?? null) === true, 'route optional parameter format wrong', $failures);
    check(($route['file'] ?? null) !== null && ($route['line'] ?? null) !== null, 'named route routeFile/routeLine missing', $failures);
    check(array_key_exists('domain', $route), 'route domain missing', $failures);
}
$foundEndpoint = null;
foreach ($data['endpoints'] as $ep) {
    if (($ep['uri'] ?? '') === 'invoices/{invoice}/preview/{format?}') {
        $foundEndpoint = $ep;
        break;
    }
}
check(is_array($foundEndpoint), 'endpoint with parameters missing', $failures);
if (is_array($foundEndpoint)) {
    check(count($foundEndpoint['parameters'] ?? []) === 2, 'endpoint parameters wrong', $failures);
}
$resourceMapped = false;
foreach ($data['endpoints'] as $ep) {
    if (($ep['action'] ?? '') === 'App\\Http\\Controllers\\InvoiceController@index' && ($ep['file'] ?? null) !== null) {
        $resourceMapped = true;
    }
}
check($resourceMapped, 'apiResource routeFile mapping missing', $failures);

check(isset($data['controllers']['App\\Http\\Controllers\\InvoiceController']), 'controller missing', $failures);
if (isset($data['controllers']['App\\Http\\Controllers\\InvoiceController'])) {
    $views = $data['controllers']['App\\Http\\Controllers\\InvoiceController']['views'] ?? [];
    check(in_array('invoices.index', $views, true) && in_array('invoices.show', $views, true), 'controller views missing', $failures);
}
check(isset($data['policies']['App\\Policies\\InvoicePolicy']), 'policy missing', $failures);

// Symbols must read the new sections.
require $lsp . '/src/Symbols.php';
$symbolsFile = '/tmp/opencode/introspect-v2-symbols.json';
file_put_contents($symbolsFile, $result['out']);
$symbols = new LaravelLsp\Symbols($symbolsFile);
check($symbols->tables() !== [] && in_array('invoices', $symbols->tables(), true), 'Symbols::tables not reading', $failures);
check(isset($symbols->components()['forms.input']), 'Symbols::components not reading', $failures);
check($symbols->translationDetails() !== [], 'Symbols::translationDetails not reading', $failures);
check($symbols->viewDataTypes() !== [], 'Symbols::viewDataTypes not reading', $failures);
check(isset($symbols->gates()['manage-invoices']), 'Symbols::gates not reading', $failures);
check(isset($symbols->customDirectives()['datetime']), 'Symbols::customDirectives not reading', $failures);
check(isset($symbols->middlewareAliases()['role']), 'Symbols::middlewareAliases not reading', $failures);

// Real project smoke.
$real = runCmd([PHP_BINARY, $lsp . '/bin/introspect.php', $source], $realErr);
check($real['code'] === 0, 'real project exit code ' . $real['code'], $failures);
$realData = json_decode($real['out'], true);
check(is_array($realData), 'real project output not valid JSON', $failures);
if (is_array($realData)) {
    check(isset($realData['models']['App\\Models\\Issue']), 'real project model missing', $failures);
    check(isset($realData['controllers']['App\\Http\\Controllers\\Api\\ProviderController']), 'real project controller missing', $failures);
    check(($realData['models']['App\\Models\\Issue']['relations']['activity']['related'] ?? null) === 'App\\Models\\Activity', 'real project Issue relation missing', $failures);
    check(in_array('invoices', $realData['tables'], true) === false && in_array('users', $realData['tables'], true), 'real project tables wrong', $failures);
}

if ($failures !== []) {
    echo "failed:\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
echo "all good\n";
exit(0);
