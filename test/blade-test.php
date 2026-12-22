<?php

declare(strict_types=1);

require __DIR__ . '/assert.php';
require __DIR__ . '/../src/Symbols.php';
require __DIR__ . '/../src/Blade.php';

use LaravelLsp\Blade;
use LaravelLsp\Symbols;

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$root = '/tmp/fake';
$views = [
    'home.index' => $root . '/resources/views/home/index.blade.php',
    'layouts.app' => $root . '/resources/views/layouts/app.blade.php',
    'components.alert' => $root . '/resources/views/components/alert.blade.php',
];
foreach ($views as $file) {
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents($file, "{{-- fixture --}}\n");
}
$inputFile = $root . '/app/View/Components/Forms/Input.php';
if (!is_dir(dirname($inputFile))) {
    mkdir(dirname($inputFile), 0777, true);
}
file_put_contents($inputFile, "<?php\n");

$symbolsFile = sys_get_temp_dir() . '/laravel-lsp-blade-symbols.json';
$fixture = [
    'project' => $root,
    'models' => [
        'App\\Models\\User' => [
            'table' => 'users',
            'file' => $root . '/app/Models/User.php',
            'line' => 5,
            'columns' => ['id', 'name', 'email', 'status'],
            'columnTypes' => ['id' => 'integer', 'name' => 'varchar', 'email' => 'varchar', 'status' => 'varchar'],
            'casts' => ['status' => 'App\\Enums\\Status'],
            'enumCasts' => [
                'status' => [
                    'class' => 'App\\Enums\\Status',
                    'cases' => [
                        ['name' => 'active', 'value' => 'active'],
                        ['name' => 'inactive', 'value' => 'inactive'],
                    ],
                ],
            ],
            'relations' => [
                'posts' => [
                    'type' => 'HasMany',
                    'related' => 'App\\Models\\Post',
                    'file' => $root . '/app/Models/User.php',
                    'line' => 25,
                ],
            ],
            'accessors' => [],
            'methods' => [
                [
                    'name' => 'save',
                    'signature' => 'save(): bool',
                    'declaring' => 'App\\Models\\User',
                    'summary' => 'Save the model',
                    'file' => $root . '/app/Models/User.php',
                    'line' => 40,
                ],
            ],
        ],
    ],
    'facades' => [],
    'controllers' => [],
    'routes' => [],
    'endpoints' => [],
    'config' => [],
    'views' => $views,
    'env' => [],
    'requests' => [],
    'formRequests' => [],
    'translations' => [],
    'policies' => [],
    'enums' => [
        'App\\Enums\\Status' => [
            'file' => null,
            'cases' => [
                ['name' => 'active', 'value' => 'active'],
                ['name' => 'inactive', 'value' => 'inactive'],
            ],
        ],
    ],
    'factories' => [],
    'viewData' => [
        'home.index' => ['user', 'title'],
    ],
    'viewDataTypes' => [
        'home.index' => [
            'user' => ['type' => 'App\\Models\\User', 'file' => null, 'line' => null],
            'users' => ['type' => 'App\\Models\\User[]', 'file' => null, 'line' => null],
            'title' => ['type' => 'string', 'file' => null, 'line' => null],
        ],
    ],
    'components' => [
        'alert' => [
            'type' => 'anonymous',
            'class' => null,
            'view' => $views['components.alert'],
            'props' => ['type', 'message'],
            'file' => null,
            'line' => 1,
        ],
        'forms.input' => [
            'type' => 'class',
            'class' => 'App\\View\\Components\\Forms\\Input',
            'view' => null,
            'props' => ['name', 'label'],
            'file' => $inputFile,
            'line' => 10,
        ],
    ],
    'customDirectives' => [
        'datetime' => ['file' => $root . '/app/Providers/AppServiceProvider.php', 'line' => 30],
    ],
];
file_put_contents($symbolsFile, json_encode($fixture, JSON_UNESCAPED_SLASHES));
$symbols = new Symbols($symbolsFile);
$blade = new Blade($symbols, $root);
$path = $views['home.index'];

