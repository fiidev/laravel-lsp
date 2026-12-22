<?php

declare(strict_types=1);

require __DIR__ . '/../src/Symbols.php';
require __DIR__ . '/../src/References.php';

use LaravelLsp\References;
use LaravelLsp\Symbols;

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$checks = 0;
$failures = [];

function check(bool $condition, string $message): void
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures[] = $message;
    }
}

function writeFile(string $path, string $content): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents($path, $content);
}

/**
 * @return array{0:int,1:int}
 */
function caretOn(string $text, string $lineContains, string $value, int $occurrence = 0): array
{
    $lines = explode("\n", $text);
    foreach ($lines as $index => $line) {
        if (!str_contains($line, $lineContains)) {
            continue;
        }
        $offset = 0;
        $found = -1;
        for ($i = 0; $i <= $occurrence; $i++) {
            $pos = strpos($line, $value, $offset);
            if ($pos === false) {
                $found = -1;
                break;
            }
            $found = $pos;
            $offset = $pos + 1;
        }
        if ($found >= 0) {
            return [$index, $found];
        }
    }
    throw new RuntimeException("caret not found: {$lineContains} / {$value}");
}

function lineStartsOf(string $text): array
{
    $starts = [0];
    $pos = 0;
    while (($found = strpos($text, "\n", $pos)) !== false) {
        $starts[] = $found + 1;
        $pos = $found + 1;
    }

    return $starts;
}

function offsetOf(string $text, array $position): int
{
    $starts = lineStartsOf($text);
    $line = (int) $position['line'];
    $start = $starts[$line] ?? strlen($text);

    return $start + (int) $position['character'];
}

function rangeText(string $text, array $range): string
{
    $start = offsetOf($text, $range['start']);
    $end = offsetOf($text, $range['end']);

    return substr($text, $start, $end - $start);
}

function applyChanges(string $text, array $edits): string
{
    $edits = array_values($edits);
    usort($edits, static function (array $a, array $b) use ($text): int {
        return offsetOf($text, $b['range']['start']) <=> offsetOf($text, $a['range']['start']);
    });
    foreach ($edits as $edit) {
        $start = offsetOf($text, $edit['range']['start']);
        $end = offsetOf($text, $edit['range']['end']);
        $text = substr($text, 0, $start) . $edit['newText'] . substr($text, $end);
    }

    return $text;
}

function removeTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
    } catch (Throwable) {
    }
    @rmdir($dir);
}

$base = is_dir('/tmp/opencode') ? '/tmp/opencode' : sys_get_temp_dir();
$tmp = rtrim($base, '/') . '/laravel-lsp-refs-' . getmypid() . '-' . substr(bin2hex(random_bytes(4)), 0, 6);
$root = $tmp . '/project';

