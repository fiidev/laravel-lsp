<?php

declare(strict_types=1);

require __DIR__ . '/assert.php';

function make_fixture_run(array $command, ?string $cwd = null, float $timeout = 180.0): array
{
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = @proc_open($command, $descriptors, $pipes, $cwd);
    if (!is_resource($process)) {
        return ['code' => 127, 'out' => '', 'err' => 'could not start: ' . implode(' ', $command)];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $err = '';
    $deadline = microtime(true) + $timeout;
    $code = null;
    $timedOut = false;
    while (true) {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            $timedOut = true;
            proc_terminate($process, 9);
            $err .= "\n[timeout after {$timeout}s]";
            $code = 124;
            break;
        }
        $read = [$pipes[1], $pipes[2]];
        $write = null;
        $except = null;
        $changed = @stream_select($read, $write, $except, 0, (int) min(200000, $remaining * 1e6));
        if ($changed === false) {
            usleep(10000);
        } elseif ($changed > 0) {
            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || $chunk === '') {
                    continue;
                }
                if ($stream === $pipes[1]) {
                    $out .= $chunk;
                } else {
                    $err .= $chunk;
                }
            }
        }
        $status = proc_get_status($process);
        if (!$status['running']) {
            if (!$timedOut) {
                stream_set_blocking($pipes[1], true);
                stream_set_blocking($pipes[2], true);
                $out .= (string) stream_get_contents($pipes[1]);
                $err .= (string) stream_get_contents($pipes[2]);
            }
            $code = $status['exitcode'];
            break;
        }
    }
    if ($timedOut) {
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closed = proc_close($process);
    if ($code === null || $code < 0) {
        $code = $closed;
    }

    return ['code' => (int) $code, 'out' => $out, 'err' => $err];
}

function make_fixture_fail(string $message, string $extra = ''): never
{
    fwrite(STDERR, 'make-fixture: ' . $message . "\n");
    if ($extra !== '') {
        fwrite(STDERR, rtrim($extra) . "\n");
    }
    exit(1);
}

function make_fixture_insert_method_end(string $source, string $method, string $addition): ?string
{
    $tokens = token_get_all($source);
    $offsets = [];
    $offset = 0;
    foreach ($tokens as $index => $token) {
        $offsets[$index] = $offset;
        $offset += strlen(is_array($token) ? $token[1] : $token);
    }
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count) {
            $tok = $tokens[$j];
            if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $j++;
                continue;
            }
            break;
        }
        if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $method) {
            continue;
        }
        for ($k = $j + 1; $k < $count; $k++) {
            if ($tokens[$k] !== '{') {
                continue;
            }
            $depth = 0;
            for ($m = $k; $m < $count; $m++) {
                $inner = $tokens[$m];
                if ($inner === '{' || (is_array($inner) && in_array($inner[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif ($inner === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $braceOffset = $offsets[$m];
                        $prefix = substr($source, 0, $braceOffset);
                        $newline = strrpos($prefix, "\n");
                        $lineStart = $newline === false ? 0 : $newline + 1;
                        $insertAt = $braceOffset;
                        if (trim(substr($source, $lineStart, $braceOffset - $lineStart)) === '') {
                            $insertAt = $lineStart;
                        }

                        return substr($source, 0, $insertAt) . $addition . substr($source, $insertAt);
                    }
                }
            }
            break;
        }
    }

    return null;
}

$version = '3';
$target = isset($argv[1]) && $argv[1] !== '' ? $argv[1] : test_fixture_dir();
$target = rtrim($target, '/');
if ($target === '') {
    make_fixture_fail('empty fixture target');
}
$source = getenv('LSP_FIXTURE_SOURCE');
if (!is_string($source) || $source === '') {
    $source = '/home/fiidev/Projects/01_MODULE_SERVER/backend';
}
$source = rtrim($source, '/');
$markerFile = $target . '/.lsp-fixture-version';
$marker = is_file($markerFile) ? trim((string) file_get_contents($markerFile)) : null;

if (is_dir($target) && $marker === $version && is_file($target . '/vendor/autoload.php')) {
    echo 'fixture ready: ', realpath($target) ?: $target, "\n";
    exit(0);
}

if (!is_dir($source) || !is_file($source . '/vendor/autoload.php')) {
    make_fixture_fail("fixture source is not usable: {$source}");
}
$sourceReal = realpath($source) ?: $source;

if ($marker !== null && $marker !== $version) {
    $targetReal = realpath($target);
    $home = getenv('HOME');
    $homeReal = is_string($home) && $home !== '' ? realpath($home) : false;
    if ($targetReal === false || $targetReal === '/' || $targetReal === $sourceReal || $targetReal === $homeReal) {
        make_fixture_fail("refusing to remove fixture target: {$target}");
    }
    $removed = make_fixture_run(['rm', '-rf', '--', $target]);
    if ($removed['code'] !== 0) {
        make_fixture_fail('could not remove stale fixture', $removed['err']);
    }
}

if (!is_dir($target) && !mkdir($target, 0777, true) && !is_dir($target)) {
    make_fixture_fail("cannot create fixture directory: {$target}");
}
$targetReal = realpath($target) ?: $target;
if ($targetReal === $sourceReal) {
    make_fixture_fail('fixture target must differ from the fixture source');
}
$copy = make_fixture_run(['cp', '-a', $source . '/.', $target . '/']);
if ($copy['code'] !== 0) {
    make_fixture_fail('could not copy base project into fixture', $copy['err']);
}

$write = static function (string $relative, string $content) use ($target): void {
    $path = $target . '/' . $relative;
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        make_fixture_fail("cannot create directory: {$dir}");
    }
    if (file_put_contents($path, $content) === false) {
        make_fixture_fail("cannot write file: {$path}");
    }
};

