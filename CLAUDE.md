# Mini Framework — Claude Code Quick Reference

A full-featured and powerful zero dependencies PHP framework.

## Positioning: a forkable core

Mini is a **core framework**, designed to sit underneath a more complete, opinionated "Maxi"-style framework — or to be forked outright by a business that wants a foundation it can own and maintain for a decade without third-party abandonment risk. Consequences:

- **Design questions are answered by asking: "does this belong in Mini core, or in a Maxi layer on top?"** Generic building blocks (routing, HTTP, SQL, auth contracts, events, validation) belong in Mini. Opinionated conveniences (e.g. a `GenericCRUDAPI` class, scaffolding, admin UIs) belong in a layer on top — do not add them here.
- **Lindy APIs.** Prefer designs that have survived a long time (PSR, MIME, SQL, LINQ-inspired immutable composition) over trendy framework idioms (no Eloquent/Doctrine-style magic).
- **The async future is PHP Fibers** (phasync-style runtimes): no shared mutable state except immutable config, nothing SAPI-bound. This is why direct output from routes throws.

Breaking changes are recorded in `CHANGE-LOG.md` — check it when behavior differs from what you remember, and expect the orchestrating developer to maintain it.

## Core facts

1. Templating. Mini has pure-PHP templates with multi-level inheritance modelled after .NET Core. ($this->extend('layout'), $this->block('content')). 
   Use `mini\render('view', [...])` and the inheritance methods.
2. Service access via typed helpers. `db()`, `cache()`, `auth()`, `mailer()`, `t()`, `fmt()`, `request()`, `render()`, `log()` are plain functions in the mini
   namespace. They are convenience methods for fetching services from mini's service container (`Mini::$mini->get($id)`). There is no `session()` helper —
   `$_SESSION` (a fiber-safe proxy) auto-starts on access.
3. Make applications translatable by wrapping text in `t("Hello {name}", ['name' => $n])` which uses ICU MessageFormat from intl extension, with 
   pluralization  etc. 
4. Escape output with `mini\h($str)` — an `htmlspecialchars(ENT_QUOTES, 'UTF-8')` shortcut defined in the autoloaded `functions.php`. It is namespaced, so in global-namespace templates either `use function mini\h;` or call `\mini\h()`; bare `h()` is not framework-provided there. `htmlspecialchars()` always works.
5. Mini uses chain-of-responsibility handlers, not policy classes (Laravel) or voters (Symfony). Registration:
   $auth->for(Post::class)->listen(fn($q) => ...). Field-level authorization (can(Ability::Update, $post, 'fieldName')) is built in.
6. The Unsafe suffix. Model::save() is auth-checked + row-scoped; Model::saveUnsafe() is final and bypasses both guards. Default to using the safe version.
7. Configuration of services is per-FQCN files, example: _config/<vendor>/<Module>/<Interface>.php files that return the implementation. 
8. Globals are proxies. $_GET, $_POST, $_COOKIE, $_SESSION are ArrayAccess over the PSR-7 request. They look like the native superglobals and read like them,
   but write semantics flow through PSR-7 immutability. Direct mutation ($_SESSION['x'] = 'y') appears to work but the proxy contract is subtle.
9. Typed parameter injection. In closures and controller methods, parameters named `$_0`, `$_1`, ... receive positional URL wildcards (type-coerced for builtins).
   Class-typed parameters resolve from the container; `ServerRequestInterface` receives the current request. Other parameter names match against request attributes.
10. `mini\Http\ResponseAggregate`. A class implementing `getResponse(): ResponseInterface` can be returned from a route file in place of a `ResponseInterface`.
    Avoids forcing inheritance from `Response`/`HtmlResponse` or implementing the full PSR-7 contract on a wrapper.

## Verify before assuming

Mini is more complete than the documentation lets on. Before claiming a feature is missing, reinventing one, or reaching for `composer require`: **read the relevant `src/<Module>/README.md` and its source.** Things that commonly surprise:

