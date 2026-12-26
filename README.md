# Atom v4

Open Source, lightweight MVC framework built for **PHP 8.6.0+**.

Designed for fast prototyping, clean modularity, strict typing, adaptive RAM caching, and stateless execution (ready for Swoole, FrankenPHP, ZTS, and microservice architectures).

## Requirements

- **PHP `^8.6.0`** (ZTS / TSR-ready)
- **Composer**

## Installation & Setup

1. Clone the repository:

```bash
gh repo clone AtomFW/Atom
```

2. Install dependencies and initialize `.env`:

```bash
composer install
composer setup
```

3. Configure your environment variables in `.env` and review the configuration files in the `config/` directory:

   - Core: `app.php`, `database.php`, `cache.php`, `session.php`, `filesystem.php`, `logger.php`, `mail.php`, `uid.php`
   - Runtime & API: `async.php`, `atpi.php`, `cron.php`, `updater.php`
   - Modules: `modul.php`, `auth.php`, `oauth.php`, `exchange.php`, `cluster.php`, `mcp.php`, `profiler.php`, `inspector.php`

4. Run core and module database migrations:

```bash
php atom.php migrate
php atom.php module:migrate
```

5. Point the web server at `public/`, see [Web Server](#web-server).

## Web Server

Only `public/` and static files may be reachable from a browser. The project directory also holds `.env`, `runtime/`, `vendor/`, `atom.php`, and `cron.php`, so set the document root to `public/` and publish the static directories separately.

Apache:

```apache
DocumentRoot "/var/www/atom/public"
Alias "/resources" "/var/www/atom/resources"
Alias "/storage/assets" "/var/www/atom/storage/assets"
<Directory "/var/www/atom">
    AllowOverride All
    Require all granted
</Directory>
```

nginx (it does not read `.htaccess`, so this part is required):

```nginx
root /var/www/atom/public;
location / { try_files $uri /index.php$is_args$args; }
location ~ ^/(resources/(css|js|font|image|movie|sound|svg)|storage/assets)/ {
    root /var/www/atom;
    location ~ \.php { return 403; }
}
location = /index.php { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/index.php; fastcgi_pass php:9000; }
```

If the document root has to stay in the project directory, the `.htaccess` file there closes everything except `public/`, the static parts of `resources/`, `storage/assets/`, and `storage/public/`. It needs `mod_rewrite` and `AllowOverride All`. `atom.php` and `cron.php` also refuse to run for a browser.

## Security Defaults

These protections work without any configuration. The variables in brackets change them.

| Protection | Behaviour |
|---|---|
| Bearer tokens | Requests with an `Authorization: Bearer` header get 403. OAuth tokens and Bearer keys of ATPI and MCP work only after `APP_SECURITY_ALLOW_BEARER=true`; `X-API-Key` and Basic credentials do not need it |
| Forms (CSRF) | `POST`, `PUT`, `PATCH` and `DELETE` requests from pages of other sites get 403. `Form::begin()` adds the token; in hand-written forms use `Form::csrfField()`. Requests with an allowed Bearer token, an API key or no session cookie are not affected. Sites and paths that must be open, such as a payment return page: `APP_SECURITY_CSRF_TRUSTED_ORIGINS`, `APP_SECURITY_CSRF_EXCEPT` |
| Model fields | A form can fill only the fields listed in `form()` or `rules()` of a database model. Set roles and statuses in code |
| Signing in | 5 failed attempts per account and address, 20 per address, 50 per account in 15 minutes (`AUTH_LOCKOUT_*`) |
| Request limit | 120 requests per minute per address, also with a token (`APP_RATE_LIMITER_*`) |
| HTTPS | Pages opened over HTTP move to HTTPS when `APP_URL` starts with `https://`; local addresses do not (`APP_FORCE_HTTPS`) |
| Uploads | Executable files are refused; the size limit is `FILESYSTEM_MAX_UPLOAD_BYTES` (10 MB) |
| Images | Images above 64 million pixels are refused before decoding (`FILESYSTEM_IMAGE_MAX_PIXELS`) |
| Profiler and traffic inspector | Open only from the same computer (`PROFILER_ALLOWED_IPS`, `TRAFFIC_INSPECTOR_ALLOWED_IPS`) |
| Cluster | Does not start without `CLUSTER_ENCRYPTION_KEY` and `CLUSTER_SUPERVISOR_SECRET_KEY` |
| Backups | `.env` is added only to encrypted backups (`UPDATER_BACKUP_ENCRYPT`) |

Behind a reverse proxy or a CDN, set `APP_TRUSTED_PROXIES`. Without it Atom sees the address of the proxy instead of
the address of the visitor, so all visitors share one request limit.

Limits and used signatures are kept in `runtime/state`, separately on every server. PHP must be able to write there.

## Routes

- `{name}` in a route matches letters, digits, `_` and `-`, so also a UUID or a name such as `new-offer`. Give a pattern to accept less: `{id:\d+}`.
- A known address with another method gets 405 with the `Allow` header; 404 means that the address does not exist.
- `HEAD` is answered by the `GET` route: the same status and headers, without the content.

Levels in the log are own levels of Atom (`T4LOG::PRIORITY_*`), the same on every system. A higher number is more serious: `DEV` 0, `DEBUG` 1, `INFO` 2, `NOTICE` 3, `WARNING` 4, `ERR` 5, `CRIT` 6, `ALERT` 7, `EMERG` 8.

`LOG_LEVEL` in `.env` is the least serious level that is written, for example `LOG_LEVEL=warning` (or `4`) skips `NOTICE` and everything below. Without it everything is written. Tools that listen to log events still get every entry.

Do not pass `LOG_ERR` or `E_WARNING` of PHP to the logger: their numbers mean something else. `log()` also accepts names, such as `error` or `dev`; an unknown level is written as `NOTICE`.

What else the logger does:

- All entries of one request have the same number. ATPI returns it in the `X-Request-ID` header; a number sent by the client is kept.
- Passwords, tokens and keys are replaced with `[REDACTED]`, also inside the message (`password=...`, `Bearer ...`, `https://user:password@host`).
- A warning or an error repeated within `LOG_REPEAT_SECONDS` (default 60) is written once, then one line tells how many times it was repeated.
- Only the newest `LOG_MAX_FILES` files (default 14) stay in each log folder, and a file bigger than `LOG_MAX_FILE_SIZE_BYTES` is continued in the next one. Set 0 to turn a limit off.
- `dev()` writes to a separate file, `runtime/log/dev/*.t4log`.
- `LOG_DRIVER=stdout` writes one JSON object per line; `LOG_STDOUT_JSON=false` gives plain text.

Answers 4xx are written to the log as `NOTICE` (exceptions of Atom) or `WARNING` (other exceptions), and 5xx as `ERR` or `CRIT`.

## Own Configuration Files

Files from `config/` are read when their names are registered before the application starts:

```php
Config::register('shop');          // config/shop.php
$app = new Atom(dirname(__DIR__));
config('shop.currency.code');
```

With `CACHE_DRIVER=redis`, `$app->cache()` uses Redis. When Redis does not answer, files are used and the log gets a warning.

## Table `servers`

At startup Atom looks for its own server in the table `servers`, by the address of the server.

| Situation | What happens |
| --- | --- |
| The server is in the table | Its row is used. |
| The server is missing | A `CRIT` entry in the log and the application stops. |
| It is missing and `CLUSTER_ON=true` | Atom checks that the keys of the cluster are set, then adds the server. |
| It is missing and `APP_SERVERS_AUTO_REGISTER=true` | Atom adds the server. |
| `APP_SERVERS_TABLE=false` | The table is never asked. Atom describes the server itself and keeps that in its cache, with the same keys as a row. |

Without the table, saved connections and events use the id from `APP_SERVER_ID` (default 1, the row created by the migrations).

## Databases

The core, its modules and their migrations are written once and run on every database below. Choose it with `DB_DRIVER` in `.env`; the drivers are described in `config/database.php`.

| `DB_DRIVER` | Database | Needs | Checked |
|---|---|---|---|
| `mysql` | MySQL 8, MariaDB | `pdo_mysql` | integration tests on MySQL 8.4; MariaDB: generated SQL only |
| `sqlite` | SQLite | `pdo_sqlite`; no `DB_HOST` or login, optional `DB_PATH` | integration tests |
| `pgsql` | PostgreSQL | `pdo_pgsql` | integration tests on PGlite (PostgreSQL in WebAssembly) |
| `sqlsrv` | SQL Server | `pdo_sqlsrv` | generated SQL only |

A migration that works everywhere is a file named `<name>.schema.php`:

```php
<?php

use Atom\DataBase\Schema\{SchemaBuilder, SchemaMigration, TableDefinition};

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('notes', static function (TableDefinition $table): void {
            $table->id();
            $table->string('title')->unique();
            $table->dateTime('created_at')->useCurrent();
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('notes');
    }
};
```

Table names get the configured prefix by themselves. Plain `<name>.up.sql` and `<name>.down.sql` files still work, but they are written for one database. Differences to keep in mind:

- SQLite adds foreign keys only while a table is being created, so the core migrations leave them out there.
- PostgreSQL compares text case-sensitively, also in columns that ignore case on MySQL and SQLite.
- Only MySQL and MariaDB refresh `updated_at` by themselves; set it in your code to stay portable.

## Key Features

- **Adaptive PHP RAM Cache (`Atom\Cache\MemoryCacheManager`)**: Unified cross-platform in-memory cache automatically selecting `apcu`, System V IPC shared memory (`sysvshm` + `sysvsem` + `sysvmsg`), or bounded PHP runtime memory with automatic `\Time\Duration` TTL self-purging, tags, lists/sets, locks, and queues.
- **Rich Auto-Mapping & Validation (`Atom\DataBase\AutoMapped` / `Atom\Filter\TypeCaster`)**: Out-of-the-box bidirectional mapping between Database, PHP 8.6 models, and HTTP forms (`email`, `slug`, `phone`, `mac`, `hex_color`, `semver`, `ip`/`ip_bin`/`ipv4_int`, `uri`/`url`, `csv`, `set`, `int_list`, `gzjson`, `money`/`cents`, `percent`, `timestamp`, `duration`, `point`, `uuid_bin`, `ulid_bin`, enums, and custom callback validators in `Atom\Model`).
- **Extensible Module System (`Atom\Modules\Modul`)**: Configuration-driven modules in `Atom/Modules/` (`config/modul.php`) with required-module verification, kernel `boot()` hooks, custom CLI commands, per-module `migration/` SQL/PHP `up` & `down` runners, and automatic discovery of per-module `tests/` suites.
- **Graphical Debug Error Inspector (`Atom\Modules\ErrorDebugger`)**: Interactive dark-mode error diagnostics active strictly when `APP_DEBUG=true`, displaying `-5` / `+5` source context lines, full file path + line + column/verse, complete causal & lifecycle event tree, and `#[\SensitiveParameter]`-redacted arguments.
- **Atom CLI Terminal (`Atom\Terminal\Terminal` / `atom.php`)**: Interactive REPL and command runner with Atom ASCII banner, TSR/ZTS status, ANSI colors, `ProgressBar`, tab-completion (`bash`/`zsh`/`pwsh`), automatic CSS/JS minification (`minify`), module migrations, and dynamic invocation of any `Atom\*` class (`call`).

- **Async Engine (`Atom\Async`)**: Swoole / OpenSwoole coroutines when available, otherwise native `\Fiber` + `\Io\Poll\Context` scheduling on FPM, CLI, FrankenPHP, and Windows, with runtime detection.
- **HTTP Client & Webhooks (`Atom\HttpClient`)**: Native asynchronous client (`Atom::$app->http`) running hundreds of requests at once on cURL multi, with HTTP/2, reused connections, streams, retries, SSRF protection, and signed webhooks. See [HTTP Client](#http-client--webhooks).
- **ATPI (`Atom\Atpi`)**: Pure-data API routing with versioned groups, resources, SSE, per-route output formats (JSON, XML, Problem JSON, NDJSON, text, binary), CORS, rate limiting, and HMAC-SHA256 request signing between Atom instances.
- **LiveData (`Atom\LiveData`)**: Server-Sent Events with `Last-Event-ID` catch-up and keep-alive heartbeats, usable in single routes or as a dedicated microservice (`APP_ATOM_ROLE=livedata`).
- **Cron Scheduler (`Atom\Cron`)**: One entry point (`cron.php` or `cron:run`) for all tasks, with database, Redis, file, and memory stores and distributed per-task locks.
- **Updater & Backups (`Atom\Updater`)**: Checkpointed migration upgrades and downgrades, plus verifiable backups with optional AEAD encryption.
- **Identifiers (`Atom\Uuid`)**: UUID v1/v4/v6/v7/v8, ULID, TypeID, NanoID, KSUID, and Snowflake, configured in `config/uid.php`.

## Built-in Modules

Modules are switched on and off in `config/modul.php` or through `.env`. Defaults without `.env` overrides:

| Module | Purpose | Default |
| --- | --- | --- |
| `String` | String utilities (required) | on |
| `NameGenerator` | Name generation | on |
| `ErrorDebugger` | Graphical error diagnostics when `APP_DEBUG=true` | on |
| `UserAuth` | User login, accounts, and password hashing | on |
| `OAuth` | OAuth 2.0 + PKCE authorization | on |
| `AtomExchange` | Encrypted, authenticated data exchange between Atom nodes | on |
| `AccessGuard` | Early blocking by IP/CIDR, fingerprint, and country | on |
| `AtomCluster` | Load balancing and state synchronization across Atom servers | off |
| `McpServer` | Model Context Protocol server for authenticated AI agents | off |
| `PerformanceProfiler` | CPU, RAM, I/O, and SQL profiling with an HTML dashboard | off |
| `TrafficInspector` | Inspection of incoming requests and outgoing responses | off |
| `LogStream` | Read-only, signed log and diagnostics streaming | off |

## Project Structure

- `Atom/` — Core framework components and built-in modules (`Atom/Modules/`)
- `app/` — Application controllers, models, and views
- `config/` — Framework and application configuration files
- `migrations/` — Application database migrations (the core keeps its own in `Atom/DataBase/migrations/`)
- `public/` — Web entry point (`public/index.php`)
- `runtime/` — Generated cache, logs, temporary files, and test runtime artifacts
- `atom.php` — CLI terminal entry point
- `cron.php` — Cron entry point for the system crontab
- `tests/Atom/` — PHPUnit test suite for `Atom\` (plus module tests in `Atom/Modules/*/tests/`)

## Atom CLI Terminal Usage

```bash
# Launch interactive REPL with tab-completion
php atom.php

# Show Atom banner, version, TSR/ZTS status, and diagnostics
php atom.php version
php atom.php about

# Minify CSS and JS assets into storage/assets (the folders stay), or join them into one file
php atom.php minify
php atom.php minify --single

# Manage modules and module migrations (up & downgrade)
php atom.php module:list
php atom.php module:verify
php atom.php module:migrate
php atom.php module:downgrade ErrorDebugger --steps=1

# Check migration status, or roll back core migrations
php atom.php migrate:status
php atom.php migrate:down

# Check .env against the installed Atom version, or look one variable up in the PHP files
php atom.php env:validate
php atom.php env:validate CACHE_DRIVER

# Start the Swoole / OpenSwoole HTTP worker with the routes from public/index.php, and inspect the runtime
php atom.php serve
php atom.php runtime:status

# List and run scheduled tasks
php atom.php cron:list
php atom.php cron:run

# Create and list backups, check updater status
php atom.php backup:create
php atom.php backup:list
php atom.php update:status

# Dynamically call any Atom\* class method and inspect returned data
php atom.php call Filter\TypeCaster::supportedTypes
php atom.php call Modules\NameGenerator\Name::generate 16 usr_
```

Every command returns its result as the exit code (`0` = success), so scripts and CI can rely on it.

## Safe Access to `.env` (MCP Agents & Terminal)

Agents and the terminal can work with **single variables** of `.env`. PHP reads and writes the file; its content is never sent.

| MCP tool | Terminal | Purpose |
| --- | --- | --- |
| `atom.env.list` | `env:list [--all]` | Names and access levels, never values |
| `atom.env.get` | `env:get KEY` | Read one variable |
| `atom.env.set` | `env:set KEY VALUE` | Change one variable |
| `atom.env.validate` | `env:validate [KEY]` | Check the file, or whether PHP code reads the variable |

Access is off until the owner switches it on by hand:

```dotenv
MCP_ENV_ON=true          # off without this exact line
MCP_ENV_READ_ONLY=true   # false also allows changes
MCP_ENV_WRITABLE=        # optional list, e.g. APP_LOCALE,CACHE_*
MCP_ENV_DENY=            # optional list of additionally refused variables
```

- The switches are read from the `.env` file itself. Process variables, the configuration cache, `config/mcp.php`, and agents cannot open access.
- **Refused completely:** passwords, tokens, keys, user names, the database name and type, e-mail addresses, variables unknown to the PHP code, and any value that looks like a secret.
- **Read-only:** addresses, paths, security switches, and all `MCP_*` settings.
- MCP changes also need `MCP_ALLOW_WRITE_ACTIONS=true`, and all `.env` tools need `MCP_AUTH_ON=true`. The server itself needs `MCP_SERVER_ON=true` and `MODULE_MCP_SERVER=true`.
- `env:validate` works in the terminal even when access is off, because it shows no values.
- Changes and refused attempts are recorded in `runtime/log/env_changes.log`.
- Agents cannot run `env:*`, `call`, `config:show`, `backup:restore`, or key generation through `atom.terminal.run`.
- Keep `MCP_ALLOW_CLASS_INVOCATION=false`: running arbitrary PHP methods cannot be fully contained.

## HTTP Client & Webhooks

`Atom::$app->http` connects to other sites. Settings live in `config/http.php` (`HTTPCLIENT_*` in `.env`); every setting has a default.

```php
$http = Atom::$app->http;

// One request
$name = $http->get('https://api.example/users/7')->json('name');

// Many at once: the total time is that of the slowest one, not their sum
$results = $http->pool([
    'user'  => 'https://api.example/users/7',
    'order' => $http->request('POST', 'https://shop.example/orders', ['id' => 7]),
]);
$results['user']->json('name');   // throws if this request got no response
$results->errors();               // requests without a response

// Start now, collect later
$weather = $http->getAsync('https://weather.example/now');
$orders = loadOrdersFromDatabase();
$weather->await()->json();

// A reusable client: every setting returns a new, immutable one
$api = $http->baseUrl('https://api.example/v2')->withToken($token)->timeout(10)->retry(3)->throwOnError();
$api->post('/invoices', ['total' => 100]);
```

| Need | Methods |
| --- | --- |
| Requests | `get` `post` `put` `patch` `delete` `head` `options` `send`, and `getAsync` `postAsync` … returning a `Future` |
| Many at once | `pool` (all results), `each` / `asCompleted` (as they arrive, also from endless generators), `race` (first success), `awaitAll` |
| Waiting for a condition | `waitFor`, `waitForAsync` (repeat until a remote job is done) |
| Files | `download`, `downloadMany`, `upload`, `attachFile`, `attach`, `saveTo`, `onProgress` |
| Streams | `stream()->chunks()` / `lines()` / `jsonLines()` / `events()`, and `events()` with automatic reconnection (SSE) |
| Data format | `asJson` (default), `asForm`, `asMultipart`, `acceptJson`, `withQuery`, `withHeaders`, `withCookies`, `withCookieJar` |
| Login | `withToken`, `withBasicAuth`, `withDigestAuth`, `withClientCertificate` |
| Reliability | `timeout`, `retry`, `withIdempotencyKey`, `cache`, `throwOnError`, `beforeSending`, `afterResponse` |
| Response | `ok` `failed` `status` `json` `into` `intoList` `xml` `header` `cookies` `links` `throw` `save` `timings` |

- **Safety:** private and loopback addresses are blocked by default (SSRF), also after redirects and when a public name points to them. List trusted internal hosts in `HTTPCLIENT_ALLOWED_PRIVATE_HOSTS` or call `allowPrivateNetwork('10.0.0.5')`. Call `onlyPublicNetwork()` whenever the URL comes from a user. Tokens and cookies are not passed on to another site by a redirect.
- **Retries:** off by default. POST and PATCH are repeated only when the server has certainly not received them or with an `Idempotency-Key`.
- **Tests:** `$fake = $http->fake(['GET https://api.example/*' => ['name' => 'Anna']])`, then `$fake->assertSent(...)`.

Receiving a signed webhook (sources are listed under `webhooks` in `config/http.php`: Standard Webhooks, GitHub, Stripe, or any HMAC header):

```php
$app->router->post('/hooks/shop', static function (Request $request, Response $response): string {
    try {
        // Verified now, processed after the response is sent; repeated deliveries are skipped
        Atom::$app->http->webhooks('default')->accept($request, static function (WebhookMessage $message): void {
            processOrder($message->type, $message->json());
        });
    } catch (WebhookException $e) {
        $response->statusCode($e->status());
        return 'Rejected';
    }
    return 'OK';
});
```

Another Atom site sends it with `$http->sendWebhook('https://partner.example/hooks/shop', ['type' => 'order.paid'], $secret)`.
A message may still arrive twice in rare cases, so make the handler safe to repeat.

## Quick: Placeholders in Views and Texts

`{{products.0.available}}` in a view or layout file is replaced with a value given by the application. A missing value
always throws `Atom\Quick\QuickException`, so a typo never reaches a visitor:

```text
{{products.3.available}} in …/resources/Views/shop.php on line 12 cannot be filled in: "products" has no "3". It has: 0, 1.
```

Give values under any key; the first place that has the key wins:

```php
return $app->view->renderView('shop', ['products' => $products]);       // 1. parameters of the view
$app->view->assign('page.title', 'Shoes');                              // 2. values of the view
quick()->set('shop.open', true);                                        // 3. values for all views of this request
quick()->set('products', static fn(): array => Product::findAll());     // a function runs only when a view needs it
```

| In the view | Result |
| --- | --- |
| `{{products.0.available}}` | value escaped for HTML |
| `{{products.first.name}}`, `{{products.last.name}}`, `{{products.count}}` | first and last element, number of elements |
| `{{products.(main\|first\|0).name}}` | the first of these names that leads to a value |
| `{{product.unit_price}}` | element of an array, public property, `getUnitPrice()`, `isUnitPrice()` or `hasUnitPrice()` |
| `{{product.note ?? "none"}}` | text for a value that may be missing |
| `href="{{url:product.link}}"` | path on this site or an `http`, `https`, `mailto` or `tel` address; any other, such as `javascript:`, throws |
| `<script>show({{js:products}})</script>` | value for JavaScript with its own quotes, also in `onclick="…"` |
| `{!! page.trustedHtml !!}` | raw HTML, only for content you trust |
| `{{atom.version}}`, `{{config:app.name}}` | data and settings of Atom allowed in `config/quick.php` |
| `@{{name}}` | `{{name}}` left for a JavaScript template; `{{{name}}}` is never touched |

The value always becomes text: `null` is empty, a list is JSON, a date uses `app.datetimeFormat`. An object that has no
text form throws an exception.

For other texts, such as an e-mail, use `quick()->render('Hello {{name}}', ['name' => $name])`; pass `escapeHtml: false` for plain text.

- Only placeholders **written in the view file** are replaced. Text printed by PHP (`<?= $comment ?>`) and inserted values stay as they are, so a visitor who types `{{config:...}}` sees exactly that.
- `quick()->render($text)` and `$this->interpolateHtml($html)` replace every placeholder in the given text, so never pass them text that contains data from visitors.
- Data of Atom is shown only when it is listed in `QUICK_ATOM` and `QUICK_CONFIG`. Secrets, user names and database settings are never shown, even when they are listed.
- Escaping for HTML does not protect every place, so Quick checks where a placeholder stands. `{{key}}` in `<script>`, `<style>`, `onclick`, `style`, at the start of `href`, `src` or a similar attribute, or inside a tag without quotes throws an exception that tells what to write instead. The check runs once, when the view is prepared, and does not cover `{!! key !!}` or HTML tags printed by PHP code.
- Attributes run as code by JavaScript libraries (`x-data`, `@click`, `v-on:…`) look like ordinary ones, so use `{{js:key}}` there yourself.
- Render partial views with `<?= $this->renderViewOnly('parts/header', $params) ?>`. Placeholders are not filled in files loaded with `include`.
- Views with placeholders are prepared once in `runtime/cache/views`. The directory must be writable; `php atom.php cache:clear` empties it.
- `QUICK_ON=false` turns placeholders in views off, except for `{{content}}` in a layout.

## Testing & Code Quality

Temporary files created during test runs are stored in `runtime/temp/` and cleaned up automatically. Both `tests/Atom` and per-module `Atom/Modules/*/tests` suites run together during global test execution:

```bash
# Database tests always run on SQLite; to include MySQL and PostgreSQL, set ATOM_TEST_MYSQL_DSN
# and ATOM_TEST_PGSQL_DSN (see tests/Atom/Database/TestDatabases.php)
# Run PHPUnit tests (Core + App + Modules)
composer test

# Run PHPStan static analysis (level 5)
composer stan

# Run PHPCS code style check / auto-fix
composer lint
composer fix

# Run PHPStan + PHPUnit together
composer check
```

## Documentation

Generate API documentation with Doctum:

```bash
composer docs
```

## License

See [License.md](License.md) (Community License (FCL) 2.0).

## Authors

- [@Timonix](https://www.github.com/di-Timonix)
