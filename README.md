# laravel-lsp

Laravel-aware LSP for Zed. No `laravel-ide-helper`, no changes to the project.

## How it works

1. `bin/introspect.php` boots the Laravel app and reflects it: models (table columns,
   relations, builder methods), facades (including manager forwarding such as
   `Cache::get`), and their doc comments. Output is JSON.
2. `bin/laravel-lsp` is a JSON-RPC language server that serves completion and hover
   from that JSON.
3. The project root comes from the LSP `initialize` request, so a Laravel project is
   detected automatically. The introspection result is cached in
   `~/.cache/laravel-lsp/` and refreshed when `composer.lock`, `app/Models`, `routes`,
   `config` or `resources/views` changes.
4. When phpactor is available, this server runs it underneath and proxies the session:
   lifecycle messages are forwarded, completions are merged and deduplicated (Laravel
   results first), and phpactor diagnostics are relayed to the editor. Editors only need
   to connect to this one server. Set `LARAVEL_LSP_PROXY=0` to disable it.

## Zed setup

```json
"lsp": {
  "laravel": {
    "binary": {
      "path": "php",
      "arguments": ["/absolute/path/to/laravel-lsp/bin/laravel-lsp"]
    }
  }
},
"languages": {
  "PHP": { "language_servers": ["laravel"] }
}
```

## Features

- Completion: model/builder methods, facade methods, model columns (with casts),
  accessors, relations, `config()`, `view()`, `route()` (and its parameters), `env()`,
  controller methods, request fields, and validation rules.
- Hover: method signature/summary, route middleware for controller methods, and
  validation rules for request fields.
- Go to definition: methods, relations, config keys, Blade views, named routes,
  and controller methods to their route registration.
- Diagnostics: unknown model column, view, config key, route name, translation key,
  enum value, `env()` outside config, and possible N+1 relation access.
- Quick fixes: "did you mean" replacement for every unknown-* diagnostic.
- Blade: directive completion, `$loop`/`$errors`/props/loop items, and variables the
  controller passes to that view.
- Code action: generate or merge model docblock (`@property`, `@property-read`,
  `@mixin Builder`).
- Inlay hints: HTTP method, URI and route name above controller methods.

## Build a single-file PHAR

```sh
php -d phar.readonly=0 build-phar.php
php laravel-lsp.phar
```

## Manual test

```sh
php test/client.php /path/to/laravel-project
```

Expected: completion for `User::cre`, `$user->notif`, `Cache::ge`, and hover docs for
`User::create`.

## Other editors

Neovim (built-in LSP, no plugin): copy `editors/nvim/init.lua` into your config.

VS Code: `cd editors/vscode && npm install && npx @vscode/vsce package`, then install the
resulting `.vsix`. The server path is a setting (`laravelLsp.serverPath`).

## Credits

- Enum-member completion was inspired by
  [yzPeedro/laravel-openidea](https://github.com/yzPeedro/laravel-openidea) (MIT).

## Requirements

- PHP 8.2+ on the machine (the Laravel project already needs it).
- The Laravel project has `vendor/` installed.