- `src/Hooks/` provides full WordPress-action and WordPress-filter equivalents (`Event`, `Trigger`, `Handler`, `Filter`, `PerItemTriggers`, `StateMachine`) — typed and generic.
- `src/Database/Virtual/` is a federated SQL engine — not just a testing tool. It runs a practical SQL subset with SQLite-compatible spellings (CTEs incl. recursive, joins, subqueries, set algebra, GROUP BY/HAVING, the core window functions), **not** standard-conformant SQL. `src/Database/VDB-STATUS.md` is the authoritative supported/unsupported matrix — read it before claiming a construct works. Scalar functions and aggregates are pluggable via `createFunction()` / `createAggregate()`.
- `src/Validator/` + `src/Metadata/` together cover JSON Schema validation *and* annotation export.
- `src/Mail/` is a from-scratch RFC 5322 implementation with streaming MIME — not a wrapper around Symfony Mailer.

## Dependencies

Mini has zero non-PSR dependencies. It *provides* implementations for five PSR contracts (`container`, `http-message`, `http-client`, `simple-cache`, `log`). Before adding a dependency, check whether Mini already covers it.

## Fail Fast, Be Strict

Prefer strictness everywhere. Fail fast and expose potential errors early. Don't be "smart" by guessing what the user meant — require explicit, correct input.

**Example:** `AliasTable` only accepts aliased column names (`users.id`), not original names (`id`). If someone passes `id` to an aliased table, it throws immediately rather than guessing they meant `users.id`.

When encountering a fail-fast exception, the correct response is usually to fix the calling code, not to relax the validation.

## Application structure

1. The host application has its own `composer.json` with PSR-4 autoload and an optional `bootstrap.php` declared in `autoload.files`.
2. Group features as **aspect bundles** under `aspects/<name>/`. Each aspect is a real Composer package — own `composer.json`, PSR-4 namespace, auto-generated `_bootstrap.php` — and can be extracted to a standalone package later with no code changes. Aspects contribute routes, views, static, config, translations, and migrations via path-registry overlays.
3. Use `vendor/bin/mini aspects` to scaffold and sync aspects. Don't hand-write `composer.json` or `_bootstrap.php` for an aspect — let the tool generate them. If an aspect needs custom bootstrap code, create a sibling `bootstrap.php` (no underscore) — it's auto-included.

## Writing a Mini application

How the framework author wants applications built. Follow these unless told otherwise.