try {
    writeFile($root . '/config/app.php', <<<'PHP'
<?php

return [
    'name' => 'Laravel',
    'nested' => [
        'key' => 'value',
    ],
];
PHP);
    writeFile($root . '/lang/en/messages.php', <<<'PHP'
<?php

return [
    'hello' => 'Hello',
    'nested' => [
        'bye' => 'Bye',
    ],
];
PHP);
    writeFile($root . '/routes/web.php', <<<'PHP'
<?php

use Illuminate\Support\Facades\Route;

Route::get('/invoices', [\App\Http\Controllers\InvoiceController::class, 'index'])->name('invoices.index');
Route::get('/health', fn () => 'ok')->name('health');
PHP);
    writeFile($root . '/app/Http/Controllers/InvoiceController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class InvoiceController
{
    public function index()
    {
        $url = route('invoices.index');
        $name = config('app.name');
        $nested = config('app.nested.key');
        $msg = __('messages.hello');
        $view = view('home');

        return $url . $name . $nested . $msg . $view;
    }

    public function show()
    {
        // route('invoices.index') inside a comment
        $random = 'invoices.index';

        return $random;
    }
}
PHP);
    writeFile($root . '/app/Support/Other.php', <<<'PHP'
<?php

$other = route('invoices.index');
PHP);
    writeFile($root . '/resources/views/layouts/app.blade.php', "<html><body>@yield('content')</body></html>\n");
    writeFile($root . '/resources/views/partials/footer.blade.php', "<footer>ok</footer>\n");
    writeFile($root . '/resources/views/components/alert.blade.php', "<div>{{ \$slot ?? '' }}</div>\n");
    writeFile($root . '/resources/views/home.blade.php', <<<'BLADE'
@extends('layouts.app')

@section('content')
    {{-- <x-alert /> --}}
    @include('partials.footer')
    <x-alert type="info" />
    <a href="{{ route('invoices.index') }}">Invoices</a>
    <p>{{ config('app.name') }}</p>
    <p>{{ __('messages.hello') }}</p>
@endsection
BLADE);
    writeFile($root . '/resources/views/other.blade.php', <<<'BLADE'
<section>
    <x-alert :message="'Hi'" />
    <x-alert></x-alert>
</section>
BLADE);

    $symbolsFile = $tmp . '/symbols.json';
    file_put_contents($symbolsFile, json_encode([
        'project' => $root,
        'config' => [
            'app' => ['file' => $root . '/config/app.php', 'leaf' => false],
            'app.name' => ['file' => $root . '/config/app.php', 'leaf' => true],
            'app.nested' => ['file' => $root . '/config/app.php', 'leaf' => false],
            'app.nested.key' => ['file' => $root . '/config/app.php', 'leaf' => true],
        ],
        'views' => [
            'home' => $root . '/resources/views/home.blade.php',
            'other' => $root . '/resources/views/other.blade.php',
            'layouts.app' => $root . '/resources/views/layouts/app.blade.php',
            'partials.footer' => $root . '/resources/views/partials/footer.blade.php',
            'components.alert' => $root . '/resources/views/components/alert.blade.php',
        ],
        'routes' => [
            'invoices.index' => [
                'uri' => 'invoices',
                'methods' => ['GET'],
                'action' => 'App\\Http\\Controllers\\InvoiceController@index',
                'file' => null,
                'line' => null,
                'routeFile' => $root . '/routes/web.php',
                'routeLine' => 5,
            ],
        ],
        'translations' => [
            'messages.hello' => $root . '/lang/en/messages.php',
            'messages.nested.bye' => $root . '/lang/en/messages.php',
        ],
        'components' => [
            'alert' => ['view' => $root . '/resources/views/components/alert.blade.php', 'type' => 'anonymous'],
        ],
    ], JSON_PRETTY_PRINT));
    $refs = new References(new Symbols($symbolsFile), $root);

    $ctrlPath = $root . '/app/Http/Controllers/InvoiceController.php';
    $ctrlText = (string) file_get_contents($ctrlPath);
    $ctrlUri = 'file://' . $ctrlPath;
    $routesPath = $root . '/routes/web.php';
    $routesText = (string) file_get_contents($routesPath);
    $routesUri = 'file://' . $routesPath;
    $otherPath = $root . '/app/Support/Other.php';
    $otherText = (string) file_get_contents($otherPath);
    $otherUri = 'file://' . $otherPath;
    $homePath = $root . '/resources/views/home.blade.php';
    $homeText = (string) file_get_contents($homePath);
    $homeUri = 'file://' . $homePath;
    $otherBladePath = $root . '/resources/views/other.blade.php';
    $otherBladeText = (string) file_get_contents($otherBladePath);
    $otherBladeUri = 'file://' . $otherBladePath;
    $alertPath = $root . '/resources/views/components/alert.blade.php';
    $alertUri = 'file://' . $alertPath;
    $configPath = $root . '/config/app.php';
    $configText = (string) file_get_contents($configPath);
    $configUri = 'file://' . $configPath;
    $langPath = $root . '/lang/en/messages.php';
    $langText = (string) file_get_contents($langPath);
    $langUri = 'file://' . $langPath;
    $footerPath = $root . '/resources/views/partials/footer.blade.php';
    $footerUri = 'file://' . $footerPath;

    /* routes -------------------------------------------------------------- */
    [$line, $char] = caretOn($ctrlText, "route('invoices.index')", 'invoices.index');
    $routeRefs = $refs->references($ctrlUri, $ctrlText, $ctrlPath, $line, $char);
    check(is_array($routeRefs), 'route references returns array');
    $routeRefs = is_array($routeRefs) ? $routeRefs : [];
    check(count($routeRefs) >= 2, 'route references >= 2 locations');
    $routeUris = array_column($routeRefs, 'uri');
    check(in_array($routesUri, $routeUris, true), 'route references include declaration route file');
    check(in_array($ctrlUri, $routeUris, true), 'route references include controller file');
    check(in_array($otherUri, $routeUris, true), 'route references include other usage file');
    check(in_array($homeUri, $routeUris, true), 'route references include blade usage file');
    foreach ($routeRefs as $location) {
        check(
            rangeText($routesText, $location['range']) === 'invoices.index'
                || rangeText($ctrlText, $location['range']) === 'invoices.index'
                || rangeText($otherText, $location['range']) === 'invoices.index'
                || rangeText($homeText, $location['range']) === 'invoices.index',
            'route reference range points at route name content'
        );
    }
    $routeRefsNoDecl = $refs->references($ctrlUri, $ctrlText, $ctrlPath, $line, $char, false);
    check(is_array($routeRefsNoDecl), 'route references without declaration returns array');
    check(
        is_array($routeRefsNoDecl) && !in_array($routesUri, array_column($routeRefsNoDecl, 'uri'), true),
        'route references without declaration omits declaration file'
    );

    $prep = $refs->prepareRename($ctrlUri, $ctrlText, $ctrlPath, $line, $char);
    check(is_array($prep), 'route prepareRename returns array');
    check(is_array($prep) && ($prep['placeholder'] ?? null) === 'invoices.index', 'route prepareRename placeholder');
    check(is_array($prep) && rangeText($ctrlText, $prep['range']) === 'invoices.index', 'route prepareRename range');

    $renamed = $refs->rename($ctrlUri, $ctrlText, $ctrlPath, $line, $char, 'invoices.list');
    check(is_array($renamed) && isset($renamed['changes']) && is_array($renamed['changes']), 'route rename returns changes');
    $changes = is_array($renamed) ? ($renamed['changes'] ?? []) : [];
    check(isset($changes[$ctrlUri]), 'route rename changes controller');
    check(isset($changes[$routesUri]), 'route rename changes declaration file');
    check(isset($changes[$otherUri]), 'route rename changes other file');
    check(isset($changes[$homeUri]), 'route rename changes blade file');
    foreach ($changes as $uri => $edits) {
        $original = match ($uri) {
            $ctrlUri => $ctrlText,
            $routesUri => $routesText,
            $otherUri => $otherText,
            $homeUri => $homeText,
            default => '',
        };
        foreach ($edits as $edit) {
            check(rangeText($original, $edit['range']) === 'invoices.index', "route rename old range in {$uri}");
            check($edit['newText'] === 'invoices.list', "route rename newText in {$uri}");
        }
        $applied = applyChanges($original, $edits);
        check(str_contains($applied, 'invoices.list'), "route rename applied contains new name in {$uri}");
    }
    check(isset($changes[$ctrlUri]) && !str_contains(applyChanges($ctrlText, $changes[$ctrlUri]), "route('invoices.index');"), 'route rename removes old controller usage');
    check(isset($changes[$routesUri]) && str_contains(applyChanges($routesText, $changes[$routesUri]), "->name('invoices.list')"), 'route rename rewrites declaration');
    check(isset($changes[$routesUri]) && !str_contains(applyChanges($routesText, $changes[$routesUri]), "->name('invoices.index')"), 'route rename removes old declaration');

    /* config -------------------------------------------------------------- */
    [$line, $char] = caretOn($ctrlText, "config('app.name')", 'app.name');
    $configRefs = $refs->references($ctrlUri, $ctrlText, $ctrlPath, $line, $char);
    check(is_array($configRefs), 'config references returns array');
    $configRefs = is_array($configRefs) ? $configRefs : [];
    $configUris = array_column($configRefs, 'uri');
    check(in_array($configUri, $configUris, true), 'config references include declaration file');
    check(in_array($ctrlUri, $configUris, true), 'config references include controller');
    check(in_array($homeUri, $configUris, true), 'config references include blade');
    foreach ($configRefs as $location) {
        if ($location['uri'] === $configUri) {
            check(rangeText($configText, $location['range']) === 'name', 'config declaration range is key literal');
        } else {
            check(rangeText($ctrlText, $location['range']) === 'app.name'
                || rangeText($homeText, $location['range']) === 'app.name', 'config usage range is key');
        }
    }
    $configRename = $refs->rename($ctrlUri, $ctrlText, $ctrlPath, $line, $char, 'app.title');
    check(is_array($configRename) && isset($configRename['changes']), 'config rename returns changes');
    $configChanges = is_array($configRename) ? ($configRename['changes'] ?? []) : [];
    check(isset($configChanges[$configUri]), 'config rename changes declaration file');
    check(isset($configChanges[$ctrlUri]), 'config rename changes controller');
    check(isset($configChanges[$homeUri]), 'config rename changes blade');
    if (isset($configChanges[$configUri][0])) {
        check($configChanges[$configUri][0]['newText'] === 'title', 'config rename declaration newText is leaf key');
        $appliedConfig = applyChanges($configText, $configChanges[$configUri]);
        check(str_contains($appliedConfig, "'title' => 'Laravel'"), 'config rename rewrites declaration key');
        check(!str_contains($appliedConfig, "'name' => 'Laravel'"), 'config rename removes old declaration key');
    }
    if (isset($configChanges[$ctrlUri])) {
        $appliedCtrl = applyChanges($ctrlText, $configChanges[$ctrlUri]);
        check(str_contains($appliedCtrl, "config('app.title')"), 'config rename rewrites controller usage');
        check(!str_contains($appliedCtrl, "config('app.name')"), 'config rename removes old controller usage');
    }
    if (isset($configChanges[$homeUri])) {
        $appliedHome = applyChanges($homeText, $configChanges[$homeUri]);
        check(str_contains($appliedHome, "config('app.title')"), 'config rename rewrites blade usage');
    }

    [$line, $char] = caretOn($ctrlText, "config('app.nested.key')", 'app.nested.key');
    $nestedRefs = $refs->references($ctrlUri, $ctrlText, $ctrlPath, $line, $char);
    check(is_array($nestedRefs) && count($nestedRefs) >= 2, 'nested config references resolve declaration');
    $nestedDeclFound = false;
    foreach (is_array($nestedRefs) ? $nestedRefs : [] as $location) {
        if ($location['uri'] === $configUri && rangeText($configText, $location['range']) === 'key') {
            $nestedDeclFound = true;
        }
    }
    check($nestedDeclFound, 'nested config declaration range points at nested key literal');

    /* translations -------------------------------------------------------- */
    [$line, $char] = caretOn($ctrlText, "__('messages.hello')", 'messages.hello');
    $transRefs = $refs->references($ctrlUri, $ctrlText, $ctrlPath, $line, $char);
    check(is_array($transRefs), 'translation references returns array');
    $transRefs = is_array($transRefs) ? $transRefs : [];
    $transUris = array_column($transRefs, 'uri');
    check(in_array($langUri, $transUris, true), 'translation references include lang file');
    check(in_array($ctrlUri, $transUris, true), 'translation references include controller');
    check(in_array($homeUri, $transUris, true), 'translation references include blade');
    foreach ($transRefs as $location) {
        if ($location['uri'] === $langUri) {
            check(rangeText($langText, $location['range']) === 'hello', 'translation declaration range is key literal');
        } else {
            check(rangeText($ctrlText, $location['range']) === 'messages.hello'
                || rangeText($homeText, $location['range']) === 'messages.hello', 'translation usage range is key');
        }
    }
    $transRename = $refs->rename($ctrlUri, $ctrlText, $ctrlPath, $line, $char, 'messages.greeting');
    check(is_array($transRename) && isset($transRename['changes']), 'translation rename returns changes');
    $transChanges = is_array($transRename) ? ($transRename['changes'] ?? []) : [];
    check(isset($transChanges[$langUri]), 'translation rename changes lang file');
    check(isset($transChanges[$ctrlUri]), 'translation rename changes controller');
    if (isset($transChanges[$langUri][0])) {
        check($transChanges[$langUri][0]['newText'] === 'greeting', 'translation rename declaration newText is leaf key');
        $appliedLang = applyChanges($langText, $transChanges[$langUri]);
        check(str_contains($appliedLang, "'greeting' => 'Hello'"), 'translation rename rewrites declaration key');
        check(!str_contains($appliedLang, "'hello' => 'Hello'"), 'translation rename removes old declaration key');
    }
    if (isset($transChanges[$ctrlUri])) {
        $appliedCtrl = applyChanges($ctrlText, $transChanges[$ctrlUri]);
        check(str_contains($appliedCtrl, "__('messages.greeting')"), 'translation rename rewrites controller usage');
        check(!str_contains($appliedCtrl, "__('messages.hello')"), 'translation rename removes old controller usage');
    }

    /* views --------------------------------------------------------------- */
    [$line, $char] = caretOn($ctrlText, "view('home')", 'home');
    $viewRefs = $refs->references($ctrlUri, $ctrlText, $ctrlPath, $line, $char);
    check(is_array($viewRefs), 'view references returns array');
    $viewRefs = is_array($viewRefs) ? $viewRefs : [];
    $viewUris = array_column($viewRefs, 'uri');
    check(in_array($homeUri, $viewUris, true), 'view references include view file declaration');
    check(in_array($ctrlUri, $viewUris, true), 'view references include controller usage');
    $viewRename = $refs->rename($ctrlUri, $ctrlText, $ctrlPath, $line, $char, 'welcome');
    check(is_array($viewRename) && isset($viewRename['changes']), 'view rename returns changes');
    $viewChanges = is_array($viewRename) ? ($viewRename['changes'] ?? []) : [];
    check(isset($viewChanges[$ctrlUri]), 'view rename changes controller usage');
    check(!isset($viewChanges[$homeUri]), 'view rename does not rewrite view declaration file');
    if (isset($viewChanges[$ctrlUri])) {
        $appliedCtrl = applyChanges($ctrlText, $viewChanges[$ctrlUri]);
        check(str_contains($appliedCtrl, "view('welcome')"), 'view rename rewrites controller usage');
        check(!str_contains($appliedCtrl, "view('home')"), 'view rename removes old view usage');
    }
    check(is_file($homePath), 'view rename leaves view file in place');

    [$line, $char] = caretOn($homeText, "@include('partials.footer')", 'partials.footer');
    $includeRefs = $refs->references($homeUri, $homeText, $homePath, $line, $char);
    check(is_array($includeRefs), '@include references returns array');
    $includeUris = is_array($includeRefs) ? array_column($includeRefs, 'uri') : [];
    check(in_array($footerUri, $includeUris, true), '@include references include partial file');
    check(in_array($homeUri, $includeUris, true), '@include references include blade file');
    $includeRename = $refs->rename($homeUri, $homeText, $homePath, $line, $char, 'partials.credits');
    check(is_array($includeRename) && isset($includeRename['changes'][$homeUri]), '@include rename rewrites blade file');
    if (is_array($includeRename) && isset($includeRename['changes'][$homeUri])) {
        $appliedHome = applyChanges($homeText, $includeRename['changes'][$homeUri]);
        check(str_contains($appliedHome, "@include('partials.credits')"), '@include rename new name present');
        check(!str_contains($appliedHome, "@include('partials.footer')"), '@include rename old name gone');
    }
    check(is_file($footerPath), '@include rename leaves partial file in place');

    /* components ---------------------------------------------------------- */
    [$line, $char] = caretOn($homeText, '<x-alert type="info"', 'alert');
    $compRefs = $refs->references($homeUri, $homeText, $homePath, $line, $char);
    check(is_array($compRefs), 'component references returns array');
    $compRefs = is_array($compRefs) ? $compRefs : [];
    $compUris = array_column($compRefs, 'uri');
    check(in_array($alertUri, $compUris, true), 'component references include component file');
    check(in_array($homeUri, $compUris, true), 'component references include home blade');
    check(in_array($otherBladeUri, $compUris, true), 'component references include other blade');
    $homeComponentRanges = 0;
    foreach ($compRefs as $location) {
        if ($location['uri'] === $homeUri) {
            $homeComponentRanges++;
            check(rangeText($homeText, $location['range']) === 'alert', 'component home range points at tag name');
        }
        if ($location['uri'] === $otherBladeUri) {
            check(rangeText($otherBladeText, $location['range']) === 'alert', 'component other range points at tag name');
        }
    }
    check($homeComponentRanges === 1, 'component comment ignored in references');
    $compPrep = $refs->prepareRename($homeUri, $homeText, $homePath, $line, $char);
    check(is_array($compPrep) && ($compPrep['placeholder'] ?? null) === 'alert', 'component prepareRename placeholder');
    check(is_array($compPrep) && rangeText($homeText, $compPrep['range']) === 'alert', 'component prepareRename range');
    $compRename = $refs->rename($homeUri, $homeText, $homePath, $line, $char, 'notice');
    check(is_array($compRename) && isset($compRename['changes']), 'component rename returns changes');
    $compChanges = is_array($compRename) ? ($compRename['changes'] ?? []) : [];
    check(isset($compChanges[$homeUri]) && count($compChanges[$homeUri]) === 1, 'component rename changes home tag only');
    check(isset($compChanges[$otherBladeUri]) && count($compChanges[$otherBladeUri]) === 3, 'component rename changes opening and closing tags');
    check(!isset($compChanges[$alertUri]), 'component rename does not edit component file');
    foreach ($compChanges as $uri => $edits) {
        $original = $uri === $homeUri ? $homeText : $otherBladeText;
        foreach ($edits as $edit) {
            check(rangeText($original, $edit['range']) === 'alert', "component rename old range in {$uri}");
            check($edit['newText'] === 'notice', "component rename newText in {$uri}");
        }
    }
    if (isset($compChanges[$homeUri])) {
        $appliedHome = applyChanges($homeText, $compChanges[$homeUri]);
        check(str_contains($appliedHome, '<x-notice type="info" />'), 'component rename rewrites home tag');
        check(substr_count($appliedHome, '<x-alert') === 1, 'component rename leaves commented tag untouched');
    }
    if (isset($compChanges[$otherBladeUri])) {
        $appliedOther = applyChanges($otherBladeText, $compChanges[$otherBladeUri]);
        check(str_contains($appliedOther, '<x-notice></x-notice>'), 'component rename rewrites closing tag');
        check(!str_contains($appliedOther, '<x-alert'), 'component rename removes old tags');
    }
    [$line, $char] = caretOn($otherBladeText, '<x-alert></x-alert>', 'alert', 1);
    $closingPrep = $refs->prepareRename($otherBladeUri, $otherBladeText, $otherBladePath, $line, $char);
    check(is_array($closingPrep) && rangeText($otherBladeText, $closingPrep['range']) === 'alert', 'component caret on closing tag resolves');

    /* random strings and comments ---------------------------------------- */
    [$line, $char] = caretOn($ctrlText, "\$random = 'invoices.index'", 'invoices.index');
    check($refs->references($ctrlUri, $ctrlText, $ctrlPath, $line, $char) === null, 'random string references null');
    check($refs->prepareRename($ctrlUri, $ctrlText, $ctrlPath, $line, $char) === null, 'random string prepareRename null');
    check($refs->rename($ctrlUri, $ctrlText, $ctrlPath, $line, $char, 'whatever') === null, 'random string rename null');
    [$line, $char] = caretOn($ctrlText, "// route('invoices.index')", 'invoices.index');
    check($refs->references($ctrlUri, $ctrlText, $ctrlPath, $line, $char) === null, 'comment references null');
    check($refs->prepareRename($ctrlUri, $ctrlText, $ctrlPath, $line, $char) === null, 'comment prepareRename null');
    [$line, $char] = caretOn($homeText, '{{-- <x-alert /> --}}', 'alert');
    check($refs->references($homeUri, $homeText, $homePath, $line, $char) === null, 'blade comment references null');

    /* invalid new names ---------------------------------------------------- */
    [$line, $char] = caretOn($ctrlText, "route('invoices.index')", 'invoices.index');
    foreach (['', '   ', 'bad name', "bad'name", 'bad"name', ' bad', 'bad '] as $invalid) {
        check($refs->rename($ctrlUri, $ctrlText, $ctrlPath, $line, $char, $invalid) === null, 'invalid newName rejected: ' . var_export($invalid, true));
    }
} catch (Throwable $e) {
    $failures[] = 'exception: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine();
}

removeTree($tmp);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    fwrite(STDERR, count($failures) . " of {$checks} checks failed\n");
    exit(1);
}

echo "all good ({$checks} checks)\n";
exit(0);