$write('app/Models/Billing/Invoice.php', <<<'PHP'
<?php

namespace App\Models\Billing;

use App\Enums\InvoiceStatus;
use App\Models\InvoiceItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    protected $table = 'invoices';

    protected $fillable = [
        'user_id',
        'number',
        'status',
        'total',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'total' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query->where('status', InvoiceStatus::Sent->value)->whereNull('paid_at');
    }

    public function getLabelAttribute(): string
    {
        $status = $this->status;

        return $this->number . ' (' . ($status instanceof InvoiceStatus ? $status->value : (string) $status) . ')';
    }

    public function totalWithTax(): Attribute
    {
        return Attribute::get(fn (): float => round(((float) $this->total) * 1.11, 2));
    }
}
PHP);

$write('app/Models/InvoiceItem.php', <<<'PHP'
<?php

namespace App\Models;

use App\Models\Billing\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    protected $table = 'invoice_items';

    protected $fillable = [
        'invoice_id',
        'description',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
PHP);

$write('app/Enums/InvoiceStatus.php', <<<'PHP'
<?php

namespace App\Enums;

enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Paid = 'paid';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Sent => 'Sent',
            self::Paid => 'Paid',
            self::Void => 'Void',
        };
    }

    public function isFinal(): bool
    {
        return $this === self::Paid || $this === self::Void;
    }
}
PHP);

$write('app/Http/Requests/StoreInvoiceRequest.php', <<<'PHP'
<?php

namespace App\Http\Requests;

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
            'number' => ['required', 'string', 'max:50'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'status' => ['required', Rule::in(['draft', 'sent'])],
            'items' => 'required|array',
            'items.*.description' => 'required|string',
            'items.*.amount' => 'required|numeric|min:0',
            'total' => 'required|numeric',
        ];
    }
}
PHP);

$write('app/Http/Requests/UpdateInvoiceRequest.php', <<<'PHP'
<?php

namespace App\Http\Requests;

use App\Enums\InvoiceStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'number' => ['sometimes', 'string', 'max:50'],
            'status' => ['sometimes', Rule::enum(InvoiceStatus::class)],
            'items' => 'sometimes|array',
            'items.*.id' => 'sometimes|integer',
            'items.*.description' => 'sometimes|string',
            'items.*.amount' => 'sometimes|numeric|min:0',
            'total' => 'sometimes|numeric',
        ];
    }
}
PHP);