$labels = static fn (?array $items): array => array_values(array_map(
    static fn (array $item): string => (string) ($item['label'] ?? ''),
    $items ?? []
));

// Directive completion: prefix, exact ordering, custom directives.
$items = $blade->complete('@fo', 0, 3, $path);
assert_same(['@for', '@foreach', '@forelse'], $labels($items), '@fo directives');
$custom = $blade->complete('@date', 0, 5, $path);
assert_same(['@datetime'], $labels($custom), '@date custom directive');
assert_true($blade->complete('{{ "@if" }}', 0, 4, $path) === null, 'directive completion skipped inside quote');

// View names in directive arguments.
$text = "@include('ho";
$items = $blade->complete($text, 0, strlen($text), $path);
assert_contains('home.index', $labels($items), "@include('ho view completion");
assert_same(10, $items[0]['textEdit']['range']['start']['character'] ?? null, 'view completion textEdit start');
assert_same('home.index', $items[0]['textEdit']['newText'] ?? null, 'view completion newText');

// Component tags and props.
$items = $blade->complete('<x-al', 0, 5, $path);
assert_same(['x-alert'], $labels($items), '<x-al completion');
assert_same('x-alert', $items[0]['textEdit']['newText'] ?? null, 'component completion newText');
assert_same(1, $items[0]['textEdit']['range']['start']['character'] ?? null, 'component completion start');
$items = $blade->complete('<x-alert ', 0, 9, $path);
assert_same(['message', 'type'], $labels($items), '<x-alert prop completion');
$items = $blade->complete('<x-alert me', 0, 11, $path);
assert_same(['message'], $labels($items), '<x-alert prop prefix');
assert_true($blade->complete('<x-alert :', 0, 10, $path) === null, 'bound prop colon has no completion');

// Variables.
$items = $blade->complete('$us', 0, 3, $path);
assert_contains('$users', $labels($items), '$us variable completion');
assert_contains('$user', $labels($items), '$us includes $user');
$vars = $blade->variables("@props(['label' => 'x'])\n@php(\$total = 1)\n@foreach(\$users as \$u)\n", $path);
assert_true(isset($vars['label']) && $vars['label']['doc'] === 'Component prop', 'props variable');
assert_true(isset($vars['total']) && str_contains($vars['total']['doc'], 'Assigned'), 'php variable');
assert_true(isset($vars['u']) && $vars['u']['type'] === 'App\\Models\\User', 'foreach item type');
foreach (['loop', 'errors', 'message', 'component', 'slot', 'attributes', '__env'] as $builtin) {
    assert_true(isset($vars[$builtin]), 'builtin variable $' . $builtin);
}
$loopText = '@foreach($users as $u){{ $u->na';
$loopItems = $blade->complete($loopText, 0, strlen($loopText), $path);
assert_contains('name', $labels($loopItems), 'foreach item member completion');

// Typed member completion.
$items = $blade->complete('$user->na', 0, 9, $path);
assert_contains('name', $labels($items), '$user->na');
$nameItem = null;
foreach ($items ?? [] as $item) {
    if (($item['label'] ?? '') === 'name') {
        $nameItem = $item;
    }
}
assert_true(is_array($nameItem) && ($nameItem['detail'] ?? '') === 'varchar', '$user->name detail');
assert_same(7, $nameItem['textEdit']['range']['start']['character'] ?? null, '$user->na textEdit start');

$items = $blade->complete('$user->', 0, 7, $path);
$postItem = null;
foreach ($items ?? [] as $item) {
    if (($item['label'] ?? '') === 'posts') {
        $postItem = $item;
    }
}
assert_true(is_array($postItem) && str_contains((string) ($postItem['detail'] ?? ''), 'HasMany → App\\Models\\Post'), '$user-> relation detail');

