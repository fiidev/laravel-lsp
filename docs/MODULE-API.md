# Module API and introspection schema (v0.6)

All new code is PHP 8.2+, `declare(strict_types=1)`, namespace `LaravelLsp`, no
third-party dependencies. One class per file in `src/`. Tests are plain PHP
scripts run from the command line against fixture data; they must exit non-zero
on failure.

## Introspection JSON (`bin/introspect.php`)

Existing top-level keys and their shapes stay exactly as they are:
`project`, `models`, `controllers`, `facades`, `routes`, `endpoints`, `config`,
`views`, `env`, `requests`, `formRequests`, `translations`, `policies`, `enums`,
`factories`, `viewData`.

New top-level keys (all optional for consumers; default to empty):

```jsonc
{
  "tables": ["users", "issues"],                       // Schema::getTableListing()

  "middlewareAliases": {
    "role": { "class": "App\\Http\\Middleware\\EnsureRole", "file": "/abs/...", "line": 12 }
  },
  "middlewareGroups": {
    "web": ["EncryptCookies", "..."], "api": ["..."]
  },

  "gates": {
    "manage-issues": { "file": "/abs/app/Providers/AppServiceProvider.php", "line": 24 }
  },

  "components": {
    "alert": {
      "type": "anonymous",            // or "class"
      "class": null,                  // FQCN for class components
      "view": "/abs/resources/views/components/alert.blade.php",
      "props": ["type", "message"],   // @props keys / public typed properties
      "file": "/abs/...", "line": 1
    },
    "forms.input": { "...": "..." }
  },

  "customDirectives": {
    "datetime": { "file": "/abs/...", "line": 30 }
  },

  "translationDetails": {
    "messages.hello": { "file": "/abs/lang/en/messages.php", "locale": "en", "value": "Hello" }
  },

  "viewDataTypes": {
    "users.index": {
      "users": { "type": "App\\Models\\User[]", "file": "/abs/...", "line": 42 },
      "title": { "type": "string", "file": "/abs/...", "line": 41 }
    }
  }
}
```

Existing keys that gain data while keeping their shape:

- `models`: discovered recursively under `app/` (every concrete subclass of
  `Illuminate\Database\Eloquent\Model`, including `app/Models/**` and models
  outside `app/Models`). Each model additionally gets `guarded`, `hidden`,
  `appends`, `accessors` (old `getXAttribute` and new `x(): Attribute`),
  `relations` (unchanged keys plus best-effort `foreignKey`), `scopes`
  (`scopeX` methods as name `x` with `signature`, `file`, `line`, `summary`),
  `casts`, `enumCasts`, `columnTypes`, `columns`, `methods` (unchanged).
- `formRequests`: recursive discovery under `app/Http/Requests/**`; `rules` from
  `rules()` handles nested array rules, dotted keys, wildcards, `Rule::in([...])`,
  `Rule::enum(...)`, `new EnumRule`, and `required_with` style lists. Keep
  `fields` + `rules` (string form, e.g. `in:a,b`).
- `requests`: same extraction for `$request->validate([...])`,
  `Validator::make(...)`, `$request->only([...])`, `$request->input('a.b')`,
  `$request->validated()`, `$request->safe()->only([...])`; also FormRequest
  typed parameters and their `rules()` (merge into the controller request entry).
- `translations`: keep `key => file`; plural families (`.one`, `.other`, ...)
  stay as leaf keys, plus `translationDetails` entries.
- `enums`: scan all of `app/**` for `enum` declarations plus enum casts; each
  entry gets `file`, `cases`, and `methods` (public methods).
- `routes` / `endpoints`: each entry keeps existing fields and adds
  `parameters` (`[{"name":"id","optional":false}]`), `domain` (string|null).
  Keep `routeFile`/`routeLine` pointing at the route registration line.