$write('app/Http/Controllers/Api/InvoiceController.php', <<<'PHP'
<?php

namespace App\Http\Controllers\Api;

use App\Enums\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreInvoiceRequest;
use App\Http\Requests\UpdateInvoiceRequest;
use App\Models\Billing\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InvoiceController extends Controller
{
    public function index(Request $request): View
    {
        $statuses = InvoiceStatus::cases();

        return view('invoices.index', [
            'invoices' => Invoice::with('user')->get(),
            'title' => 'Invoices',
            'statuses' => $statuses,
        ]);
    }

    public function show(Invoice $invoice): View
    {
        $invoice->load('items');

        return view('invoices.show', [
            'invoice' => $invoice,
            'title' => $invoice->number,
        ]);
    }

    public function store(StoreInvoiceRequest $request): JsonResponse
    {
        $data = $request->validated();

        $request->validate([
            'number' => ['required', 'string', 'max:50'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'status' => ['required', Rule::in(['draft', 'sent'])],
            'items' => ['required', 'array'],
            'items.*.description' => ['required', 'string'],
            'items.*.amount' => ['required', 'numeric', 'min:0'],
            'total' => ['required', 'numeric'],
        ]);

        $invoice = Invoice::create($data);

        return response()->json([
            'status' => 'success',
            'data' => $invoice,
        ], 201);
    }

    public function update(UpdateInvoiceRequest $request, Invoice $invoice): JsonResponse
    {
        $data = $request->validated();

        $invoice->update($data);

        return response()->json([
            'status' => 'success',
            'data' => $invoice,
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $filters = $request->only(['status', 'from', 'to']);

        $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'sent', 'paid', 'void'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $status = $request->input('status');

        return response()->json([
            'status' => 'success',
            'filters' => $filters,
            'overdue' => Invoice::overdue()->count(),
            'selected_status' => $status,
        ]);
    }

    public function destroy(Invoice $invoice): Response
    {
        $invoice->delete();

        return response()->noContent();
    }
}
PHP);

$write('app/Policies/InvoicePolicy.php', <<<'PHP'
<?php

namespace App\Policies;

use App\Models\Billing\Invoice;
use App\Models\User;

class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $user->id === $invoice->user_id || $user->role === 'admin';
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return $user->id === $invoice->user_id || $user->role === 'admin';
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        return $user->role === 'admin';
    }

    public function finalize(User $user, Invoice $invoice): bool
    {
        return $user->role === 'admin';
    }
}
PHP);

$write('lang/en/messages.php', <<<'PHP'
<?php

return [
    'welcome' => 'Welcome to our application',
    'hello' => 'Hello :name',
    'apples' => [
        'one' => 'We have one apple.',
        'other' => 'We have :count apples.',
    ],
    'invoices' => [
        'title' => 'Invoices',
        'created' => 'Invoice :number was created',
        'status' => [
            'draft' => 'Draft',
            'sent' => 'Sent',
            'paid' => 'Paid',
        ],
    ],
];
PHP);

$write('lang/id/messages.php', <<<'PHP'
<?php

return [
    'welcome' => 'Selamat datang di aplikasi kami',
    'hello' => 'Halo :name',
    'apples' => [
        'one' => 'Kami memiliki satu apel.',
        'other' => 'Kami memiliki :count apel.',
    ],
    'invoices' => [
        'title' => 'Faktur',
        'created' => 'Faktur :number telah dibuat',
        'status' => [
            'draft' => 'Draf',
            'sent' => 'Terkirim',
            'paid' => 'Lunas',
        ],
    ],
];
PHP);

$write('lang/en.json', <<<'JSON'
{
    "Hello world": "Hello world",
    "Invoice :number": "Invoice :number"
}
JSON);

$write('resources/views/layouts/app.blade.php', <<<'BLADE'
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>@yield('title', config('app.name'))</title>
</head>
<body>
    <main>
        @yield('content')
    </main>
</body>
</html>
BLADE);

$write('resources/views/partials/footer.blade.php', <<<'BLADE'
<footer>
    <p>Generated at @datetime(now()).</p>
</footer>
BLADE);

$write('resources/views/components/alert.blade.php', <<<'BLADE'
@props(['type' => 'info', 'message'])

<div {{ $attributes->merge(['class' => 'alert alert-' . $type]) }} role="alert">
    {{ $message ?? '' }}
</div>
BLADE);

$write('resources/views/components/forms/input.blade.php', <<<'BLADE'
<div class="form-group">
    <label for="{{ $name }}">{{ $label }}</label>
    <input id="{{ $name }}" name="{{ $name }}" value="{{ $value ?? '' }}" {{ $attributes }} />
</div>
BLADE);

$write('resources/views/invoices/index.blade.php', <<<'BLADE'
@extends('layouts.app')

@section('title', $title)

@section('content')
    <h1>{{ $title }}</h1>

    <x-alert type="info" :message="$title" />

    <ul>
        @foreach($invoices as $invoice)
            <li>
                <a href="{{ route('invoices.show', $invoice) }}">{{ $invoice->number }}</a>
                <span>{{ $invoice->status->label() }}</span>
                <span>{{ $invoice->total_with_tax }}</span>
            </li>
        @endforeach
    </ul>

    <ul>
        @foreach($statuses as $status)
            <li>{{ $status->label() }}</li>
        @endforeach
    </ul>

    <x-forms.input name="number" label="Number" />

    @include('partials.footer')
@endsection
BLADE);

$write('resources/views/invoices/show.blade.php', <<<'BLADE'
@extends('layouts.app')

@section('title', $title)

@section('content')
    <h1>Invoice {{ $invoice->number }}</h1>
    <p>Status: {{ $invoice->status->label() }}</p>
    <p>Total: {{ $invoice->total }}</p>
    @include('partials.footer')
@endsection
BLADE);

$write('app/View/Components/Forms/Input.php', <<<'PHP'
<?php

namespace App\View\Components\Forms;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class Input extends Component
{
    public function __construct(
        public string $name,
        public string $label,
        public string $value = '',
    ) {
    }

    public function render(): View
    {
        return view('components.forms.input');
    }
}
PHP);

$providerPath = $target . '/app/Providers/AppServiceProvider.php';
$provider = is_file($providerPath) ? (string) file_get_contents($providerPath) : null;
if ($provider === null) {
    make_fixture_fail('missing app/Providers/AppServiceProvider.php');
}
if (!str_contains($provider, 'laravel-lsp fixture provider additions')) {
    $addition = "\n" . <<<'PHP'
        // laravel-lsp fixture provider additions
        \Illuminate\Support\Facades\Blade::directive('datetime', fn ($expression) => "<?php echo ($expression)->format('Y-m-d'); ?>");
        \Illuminate\Support\Facades\Gate::define('manage-invoices', fn ($user) => true);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\Billing\Invoice::class, \App\Policies\InvoicePolicy::class);

PHP;
    $updated = make_fixture_insert_method_end($provider, 'boot', $addition);
    if ($updated === null) {
        make_fixture_fail('could not find AppServiceProvider::boot()');
    }
    $write('app/Providers/AppServiceProvider.php', $updated);
}