$items = $blade->complete('$users->', 0, 8, $path);
assert_contains('first', $labels($items), '$users-> collection methods');
assert_true(($items[0]['detail'] ?? '') === 'Collection method', 'collection method detail');

$items = $blade->complete('$users->first()->', 0, 17, $path);
assert_contains('name', $labels($items), '$users->first()-> member completion');

$items = $blade->complete('$user->status->', 0, 15, $path);
assert_contains('active', $labels($items), '$user->status-> active');
assert_contains('inactive', $labels($items), '$user->status-> inactive');
$activeItem = null;
foreach ($items ?? [] as $item) {
    if (($item['label'] ?? '') === 'active') {
        $activeItem = $item;
    }
}
assert_true(is_array($activeItem) && ($activeItem['kind'] ?? null) === 20, 'enum case kind');
assert_true(is_array($activeItem) && str_contains((string) ($activeItem['detail'] ?? ''), "App\\Enums\\Status::active = 'active'"), 'enum case detail');

$items = $blade->complete('$user->post', 0, 11, $path);
assert_same(['posts'], $labels($items), '$user->post prefix');
assert_true($blade->complete('$unknown->foo', 0, 13, $path) === null, 'unknown receiver returns null');

// Hover.
$hover = $blade->hover('{{ $user }}', 0, 5, $path);
assert_contains('App\\Models\\User', (string) ($hover['contents']['value'] ?? ''), 'hover $user type');
$hover = $blade->hover('{{ $user->name }}', 0, 12, $path);
assert_contains('varchar', (string) ($hover['contents']['value'] ?? ''), 'hover $user->name');
$hover = $blade->hover('{{ $user->posts }}', 0, 12, $path);
assert_contains('HasMany', (string) ($hover['contents']['value'] ?? ''), 'hover $user->posts');
assert_contains('App\\Models\\Post', (string) ($hover['contents']['value'] ?? ''), 'hover relation type');
$hoverText = '{{ $user->status->active }}';
$hover = $blade->hover($hoverText, 0, (int) strpos($hoverText, 'active') + 2, $path);
assert_contains('App\\Enums\\Status::active', (string) ($hover['contents']['value'] ?? ''), 'hover enum case');
$hover = $blade->hover("@include('home.index')", 0, 12, $path);
assert_contains('home.index', (string) ($hover['contents']['value'] ?? ''), 'hover view name');
assert_contains($views['home.index'], (string) ($hover['contents']['value'] ?? ''), 'hover view path');
$hover = $blade->hover('<x-alert type="info" />', 0, 4, $path);
$hoverValue = (string) ($hover['contents']['value'] ?? '');
assert_contains('x-alert', $hoverValue, 'hover component');
assert_contains($views['components.alert'], $hoverValue, 'hover component view');
assert_contains('Props:', $hoverValue, 'hover component props');
$hover = $blade->hover('@foreach($users as $u)', 0, 2, $path);
assert_contains('Loop over a collection', (string) ($hover['contents']['value'] ?? ''), 'hover directive');

// Definition.
$def = $blade->definition("@include('home.index')", 0, 12, $path);
assert_same('file://' . $views['home.index'], $def['uri'] ?? null, 'definition view uri');
assert_same(0, $def['range']['start']['line'] ?? null, 'definition view line');
assert_same(200, $def['range']['end']['character'] ?? null, 'definition range end');
$def = $blade->definition("@extends('layouts.app')", 0, 12, $path);
assert_same('file://' . $views['layouts.app'], $def['uri'] ?? null, 'definition extends uri');
$def = $blade->definition('<x-alert />', 0, 4, $path);
assert_same('file://' . $views['components.alert'], $def['uri'] ?? null, 'definition component view uri');
assert_same(0, $def['range']['start']['line'] ?? null, 'definition component view line');
$def = $blade->definition('<x-forms.input />', 0, 5, $path);
assert_same('file://' . $inputFile, $def['uri'] ?? null, 'definition class component uri');
assert_same(9, $def['range']['start']['line'] ?? null, 'definition class component line');
$defText = '{{ $user->posts }}';
$def = $blade->definition($defText, 0, (int) strpos($defText, 'posts') + 2, $path);
assert_same('file:///tmp/fake/app/Models/User.php', $def['uri'] ?? null, 'definition relation uri');
assert_same(24, $def['range']['start']['line'] ?? null, 'definition relation line');
$defText = '{{ $user->save() }}';
$def = $blade->definition($defText, 0, (int) strpos($defText, 'save') + 2, $path);
assert_same(39, $def['range']['start']['line'] ?? null, 'definition method line');