- **Controllers sub-route.** `_routes/` only mounts: `_routes/api/users/__DEFAULT__.php` returns `new UsersApi()`, a class extending `mini\Controller\AbstractController` that routes its subtree with `#[GET('/')]`, `#[GET('/{id}')]`, `#[POST('/')]`, `#[PATCH('/{id}')]`, `#[DELETE('/{id}')]`. Put REST behaviour in one abstract base class in the app (list/filter/sort/page, schema, show, create, update, delete, JSON errors); each resource controller is then a few lines naming its entity. That base class is app (Maxi) code, not Mini.
- **Access control is query composition.** Every entity extends a base `Model` whose `query()` returns the rows the *current user* may see: the same `User::query()` gives an admin all users and a member only their friends. Build everything on `query()` (lists, `find`, counts, subqueries like `->in('event_id', Event::query())`); `save()`/`delete()` write through the same scope, so an invisible row cannot be changed. A `PartialQuery` only narrows, so it can be passed around safely. `*Unsafe()` only where there is no user (login, CLI, jobs, migrations) — easy to grep. Rows, not columns: hide fields with `#[IsWriteOnly]` / field-level `can()`.
- **One schema, Mini's.** Describe entities with attributes (`#[Title]`, `#[IsReadOnly]`, `#[IsWriteOnly]`, `#[V\…]`, `#[ForeignKey(references: 'table.col')]`) and read them only through `metadata()`, `validator()` and `model()` — never with reflection in app code. What the PHP declaration already says (types, nullability, defaults) can be added to the stores at bootstrap (`MetadataStore`, `ValidatorStore`); anything Mini lacks gets added to Mini, not patched in the app. A schema endpoint serves `metadata()` + `validator()` JSON, and admin UIs/forms are generated from it.
- **English in code, everything translatable.** UI and error texts go through `t()`; entity/field titles are `#[Title('English')]` (translated automatically). Locale and timezone come from `MINI_LOCALE` / `MINI_TIMEZONE` (`.env`); every request starts with them, a request may change its own (user preference) in middleware. Format with `Fmt` (server) or `Intl` with the app's locale/timezone (browser). Maintain files with `vendor/bin/mini translations add-missing | add-language nb | update-language nb` and commit `_translations/`; production should not auto-create files (custom translator config: keep `addPathAlias(<mini dir>, 'MINI')` for Mini's own strings).
- **Lists must scale.** A list or picker should cost the same for 0 rows and a billion: keyset cursors (`?after=`/`?before=` over sort column + id, never OFFSET), prefix search (`LIKE 'q%'`) on indexed columns read in index order, capped counts (`->limit(1001)->count()`), sortable columns NOT NULL and indexed. Pagination and search happen on the server.
- **Long-running runtimes (Swerve/phasync).** The runner registers services first, then loops: `while (Swerve::accept($static, fn ($req) => $dispatcher->handle($req)))`, with `$dispatcher = Mini::$mini->get(RequestDispatcher::class)`. Services cannot be registered once requests run. Statics are shared by concurrent requests in a worker: per-request state lives in the request scope, never in statics. Limit shared resources with `Swerve::container()`: add the database connection in `swerve.php` (`Swerve::container()->add(PDO::class, fn () => new PDO(...), limit: 20)`) and have `_config/PDO.php` return `Swerve::container()->get(PDO::class)`; Mini's per-request PDO otherwise opens one connection per concurrent request, uncapped, across all workers. Think services, as in an ASP.NET Core app, not PHP's share-nothing request: a connection is held until its `Scope` ends, so hold it only briefly. A WebSocket handler or background loop doesn't keep a connection of its own: each short step runs in a `Scope` of its own (`(new \Scope())->run(fn () => ...)`), whose `db()` connects to MySQL; when the step returns, the PDO instance is released and the connection closes, and only then may `Swerve::container()` create another one. There is no pool. Or the code doesn't touch the database at all and only relays `Swerve::publish()` events; data is loaded by ordinary requests. A singleton service that works for many WebSockets of its worker may hold one long-lived connection (`Lifetime::Singleton`, one per worker against the limit); it must run its queries one at a time (coroutines interleave while waiting on MySQL) and reconnect when MySQL drops an idle connection. Each worker is its own process: a connection never crosses workers. Return WebSockets from controllers with `Swerve\WebSocketResponse::from($request, $handler)`, so the request (session, middleware) completes before the socket starts.
- **Emails are templates.** One `_views/email/_layout.php` (table layout, inline styles) gives every email the same look; each email is a template with `subject`, `preheader` and `content` blocks, rendered with `render()` and sent as `mini\Mail\Email` via `mailer()`. Output is not auto-escaped: `h()` every value, including `t()` results that interpolate user text.
- **Improve Mini instead of working around it.** When Mini is missing something or behaves wrongly, fix it in Mini (with a regression test) rather than adding a workaround in the application.

## Routing

Filesystem-based: `_routes/<path>.php` maps to URL `/<path>`. Wildcards: `_.php` matches a single file segment, `_/` matches a directory segment. Captured values land in `$_GET[0]`, `$_GET[1]`, ... (nearest wildcard at index 0).

Route files **must** return one of:

- A `Psr\Http\Message\ResponseInterface` (e.g. `mini\Http\Message\JsonResponse`, `HtmlResponse`, `FileResponse`, `Response`).
- A `mini\Http\ResponseAggregate` — a class with `getResponse(): ResponseInterface`, resolved lazily before dispatch continues.
- A `Closure` — invoked with **typed parameter injection** (see below); its return value is converted via the converter registry (e.g. a plain array → `JsonResponse`).
- A `Psr\Http\Server\RequestHandlerInterface` — sub-router for a subtree, typically from `__DEFAULT__.php`.

Anything else throws a `RuntimeException`: no `header()`/`echo` (direct output during route file inclusion throws), no returning nothing, no returning scalars/arrays from the file itself — "return data" belongs in Closure and controller-method return values. Direct output ties an application to SAPI runtimes and is not portable to coroutine runtimes. Route files should handle dependency lookup and parameter mapping; business logic belongs in the handlers they delegate to.

### Typed parameter injection (Closure / controller methods)