$userPath = $target . '/app/Models/User.php';
$user = is_file($userPath) ? (string) file_get_contents($userPath) : null;
if ($user === null) {
    make_fixture_fail('missing app/Models/User.php');
}
if (!str_contains($user, 'function invoices(')) {
    $addition = "\n" . <<<'PHP'
    public function invoices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Billing\Invoice::class);
    }

PHP;
    $close = strrpos($user, '}');
    if ($close === false) {
        make_fixture_fail('could not find User class closing brace');
    }
    $prefix = substr($user, 0, $close);
    $newline = strrpos($prefix, "\n");
    $lineStart = $newline === false ? 0 : $newline + 1;
    $insertAt = trim(substr($user, $lineStart, $close - $lineStart)) === '' ? $lineStart : $close;
    $user = substr($user, 0, $insertAt) . $addition . substr($user, $insertAt);
    $write('app/Models/User.php', $user);
}

$routesPath = $target . '/routes/api.php';
$routes = is_file($routesPath) ? (string) file_get_contents($routesPath) : "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n";
if (!str_contains($routes, 'BEGIN laravel-lsp fixture routes')) {
    $routes = rtrim($routes) . "\n\n" . <<<'PHP'
// BEGIN laravel-lsp fixture routes
Route::middleware('role:admin')->group(function () {
    Route::get('/invoices/summary/{period?}', [\App\Http\Controllers\Api\InvoiceController::class, 'summary'])->name('invoices.summary');
    Route::get('/invoices', [\App\Http\Controllers\Api\InvoiceController::class, 'index'])->name('invoices.index');
    Route::post('/invoices', [\App\Http\Controllers\Api\InvoiceController::class, 'store'])->name('invoices.store');
    Route::get('/invoices/{invoice}', [\App\Http\Controllers\Api\InvoiceController::class, 'show'])->name('invoices.show');
    Route::put('/invoices/{invoice}', [\App\Http\Controllers\Api\InvoiceController::class, 'update'])->name('invoices.update');
    Route::delete('/invoices/{invoice}', [\App\Http\Controllers\Api\InvoiceController::class, 'destroy'])->name('invoices.destroy');
});
// END laravel-lsp fixture routes

PHP;
    $write('routes/api.php', $routes);
}