- `controllers`: keep `file` + `methods`; add `views` (dotted view names it
  renders). `viewDataTypes`/`viewData` are derived from `view('name', [...])`,
  `compact()`, `View::share()` and `Response::view()` in `app/**` and
  `routes/**`.

`viewData` stays `{ "view.name": ["user", "items"] }`.

## Symbols accessors (already present in `src/Symbols.php`)

New: `middlewareAliases()`, `middlewareGroups()`, `gates()`, `components()`,
`componentFor($name)`, `translationDetails()`, `customDirectives()`,
`viewDataTypes()`, `tables()`.

Existing: `methodsFor`, `modelFor`, `modelByFile`, `columnsFor`,
`columnTypesFor`, `relationsFor`, `config`, `views`, `viewData`,
`viewNameForFile`, `routes`, `endpoints`, `envKeys`, `controllers`,
`controllerFor`, `routesForAction`, `requestInfo`, `formRequests`,
`translations`, `policies`, `factories`, `factoryFor`, `enums`.

## `LaravelLsp\Proxy` — phpactor underneath (`src/Proxy.php`, owner: proxy agent)

```php
final class Proxy
{
    /**
     * @param callable(array):void $sendToClient   writes one JSON-RPC message to the editor
     * @param callable(string, array):void $onForeignDiagnostics called with (uri, diagnostics) for each phpactor publishDiagnostics
     */
    public function __construct(callable $sendToClient, callable $onForeignDiagnostics, ?string $project = null);

    public static function findBinary(?string $project = null): ?string;
    public function isReady(): bool;
    public function start(array $initializeParams): bool;  // discovers binary, proc_open in project cwd, initialize + initialized (bounded timeout)
    /** phpactor stdout stream for Server::run() stream_select, or null */
    public function stream();
    /** Read every currently available message from phpactor. Handles phpactor->client requests itself. Responses to client-forwarded ids go to the client; responses to internal ids are buffered; diagnostics go to $onForeignDiagnostics. */
    public function drain(): void;
    /** Forward a client request (same id) whose response may go straight back to the editor. */
    public function request(int|string $id, string $method, array $params): bool;
    /** Forward an internal request whose response must be retrieved with waitFor() and not sent to the client. */
    public function requestInternal(int $id, string $method, array $params): bool;
    /** Wait until the internal response with $id arrives (keeping drain() alive) or timeout. Returns the full JSON-RPC message or null. */
    public function waitFor(int $id, float $timeout): ?array;
    /** Forward a client notification. */
    public function notify(string $method, array $params): void;
    /** Latest diagnostics phpactor published for this uri (empty when none yet). */
    public function diagnostics(string $uri): array;
    public function stop(): void;
}
```

Rules: binary discovery order: `LARAVEL_LSP_PHPACTOR` env, then
`~/.local/share/zed/extensions/work/php/phpactor-*/phpactor.phar`, then
`~/.local/share/rai.l0ng.openidea/tools/...` if found, then `phpactor` on PATH.
`LARAVEL_LSP_PROXY=0` disables the proxy. All waits bounded; never block the
main loop inside `drain()`. `stop()` = shutdown, exit, terminate, close pipes.
The server must survive phpactor dying (isReady false, no exceptions).

## `LaravelLsp\Inspections` (`src/Inspections.php`, owner: inspections agent)

```php
final class Inspections
{
    public function __construct(private Symbols $symbols, private ?string $project = null) {}

    /** @return list<array> LSP Diagnostic objects, source "laravel-lsp", code "laravel.<name>" */
    public function diagnostics(string $text, string $path, string $languageId = 'php'): array;

    /** @return list<array> LSP CodeAction objects (kind "quickfix", isPreferred true) for the given diagnostics */
    public function quickFixes(string $uri, string $text, string $path, array $diagnostics): array;
}
```