When a route returns a `Closure` (commonly via PHP's first-class callable syntax `Method(...)`), parameters resolve automatically:

- `$_0`, `$_1`, ... → positional URL wildcards (type-coerced for `int`/`float`/`bool`/`string`).
- Class-typed (e.g. `ServerRequestInterface`, container-resolvable services) → injected by type.
- Other parameter names → matched against request attributes.

The same mechanism drives attribute-based controllers in `src/Controller/`.

### Route examples

```php
// _routes/api/ping.php — trivial, no business logic
<?php return new mini\Http\Message\JsonResponse('pong');
```

```php
// _routes/wiki/_.php — business logic delegated; route just wires args
<?php return new MarkdownPage($_GET[0]);
// MarkdownPage implements ResponseInterface or mini\Http\ResponseAggregate.
```

```php
// _routes/api/orders/_.php — typed injection, container resolves the service
<?php return Mini::$mini->get(OrderController::class)->show(...);
// OrderController::show(int $_0, OrderRepository $repo): ResponseInterface
```

```php
// _routes/api/users/__DEFAULT__.php — sub-router for the /api/users/* subtree
<?php return new UserCRUDApiController(Mini::$mini->get(DatabaseInterface::class));
// Either a class extending mini\Controller\AbstractController, or any class
// implementing Psr\Http\Server\RequestHandlerInterface (e.g. a mounted Slim app).
```

## Database

Mini is **SQL-first**. The immutable `mini\Database\PartialQuery` is the primary query builder. Because each method returns a new instance, composition is safe and it doubles as an access-control primitive: pass a `PartialQuery` into a template instead of materialising rows, and downstream code cannot widen the result set — it can only narrow.

`mini\Database\Model` is the Active Record base. It splits methods into two layers:

- `query()` / `find()` / `save()` / `delete()` — auth-checked via `can()`, row-scoped via `updatable()` / `deletable()`.
- `queryUnsafe()` / `findUnsafe()` / `saveUnsafe()` / `deleteUnsafe()` — `final`, raw, no guards.

Override `query()` to scope rows by user/tenant; the write guards inherit that scope automatically.

`mini\Database\VirtualDatabase` is a full federated SQL engine. It can register any `TableInterface` (CSV, JSON, remote API, another `PartialQuery`, etc.) as a virtual table and execute SQL across heterogeneous sources. Offers `setQueryTimeout()` and `setMaxMaterializedRows()` as **best-effort** guard rails when accepting user-provided SQL — they make runaway queries fail loudly, they are not a security boundary (see `src/Database/Virtual/README.md`).

## Validation and metadata

`mini\Validator` is JSON Schema-compatible (`#[Type]`, `#[MinLength]`, `#[Pattern]`, `#[Format]`, `#[Required]`, `#[Enum]`, ...). Validators are immutable, composable, and exportable as JSON Schema for client-side reuse.

`mini\Metadata` is the JSON Schema annotation vocabulary (`#[Title]`, `#[Description]`, `#[Examples]`, `#[IsReadOnly]`, `#[IsWriteOnly]`, `#[Deprecated]`). Together they describe entity contracts once and drive validation, OpenAPI-style generation, and form/admin UI rendering.

## Hooks and events

`mini\Hooks` provides typed event dispatchers for aspect-to-aspect extension: `Event<T>` (multi-fire), `Trigger<T>` (one-time with memory — late subscribers receive the original payload), `Handler<I,O>` (chain of responsibility, first non-null wins), `Filter<V>` (data pipeline), `PerItemTriggers<S,T>`, and `StateMachine` (validated state transitions). Use these instead of inventing extension points by hand.

## Authentication and authorization

`mini\Auth` is a facade — the application implements `AuthInterface` (sessions, JWT, API keys, whatever) and Mini provides `auth()` for checks. Mini does not prescribe a user model.

`mini\Authorizer` is capability-based authorization: `can(Ability::Delete, $post)` at collection, instance, or field level. Handlers register per type via `$auth->for(Post::class)->listen(...)`. Resources can be classes, instances, or string identifiers (e.g. `'reports.financial'`, `'virtualdatabase.<table>'`).

## E-mail

`mini\Mail` is full RFC 5322 with streaming MIME — large attachments don't materialise in memory. Declarative `Email` API, pluggable transports. Send via `mailer()`.

## Working on Mini itself

- Run targeted tests: `php bin/mini test tests/<Module>/` from the repo root.
- Zero-dependency guarantee: never add a non-PSR runtime dependency. Mini provides the implementations.
- Fail fast, be strict, never guess what a caller meant. Don't overengineer; don't underengineer.
- **Every bug you find gets a regression test, in the same change as the fix.** A bug found by reading code or by review had no test covering it — that absence is why it survived. Prove the test works: revert the fix, watch the test fail, restore it. Test the invariant, not just the reported symptom. `tests/Database/PartialQuery.astcache.php` is the model — it asserts "composing a query is never observable by a later query built from the same SQL string", which is the property that was violated, rather than the one query that happened to expose it.