$dbPath = $target . '/database/database.sqlite';
if (!is_file($dbPath) && !touch($dbPath)) {
    make_fixture_fail("cannot create sqlite database: {$dbPath}");
}
try {
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('DROP TABLE IF EXISTS invoice_items');
    $pdo->exec('DROP TABLE IF EXISTS invoices');
    $pdo->exec(<<<'SQL'
CREATE TABLE invoices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    number VARCHAR(50) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'draft',
    total NUMERIC NOT NULL DEFAULT 0,
    paid_at DATETIME NULL,
    created_at DATETIME NULL,
    updated_at DATETIME NULL
)
SQL);
    $pdo->exec(<<<'SQL'
CREATE TABLE invoice_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    invoice_id INTEGER NOT NULL,
    description VARCHAR(255) NOT NULL,
    amount NUMERIC NOT NULL DEFAULT 0,
    created_at DATETIME NULL,
    updated_at DATETIME NULL
)
SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS invoices_status_index ON invoices (status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS invoice_items_invoice_id_index ON invoice_items (invoice_id)');
} catch (Throwable $exception) {
    make_fixture_fail('could not prepare sqlite tables: ' . $exception->getMessage());
}

$composer = make_fixture_run(['composer', 'dump-autoload', '--no-scripts', '--quiet'], $target, 120.0);
if ($composer['code'] !== 0) {
    make_fixture_fail('composer dump-autoload failed', $composer['out'] . "\n" . $composer['err']);
}

$probeScript = <<<'PHP'
require 'vendor/autoload.php';
var_dump(class_exists('App\Models\Billing\Invoice'));
PHP;
$probe = make_fixture_run([PHP_BINARY, '-r', $probeScript], $target, 30.0);
if ($probe['code'] !== 0 || !str_contains($probe['out'], 'bool(true)')) {
    make_fixture_fail('new fixture classes do not autoload', $probe['out'] . "\n" . $probe['err']);
}

$artisan = make_fixture_run([PHP_BINARY, 'artisan', '--version'], $target, 60.0);
if ($artisan['code'] !== 0) {
    make_fixture_fail('php artisan --version failed', $artisan['out'] . "\n" . $artisan['err']);
}

$introspectScript = dirname(__DIR__) . '/bin/introspect.php';
$introspect = make_fixture_run([PHP_BINARY, $introspectScript, $target], $target, 180.0);
if ($introspect['code'] !== 0) {
    make_fixture_fail('introspection failed on fixture', $introspect['out'] . "\n" . $introspect['err']);
}
$decoded = json_decode($introspect['out'], true);
if (!is_array($decoded)) {
    make_fixture_fail('introspection did not return valid JSON', $introspect['out'] . "\n" . $introspect['err']);
}

if (file_put_contents($markerFile, $version . "\n") === false) {
    make_fixture_fail("cannot write marker file: {$markerFile}");
}

echo 'fixture ready: ', realpath($target) ?: $target, "\n";