// Diagnostics.
$codes = static fn (array $diagnostics): array => array_values(array_map(
    static fn (array $d): string => (string) ($d['code'] ?? ''),
    $diagnostics
));
$diags = $blade->diagnostics('<x-missing />', $path);
assert_contains('laravel.blade_unknown_component', $codes($diags), 'unknown component code');
assert_same('laravel-lsp', $diags[0]['source'] ?? null, 'diagnostic source');
assert_contains('Component "x-missing" not found', (string) ($diags[0]['message'] ?? ''), 'unknown component message');

assert_same([], $blade->diagnostics('<x-slot name="title" /><x-dynamic-component :component="$c" />', $path), 'slot and dynamic component ignored');

$diags = $blade->diagnostics("@include('nope')", $path);
assert_contains('laravel.blade_unknown_view', $codes($diags), 'unknown view code');
assert_contains('View "nope" not found', (string) ($diags[0]['message'] ?? ''), 'unknown view message');
$diags = $blade->diagnostics("{{ view('nope') }}", $path);
assert_contains('laravel.blade_unknown_view', $codes($diags), 'unknown view() helper code');

$balanced = <<<'BLADE'
@extends('layouts.app')
@section('content')
    <x-alert type="info" message="Hi" />
    @include('home.index')
    @php($x = 1)
    @if($user)
        @foreach($users as $u)
            {{ $u->name }}
        @endforeach
    @endif
@endsection
@push('scripts')
@endpush
@forelse($users as $u)
    {{ $u->name }}
@empty
    None
@endforelse
@section('title', 'Home')
BLADE;
assert_same([], $blade->diagnostics($balanced, $path), 'balanced blade has no diagnostics');

$diags = $blade->diagnostics("@section('x')", $path);
assert_contains('laravel.blade_unclosed_section', $codes($diags), 'unclosed section code');
assert_contains('Unclosed @section "x"', (string) ($diags[0]['message'] ?? ''), 'unclosed section message');
$diags = $blade->diagnostics("@push('s')", $path);
assert_contains('laravel.blade_unclosed_section', $codes($diags), 'unclosed push code');
assert_contains('Unclosed @push "s"', (string) ($diags[0]['message'] ?? ''), 'unclosed push message');
$diags = $blade->diagnostics("@section('a')\n<x-alert />", $path);
assert_contains('laravel.blade_unclosed_section', $codes($diags), 'nested content still reports unclosed section');

$diags = $blade->diagnostics("@if(\$x)\n", $path);
assert_contains('laravel.blade_unbalanced_directive', $codes($diags), 'unclosed if code');
$diags = $blade->diagnostics("@php(\$x = 1)\n", $path);
assert_same([], $diags, 'inline php is not unbalanced');
$diags = $blade->diagnostics("@section('a', 'b')\n", $path);
assert_same([], $diags, 'inline section is not unclosed');
$diags = $blade->diagnostics("{{-- <x-missing /> @include('nope') --}}", $path);
assert_same([], $diags, 'blade comments ignored');
$diags = $blade->diagnostics("@verbatim\n<x-missing /> @if(\$x)\n@endverbatim", $path);
assert_same([], $diags, 'verbatim content ignored');

restore_error_handler();
@unlink($symbolsFile);
exit(test_summary());