Diagnostic codes (all multi-line aware; minimum severity 2 = Warning; N+1 stays
2; all `source` = `laravel-lsp`):
`laravel.unknown_column`, `laravel.unknown_view`, `laravel.unknown_config`,
`laravel.unknown_route`, `laravel.unknown_translation`, `laravel.unknown_enum_value`,
`laravel.env_outside_config`, `laravel.n1`, `laravel.unknown_fillable`,
`laravel.unknown_ability`, `laravel.unknown_disk`, plus new:
`laravel.unknown_middleware`, `laravel.unknown_validation_rule`,
`laravel.unknown_table` (unique/exists/DB::table table missing from `tables()`),
`laravel.unknown_route_action` (routes/*.php `[Controller::class, 'method']` or
`'Controller@method'` whose class or method does not exist).

Quick fix titles must keep the exact format
`Replace "<value>" with "<nearest>"` for every unknown-* diagnostic when a
nearest candidate exists (levenshtein, limit `max(2, floor(len/3))`), replacing
the diagnostic's range. Blade-specific diagnostics (components, includes,
sections) belong to `Blade`, not `Inspections`.

## `LaravelLsp\Eloquent` (`src/Eloquent.php`, owner: eloquent agent)

```php
final class Eloquent
{
    public function __construct(private Symbols $symbols, private ?string $project = null) {}

    /** @return array{kind:string,class:string} kind: model|builder|class|collection|paginator|scalar|enum|request|unknown */
    public function resolveVariable(string $text, string $variable, ?string $path = null, int $depth = 0): array;
    /** @return array{kind:string,class:string} */
    public function resolveExpression(string $text, string $expression, ?string $path = null, int $depth = 0): array;

    /** Caret inside `$var->prefix` / `$var->a->prefix` / `Model::prefix` / `Expr::prefix`.
     *  @return array{state:array{kind:string,class:string},prefix:string,start:int,static:bool,methods:bool}|null
     *  start = absolute character offset of the prefix being typed (for textEdit). methods=false for enum static context. */
    public function chainAt(string $text, int $line, int $character, ?string $path = null): ?array;

    /** Member name under the caret in `->member` / `::member` chains.
     *  @return array{state:array{kind:string,class:string},name:string,start:int,length:int,static:bool,call:bool}|null */
    public function memberAt(string $text, int $line, int $character, ?string $path = null): ?array;
}
```

Scope: multi-line statements, assignments, docblocks, parameter/return types,
`$this`, `Model::query()/on()/where()/find()/first()/firstOrFail()/get()/all()/
paginate()/create()/make()/new`, relation chains, scopes (`scopeX`), casts and
enum casts (`$user->status` → enum state), accessors, `$request->validated()`
(merge FormRequest fields into a `request` state), `collect([...])`, `->first()/
last()/find()/map()/filter()/pluck()/each()` on collections, `$this->hasMany(...)`.
Must never emit PHP warnings on malformed code.

## `LaravelLsp\Blade` (`src/Blade.php`, owner: blade agent)

```php
final class Blade
{
    public function __construct(private Symbols $symbols, private ?string $project = null, private ?Eloquent $eloquent = null) {}

