# laravel-lsp roadmap

Goal: a Laravel language server for Zed that beats PhpStorm + Laravel Idea for
day-to-day Laravel work, read straight from the running app, with zero project
changes (no `composer.json` edits, no stub files).

## Audit of v0.5.1 (what is actually wrong)

1. **Proxy is half-wired.** phpactor only receives lifecycle messages and
   `textDocument/completion`. Hover, definition, references, signature help,
   document symbols, rename and formatting for ordinary PHP never reach it, so
   plain PHP support is worse than phpactor alone.
2. **Diagnostics overwrite each other.** `publishDiagnostics` replaces all
   diagnostics for a URI. We publish ours on didOpen/didChange; phpactor later
   publishes its own and wipes ours (or the reverse). No merge.
3. **Introspection is heavy and narrow.** 2.8 MB JSON, ~1.3 s per run; every save
   of a model/route/config/view blocks the event loop for a full re-index.
   Only top-level `app/Models/*.php` is scanned; new-style `Attribute` accessors,
   scopes, guards, gates, middleware aliases, Blade components, custom
   directives, typed view data, nested FormRequests, enum methods and
   translation values are missing.
4. **Regex engine is single-line.** Multi-line `where(\n 'col')`, chained
   `Model::query()->...`, `$request->validated()`, `$this`, scopes, `collect()`
   are not resolved. Blade `$user->` has no type.
5. **Diagnostics cover few mistakes.** Missing: unknown middleware, unknown
   validation rules, unknown validation tables, unknown route actions, Blade
   components/includes/sections. Quick fixes only cover the old set.
6. **No references, rename, signature help, document symbols, workspace symbols.**
   No `$/cancelRequest`, no completion resolve, no logging, no progress.
7. **Tests are print-based.** `client.php` prints, it does not assert. No rich
   fixture project (form requests, policies, gates, enums, translations, Blade
   components are all empty in the test app).

## Workstreams (each one owns disjoint files; server wiring is done centrally)

| # | Module | Owner file(s) | Status |
| - | ------ | ------------- | ------ |
| 1 | phpactor proxy: full request/notification forwarding, internal requests, diagnostics store, bounded waits, crash-safe | `src/Proxy.php`, `test/proxy-test.php` | done |
| 2 | Introspection v2: recursive models, scopes, accessors, guards; nested FormRequests; routes params/domain; enums; translation values; middleware aliases/groups; gates; components; custom directives; typed view data; tables | `bin/introspect.php`, `test/introspect-v2-test.php` | done |
| 3 | Inspections + quick fixes: all existing codes, multi-line aware, plus middleware/rules/tables/route actions | `src/Inspections.php`, `test/inspections-test.php` | done |
| 4 | Eloquent type engine: multi-line chains, scopes, casts/enums, collections, request, `$this` | `src/Eloquent.php` | done |
| 5 | Blade: components, includes/extends, typed variables, `$var->`, hover/definition/diagnostics | `src/Blade.php`, `test/blade-test.php` | done |
| 6 | Test system: assertion helper, rich fixture generator, runner | `test/assert.php`, `test/make-fixture.php`, `test/run-all.php` | done |
| 7 | Server integration: proxy, merged diagnostics, capabilities, request fallback, cancellation, logging, cache refresh | `src/Server.php`, `bin/laravel-lsp` | done |
| 8 | References + rename for Laravel strings (routes, views, config, translations, components) | `src/References.php`, `test/references-test.php` | done |
| 9 | Signature help for Laravel helpers/facades/methods; inlay hints v2 | `src/SignatureHelp.php`, `test/signature-help-test.php` | done |
| 10 | Code actions: FormRequest extraction, policy/observer/relation generation, route+test generation | `src/Actions.php` | next |
| 11 | Runtime features: route list / tinker / queue via editor commands? (decide) | — | backlog |
| 12 | Extension: update check, env passthrough, phpactor discovery, docs | `laravel-lsp-zed/` | done (v0.2.0) |
| 13 | Packaging + release v0.6.0 | version bump, PHAR, GitHub release | done |

## Completion loop

1. Take the top unfinished workstream from the table.
2. Implement it behind the interface in `docs/MODULE-API.md`.
3. Run `php test/run-all.php <fixture-or-project>`; every test must pass.
4. Wire it into `src/Server.php`, rebuild the PHAR, re-run the whole suite.
5. Mark done in this table; repeat until the queue is empty.
6. A workstream is only done when its test exits 0 and the full suite is green.

## Feature parity checklist (vs Laravel Idea / laravel-openidea)

- [ ] Completion: routes w/ verb+uri, views, config, env, translations, rules,
      middleware, gates, disks, stores, channels, Blade components/directives,
      validation table/column args, route params, model columns/relations/casts/
      accessors/scopes, enum cases/values, factory states, class/namespace.
- [ ] Hover/definition for every string above; controller ↔ routes; model ↔
      migration/factory/policy; view ↔ controller; component ↔ view.
- [ ] Diagnostics + quick fixes for every unknown string and N+1.
- [ ] References + rename for routes, config, translations, views, components.
- [ ] Signature help, inlay hints, code actions, docblocks.
- [ ] Blade semantics with typed view data.
- [ ] phpactor parity for generic PHP, merged diagnostics, safe lifecycle.
- [ ] Performance: cached startup < 300 ms, completion < 50 ms, re-index in
      background, never block typing.