    /** @return list<array>|null Completion items when the caret is in a Blade context, else null */
    public function complete(string $text, int $line, int $character, string $path, array $documentVariables = []): ?array;
    /** @return array{contents:array,range?:array}|null */
    public function hover(string $text, int $line, int $character, string $path): ?array;
    /** @return array{uri:string,range:array}|null */
    public function definition(string $text, int $line, int $character, string $path): ?array;
    /** @return list<array> LSP diagnostics for Blade constructs */
    public function diagnostics(string $text, string $path): array;
    /** @return array<string, array{type:?string,doc:string}> variables in scope */
    public function variables(string $text, string $path): array;
}
```

Coverage: directive completion after `@` (built-ins + `customDirectives()`),
view-name completion inside `@include/@extends/@component/@each/@livewire`
(first argument), component tag `<x-` completion and component prop completion
`<x-alert `, `$var->` / `$var::` completion using Eloquent when passed (fallback:
own lookup for typed variables), `$` variable completion (viewData +
viewDataTypes + @props + @foreach items + $loop/$errors/$message/$component/
$slot/$attributes/$__env), hover/definition for `@include/@extends/@component/
@each` view names, `<x-name>` components, variables with types, directives.
Diagnostics: unknown component `<x-missing>`, unknown view in
`@include/@extends/@component/@each`, unbalanced `@section`/`@endsection` and
`@push`/`@endpush`, callable array with no @section? keep to the first two + unbalanced pairs.
Diagnostic code prefix `laravel.blade_*`, source `laravel-lsp`.

## `LaravelLsp\References` (`src/References.php`, owner: references agent)

```php
final class References
{
    public function __construct(private Symbols $symbols, private ?string $project = null) {}

    /** @return list<array{uri:string,range:array}>|null null when caret is not on a Laravel string */
    public function references(string $uri, string $text, string $path, int $line, int $character, bool $includeDeclaration = true): ?array;

    /** @return array{range:array,placeholder:string}|null */
    public function prepareRename(string $uri, string $text, string $path, int $line, int $character): ?array;

    /** @return array{changes:array<string, list<array{range:array,newText:string}>>}|null */
    public function rename(string $uri, string $text, string $path, int $line, int $character, string $newName): ?array;
}
```

Kinds: config keys (`config('a.b')` <-> config files `'a' => ['b' =>`),
translation keys (`__()/trans()/trans_choice()/@lang` <-> lang files),
route names (`route('name')` <-> `->name('name')` in routes files),
view names (`view('v')`, `@include/@extends/@component/@each('v')`, `View::make('v')` <-> view file; rename only rewrites string literals, never moves files),
Blade components (`<x-name>` occurrences + component file path for references; rename rewrites tags only).
Ranges must point at the string content inside quotes (or tag name after `x-`). Ignore comments. Never warn on unreadable files. `references` returns locations with `range` 0-based; `includeDeclaration=false` may omit the declaration site but keep all usages. `rename` must reject invalid new names (empty, whitespace, quotes) returning null. For view/component rename when the declaration is a file path: rewrite all string/tag usages (do not move files).

## `LaravelLsp\SignatureHelp` (`src/SignatureHelp.php`, owner: signature agent)

```php
final class SignatureHelp
{
    public function __construct(private Symbols $symbols, private ?string $project = null) {}

    /** @return array{signatures: list<array{label:string, documentation?:array, parameters:list<array{label:string}>}>, activeSignature:int, activeParameter:int}|null */
    public function help(string $text, string $path, int $line, int $character): ?array;
}
```

Finds the innermost unclosed call before the caret, splits arguments at top level
(quotes, nested parens/brackets), sets `activeParameter`. Covers: `Model::method(`
and `Class::method(` via `Symbols::methodsFor()`; `$var->method(` when receiver is a
model from `new Model`, parameter type or simple assignment (use `Symbols::modelFor`
/ `methodsFor`); helper calls with a built-in signature table (`config`, `view`,
`route`, `env`, `__`, `trans`, `trans_choice`, `collect`, `validator`, `response`,
`redirect`, `abort`, `back`, `old`, `session`, `cache`, `dispatch`, `event`, `app`,
`resolve`, `policy`, `report`, `logger`, `info`, `optional`, `tap`, `value`,
`with`, `data_get`, `data_set`, `str`, `url`, `asset`, `mix`, `now`, `today`,
`retry`, `rescue`, `throw_if`, `throw_unless`, `class_basename`). Return null when not in a call.
Signature label example: `function view(string $view, array $data = [], array $mergeData = [])` or just
`view(string $view, array $data = [], array $mergeData = [])`; parameters labels are substrings of the label.
Documentation markdown from the method summary, and for helpers a one-liner.
