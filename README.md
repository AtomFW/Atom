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

   - Core: `app.php`, `database.php`, `cache.php`, `session.php`, `filesystem.php`, `logger.php`, `mail.php`, `uid.php`, `quick.php`, `permission.php`, `translation.php`
   - Runtime & API: `async.php`, `atpi.php`, `cron.php`, `updater.php`
   - Modules: `modul.php`, `auth.php`, `oauth.php`, `exchange.php`, `cluster.php`, `mcp.php`, `profiler.php`, `inspector.php`

4. Run core and module database migrations:

```bash
php atom.php migrate
php atom.php module:migrate
```

   Run them also after every update of Atom.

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
| Content Security Policy | Pages load scripts, styles and fonts only from this site and the hosts listed in `csp` of `config/app.php`, and send forms only here. Add the hosts of your views, or try a policy without blocking first (`APP_SECURITY_CSP`, `APP_SECURITY_CSP_REPORT_ONLY`) |
| ATPI in browsers | Pages of other sites cannot call ATPI. Allow one in `ATPI_CORS_ORIGIN`; use `*` only for public data, without keys and tokens |
| PHP version | Atom removes the `X-Powered-By` header of PHP. For files that work without Atom set `expose_php=Off` in `php.ini` |
| Redirects | `redirect()` leads only to paths, the host of `APP_URL` and the hosts in `APP_REDIRECT_HOSTS`; another address gets 400. For a payment or sign-in page chosen by the application use `redirectExternal()` |
| Permissions | Whatever nobody allowed is refused, and a refusal wins over every permission. See [Permissions](#permissions) |
| Allowed values | A model does not store a role, a status or another value that is not on the list of its column (`DB_ALLOWED_VALUES_CHECK`). See [Allowed Values](#allowed-values) |
| Accounts | Only accounts with the status `active` or `pending_verification` can sign in or use OAuth tokens and API keys |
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

`SECURITY_FINGERPRINT_SALT` and `LOG_AGENT_SALT` may stay empty: the server then draws them once and keeps them in `runtime/state/salts.json`.
A value from `.env` always comes first. Servers that share bans of fingerprints need the same `SECURITY_FINGERPRINT_SALT`; changing it makes
earlier bans of fingerprints useless.

`php atom.php salt:save` writes the drawn salts to `.env` with the same values, so nothing is lost. Use it before moving the application or
when many servers need a common salt: run it on one server and copy both lines to `.env` of the others. A value that is already set is never replaced.

## Routes

- `{name}` in a route matches letters, digits, `_` and `-`, so also a UUID or a name such as `new-offer`. Give a pattern to accept less: `{id:\d+}`.
- A known address with another method gets 405 with the `Allow` header; 404 means that the address does not exist.
- `HEAD` is answered by the `GET` route: the same status and headers, without the content.
- Options of a route or a group are `atpi`, `format`, `permission`, `confirmPassword`, `public`, `before` and `after`: `['permission' => 'articles.edit']`. Any other name throws an exception, so a misspelt `permission` never leaves a route open.

### Routes without a Controller

A route may run a function. It gets what its parameters ask for:

```php
$router->get('/offer/{id}', static fn(int $id, Request $request): array => ['id' => $id, 'language' => $request->getLocale()]);
```

- A parameter named like a part of the address gets its value as `string`, `int`, `float`, `bool` or an enum with values. A value that does not fit the type gives 404.
- `Request`, `Response` and `Atom` are recognized by their types. The first two parameters without a type are the request and the response, unless they are named like a part of the address.

Shorter ways for frequent cases:

```php
// A page with values, given at once or by a function. An answer other than an array is sent instead of the page
$router->view('/about', 'about', ['year' => 2026]);
$router->view('/offer/{id}', 'shop.offer', static fn(int $id): array => ['offer' => Offer::findOne(['id' => $id])]);

$router->redirect('/product/{id}', '/shop/{id}', 301);
$router->match(['get', 'post'], '/contact', [SiteController::class, 'contact']);

// Instead of the page 404; inside a group only for addresses of the group. null shows the usual page
$router->fallback(static fn(Request $request): string => 'There is no page ' . htmlspecialchars($request->getUrl()));

// Functions around a route, or around every route of a group
$router->group('/shop', static function (Router $router): void {
    $router->get('/cart', [CartController::class, 'index']);
}, [
    'before' => static fn(Request $request, Response $response): ?string => Shop::isOpen() ? null : 'The shop is closed.',
    'after' => static fn(mixed $result, Request $request, Response $response): mixed => $result,
]);

// Every file of the folder returns: static function (Router $router): void { ... }
$router->files(dirname(__DIR__) . '/app/route');
```

- When `before` returns anything other than null, that is the answer and the route does not run. `after` returns the result to send. Both take one function or a list; the group is first before the route and last after it.
- Permissions are checked before `before`. A check written inside `before` works, but `route:review` cannot see it, so use the option `permission` where you can.
- The later of two routes with the same method and address wins.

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

With `APP_CONFIG_AUTOLOAD=true` in `.env` all files of the folder are read without registering, also in the terminal and in cron, which do not
run `public/index.php`. Each of them must then return an array. Files whose names have a dot (`shop.example.php`) and subfolders are left out.
After changing the configuration of an application with `APP_DEBUG=false` run `php atom.php config:clear`.

With `CACHE_DRIVER=redis`, `$app->cache()` uses Redis. When Redis does not answer, files are used and the log gets a warning.

## Identity of the Server

Every server has a constant UUID, so many servers can share one database and logs. Atom draws it at the first start and keeps it in
`runtime/state/server.json`; read it in code from `$app->server->uuid`. It is saved with migrations, scheduled tasks, messages of the queue,
connections, events, bans, and in the JSON log. It does not change with the address or the name of the machine.

```bash
php atom.php server:id            # show the UUID
php atom.php server:id --renew    # give a new one to a project copied from another server
```

When `runtime/` does not survive a restart (for example a container without a volume), set `APP_SERVER_UUID` in `.env`. The log gets a
warning when the project is started on a machine with another name, or when the UUID cannot be saved.

### Table `servers`

The list of all servers belongs to the module `AtomCluster` and is used when `CLUSTER_ON=true`. To have the list without the rest of the
cluster, set `MODULE_ATOM_CLUSTER=true` and `CLUSTER_SERVERS_TABLE=true`. A server finds its row by its UUID and keeps its name, system,
address and last activity up to date: `atom_module(AtomCluster::class)->servers()?->ofServer($app->server->uuid)`.

| Situation | What happens |
| --- | --- |
| The server is missing in the table | It adds itself, with a `NOTICE` in the log. |
| It is missing and `CLUSTER_SERVERS_AUTO_REGISTER=false` | A `CRIT` entry in the log and the application stops. |
| The keys of the cluster are not set | A `CRIT` entry in the log and the application stops. |
| The table does not exist | The application stops with a hint to run `php atom.php migrate`. |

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

Table names get the configured prefix by themselves. Read it from `$app->db->prefix` or `$app->db->getPrefix()`; it cannot be changed, and `$app->db->withPrefix('old_')` gives a second connection object with another prefix. Plain `<name>.up.sql` and `<name>.down.sql` files still work, but they are written for one database. Differences to keep in mind:

- SQLite adds foreign keys only while a table is being created, so the core migrations leave them out there.
- PostgreSQL compares text case-sensitively, also in columns that ignore case on MySQL and SQLite.
- Only MySQL and MariaDB refresh `updated_at` by themselves; set it in your code to stay portable.

## Key Features

- **Adaptive PHP RAM Cache (`Atom\Cache\MemoryCacheManager`)**: Unified cross-platform in-memory cache automatically selecting `apcu`, System V IPC shared memory (`sysvshm` + `sysvsem` + `sysvmsg`), or bounded PHP runtime memory with automatic `\Time\Duration` TTL self-purging, tags, lists/sets, locks, and queues.
- **Rich Auto-Mapping & Validation (`Atom\DataBase\AutoMapped` / `Atom\Filter\TypeCaster`)**: Out-of-the-box bidirectional mapping between Database, PHP 8.6 models, and HTTP forms (`email`, `slug`, `phone`, `mac`, `hex_color`, `semver`, `ip`/`ip_bin`/`ipv4_int`, `uri`/`url`, `csv`, `set`, `int_list`, `gzjson`, `money`/`cents`, `percent`, `timestamp`, `duration`, `point`, `uuid_bin`, `ulid_bin`, enums, and custom callback validators in `Atom\Model`).
- **Extensible Module System (`Atom\Modules\Modul`)**: Configuration-driven modules in `Atom/Modules/` (`config/modul.php`) with required-module verification, kernel `boot()` hooks, custom CLI commands, per-module `migration/` SQL/PHP `up` & `down` runners, and automatic discovery of per-module `tests/` suites.
- **Graphical Debug Error Inspector (`Atom\Modules\ErrorDebugger`)**: Interactive dark-mode error diagnostics active strictly when `APP_DEBUG=true`, displaying `-5` / `+5` source context lines, full file path + line + column/verse, complete causal & lifecycle event tree, and `#[\SensitiveParameter]`-redacted arguments.
- **Atom CLI Terminal (`Atom\Terminal\Terminal` / `atom.php`)**: Interactive REPL and command runner with Atom ASCII banner, TSR/ZTS status, ANSI colors, `ProgressBar`, tab-completion (`bash`/`zsh`/`pwsh`), module commands such as `minify`, module migrations, and dynamic invocation of any `Atom\*` class (`call`).

- **Async Engine (`Atom\Async`)**: Swoole / OpenSwoole coroutines when available, otherwise native `\Fiber` + `\Io\Poll\Context` scheduling on FPM, CLI, FrankenPHP, and Windows, with runtime detection.
- **Database under Swoole / OpenSwoole**: every coroutine works on its own connection with its own transaction, taken from a pool and given back at the end of the request. `DB_POOL_MAX` (10) is the limit of one worker: multiplied by the number of workers it must fit in `max_connections` of the database. Do not keep `$app->db->pdo` in a property, because it belongs to the current coroutine; keep `$app->db`. Before a long wait call `$app->db->releaseConnection()`.
- **Sessions**: `SESSION_DRIVER=redis` keeps them in Redis on every server (nginx, Apache, OpenSwoole), so many servers may share them; `database` in the table `SESSION_DB_TABLE`, created on first use; `file` uses `SESSION_FILE_PATH`, `cookie` the native sessions of PHP. While Redis or the table cannot be used, sessions are kept in `runtime/sessions` and a warning is logged.
- **HTTP Client & Webhooks (`Atom\HttpClient`)**: Native asynchronous client (`Atom::$app->http`) running hundreds of requests at once on cURL multi, with HTTP/2, reused connections, streams, retries, SSRF protection, and signed webhooks. See [HTTP Client](#http-client--webhooks).
- **ATPI (`Atom\Atpi`)**: Pure-data API routing with versioned groups, resources, SSE, per-route output formats (JSON, XML, Problem JSON, NDJSON, text, binary), CORS, rate limiting, and HMAC-SHA256 request signing between Atom instances.
- **LiveData (`Atom\LiveData`)**: Server-Sent Events with `Last-Event-ID` catch-up and keep-alive heartbeats, usable in single routes or as a dedicated microservice (`APP_ATOM_ROLE=livedata`).
- **Cron Scheduler (`Atom\Modules\Cron`)**: One entry point (`cron.php` or `cron:run`) for all tasks, with database, Redis, file, and memory stores and distributed per-task locks.
- **Updater & Backups (`Atom\Modules\Updater`)**: Checkpointed migration upgrades and downgrades, plus verifiable backups with optional AEAD encryption, and [updates sent by agents](#updates-sent-by-mcp-agents) as ZIP or RAR.
- **Templates (`Atom\Runner`)**: Directives, layouts and components similar to Blade, with checks of unsafe places. See [Runner](#runner-templates).
- **HTML Documents (`Atom\Modules\Dom\HtmlDocument`)**: Reading and changing HTML with CSS selectors through the built-in library Tdom: `atom_module(Dom::class)->html($html)->find('a.link', 0)?->text()`. Off by default; by setting `MODULE_DOM=true` you accept the [license of Tdom](#license).
- **Identifiers (`Atom\Uuid`)**: UUID v1/v4/v6/v7/v8, ULID, TypeID, NanoID, KSUID, and Snowflake, configured in `config/uid.php`.

## Built-in Modules

Modules are switched on and off in `config/modul.php` or through `.env`. Defaults without `.env` overrides:

| Module | Purpose | Default |
| --- | --- | --- |
| `NameGenerator` | Name generation | on |
| `ErrorDebugger` | Graphical error diagnostics when `APP_DEBUG=true` | on |
| `UserAuth` | User login, accounts, and password hashing | on |
| `OAuth` | OAuth 2.0 + PKCE authorization | on |
| `AtomExchange` | Encrypted, authenticated data exchange between Atom nodes | on |
| `KeyRotation` | Regular change of the keys shared by applications of Atom, see [Changing Keys](#changing-keys-between-applications) | off |
| `AccessGuard` | Early blocking by IP/CIDR, fingerprint, and country | on |
| `Translation` | Texts in many languages, also for JavaScript | on |
| `AllowedValueScript` | Lists from `allowed_values` for JavaScript; opens an address only for lists you name | on |
| `Mail` | Sending emails | on |
| `Images` | Changing images and their metadata | on |
| `Queue` | Tasks done later by a worker, kept in Redis or in the database | on |
| `WebPush` | Notifications in browsers | on |
| `HtmlCleaner` | Removing dangerous code from HTML written by visitors | on |
| `Upload` | Receiving files, also in parts, and checking their content | on |
| `Cron` | Scheduled tasks (`cron.php`, `cron:run`) | on |
| `Updater` | Updates with a way back, and backups | on |
| `Shrink` | Smaller CSS and JavaScript files (`minify`) | on |
| `WebManifest` | File `manifest.json` for installing the page as an application | on |
| `SchemaOrg` | Data for search engines (JSON-LD) | on |
| `VisitorStats` | Browser and bot detection, saved connections and events | on |
| `Audit` | Mistakes in settings, outdated names, open doors, see [Audit](#audit-of-the-application) | on |
| `Dom` | Reading and changing HTML with Tdom, which has its own license | off |
| `AllowedValueManager` | Safe changes of the lists in the table `allowed_values` | off |
| `PermissionManager` | Roles and permissions in the database, with tools to manage them safely | off |
| `AtomCluster` | Load balancing and state synchronization across Atom servers | off |
| `McpServer` | Model Context Protocol server for authenticated AI agents | off |
| `PerformanceProfiler` | CPU, RAM, I/O, and SQL profiling with an HTML dashboard | off |
| `TrafficInspector` | Inspection of incoming requests and outgoing responses | off |
| `LogStream` | Read-only, signed log and diagnostics streaming | off |

Take a running module with `atom_module()`, for example `atom_module(Mail::class)->mailer()`. When the module is off, it throws an exception
that names the module. The core does not use the class of any module, so each of them can be turned off.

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

# Create and edit templates (see "Templates in the Terminal"), and show their mistakes with file and line
php atom.php view:make shop/cart --title="Your cart"
php atom.php view:convert about
php atom.php view:check

# Create first versions of code; nothing is replaced, migrated or switched on
php atom.php controller:make Offer --actions=index,show
php atom.php model:make Offer offers --fields=name:string,price:money,note:?text
php atom.php migration:make offers --fields=name:string,price:money,note:?text
php atom.php module:make Shop

# Look for mistakes in the whole application (see "Audit of the Application")
php atom.php audit
php atom.php audit --app --strict

# Check .env against the installed Atom version, or look one variable up in the PHP files
php atom.php env:validate
php atom.php env:validate CACHE_DRIVER

# Start the Swoole / OpenSwoole HTTP worker with the routes from public/index.php, and inspect the runtime
php atom.php serve
php atom.php runtime:status

# Change the keys shared with other applications of Atom and test the connections (module KeyRotation)
php atom.php keys:rotate
php atom.php keys:test

# List and run scheduled tasks
php atom.php cron:list
php atom.php cron:run

# Create and list backups, check updater status
php atom.php backup:create
php atom.php backup:list
php atom.php update:status

# Updates sent by agents as archives: list them, take one back
php atom.php update:packages
php atom.php update:undo pkg_20261230_164011_ab12cd34

# Dynamically call any Atom\* class method and inspect returned data
php atom.php call Filter\TypeCaster::supportedTypes
php atom.php call Modules\NameGenerator\Name::generate 16 usr_
```

Every command returns its result as the exit code (`0` = success), so scripts and CI can rely on it.

## Audit of the Application

`php atom.php audit` looks through the application and says what is wrong, where, and what to do. It only reads: files, settings and the database stay as they are, and values from `.env` are never shown.

| Area | What it looks for |
| --- | --- |
| `env` | Wrong, repeated and unused variables of `.env` |
| `config` | Files of `config/` that do not work or have unknown settings |
| `outdated` | Names from older versions of Atom, in settings and in the code of the application |
| `security` | Weak or missing keys, and debugging or open access left on in production |
| `modules` | Modules that are missing, have no entry, or need another module that is off |
| `server` | Version, extensions and settings of PHP, and libraries of Composer |
| `files` | Folders PHP cannot write to, and files that should not be public |
| `services` | The database, migrations that were not run (also of modules), and Redis |
| `views` | Mistakes in templates, and templates that hide a PHP view |
| `routes` | Routes that need no permission and are not marked as public; only with `--app` |

- `--area=env,security` checks only these areas, `--level=warning` hides information, `--json` is for scripts.
- `--app` starts `public/index.php` to read its routes, without answering any request.
- The exit code is 1 when there is an error, with `--strict` also when there is a warning, so it can stop a deployment.
- An own check is a class with `AuditCheckInterface`: `atom_module(Audit::class)->add(new MyCheck())`.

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
- Agents cannot run `env:*`, `salt:save`, `call`, `config:show`, `backup:restore`, `update:undo`, or key and token generation through `atom.terminal.run`.
- Keep `MCP_ALLOW_CLASS_INVOCATION=false`: running arbitrary PHP methods cannot be fully contained.

## Building with MCP Agents

An agent connected to the MCP server can look through the application and build parts of it.

| MCP tool | Purpose | Needs |
| --- | --- | --- |
| `atom.audit` | The same as `php atom.php audit` | - |
| `atom.guide` | This documentation by topics; `directives` lists what a template may use | - |
| `atom.view.list`, `atom.route.list` | Views, and routes with their permissions (routes only over HTTP) | - |
| `atom.quick.preview` | Fill a text with `{{key}}` and see the result | - |
| `atom.view.read` | Source of a view | build |
| `atom.view.write` | Runner template, layout or component | build, write |
| `atom.view.make` | Template from an example: form, table, list, details... | build, write |
| `atom.view.convert` | Runner template from a PHP view | build, write |
| `atom.code.make` | First version of a controller, model, migration or module | build, write |
| `atom.route.write` | File with routes in `app/route` | build, write |

```dotenv
MCP_ALLOW_BUILD=true           # build
MCP_ALLOW_WRITE_ACTIONS=true   # write
```

The prompt `atom.build` leads an agent through adding a page. What an agent creates stays within limits:

- **It never writes PHP code.** A template may show values, with conditions, loops, components, forms and safe functions; PHP blocks, classes and calls of other methods are refused. Other files are made by Atom from checked names.
- A route shows a view, redirects, or runs an existing action. An agent cannot make an action public, or give it another permission than its route already has.
- Migrations wait until a person runs them, and a module stays off until a person adds it to `config/modul.php`.
- `dryRun` shows the result without saving. An existing file changes only with `replace`, and its old text stays in `runtime/state/mcp-files`. Everything created is written to the log.
- Routes of agents work when `public/index.php` has `$app->router->files(dirname(__DIR__) . '/app/route');` before its own routes, so routes written by hand win.

## Updates Sent by MCP Agents

An agent can send a new version of the application, or only some of its files, as a `.zip` or `.rar` archive. The archive goes in parts
through the MCP server to `runtime/`, and after it is confirmed with a token its files are unpacked in the main folder of the application.

```bash
php atom.php updater:token-generate    # draws a long token; write the line in .env
```

```dotenv
UPDATER_PACKAGE_TOKEN=...      # at least 64 characters; empty means off
MCP_ALLOW_WRITE_ACTIONS=true   # the server itself needs MCP_SERVER_ON=true and MODULE_MCP_SERVER=true
```

| MCP tool | Purpose | Token |
| --- | --- | --- |
| `atom.update.history` | Whether updates are on, formats this server can unpack, latest updates | - |
| `atom.update.begin` | Give the name, size and SHA-256 of the archive | yes |
| `atom.update.chunk` | Send the next part in Base64; after a broken connection go on from `received` | - |
| `atom.update.install` | Unpack in the main folder; `dryRun` only shows what would change | yes |
| `atom.update.cancel` | Remove an archive that will not be installed | - |
| `atom.update.undo` | Put back the replaced files and remove the added ones | yes |

- The paths in the archive are those of the project (`app/...`, `config/...`). One outer folder with the whole project is skipped.
- `.env`, `.env.*` and `.htaccess` in every folder, and `.git`, `runtime` and `storage/private` are never replaced (only `.env.example`
  may be); add own ones in `config/updater.php` (`package.protected`). Change `.htaccess` by hand.
  Files missing in the archive are not deleted, and migrations are not run.
- An archive with links, paths leading outside, a password, a wrong checksum or a syntax error in a PHP file is refused as a whole. When one
  file cannot be written, all old files are put back.
- When the application does not start after an update, take it back in the terminal: `php atom.php update:packages`, then
  `php atom.php update:undo <update>`.
- **Log:** every update, refusal and wrong token is described in `runtime/log/updates.log` (with names of files) and in the log of the
  application. When a database is used and events are saved (`APP_ACTION_EVENT_SAVING`, module `VisitorStats`), also in the table
  `system_events` as `server_auto_deployment`; `databaseEvent` in the answer says `saved`, `off` or `failed`.
- RAR needs the program `bsdtar`: Windows has it built in, on Debian install `libarchive-tools`.
- OpenSwoole keeps the old code in memory, so restart it after an update.

## Changing Keys Between Applications

The module `KeyRotation` changes the keys with which applications of Atom sign and encrypt their connections (`ATPI_HMAC_SECRET`,
`EXCHANGE_SHARED_SECRET` and own ones from `KEY_ROTATION_KEYS`). A key that leaked, for example to an AI agent, stops working at the
next change. One application is the coordinator, the others are members. Set `MODULE_KEY_ROTATION=true` in all of them, then:

```bash
# 1. In every application. The command shows the public key of the application.
php atom.php keys:setup --name=main --coordinator     # in one of them
php atom.php keys:setup --name=shop --member          # in the others

# 2. Introduce the applications to each other
php atom.php keys:peer:add shop https://shop.example.com <public key of shop>      # in main
php atom.php keys:peer:add main https://example.com <public key of main>           # in shop

# 3. In the coordinator: change the keys, then do it every hour from cron
php atom.php keys:rotate
php atom.php keys:schedule --every=60
php atom.php keys:status
```

- The first change also makes the keys equal, so they do not have to be copied by hand.
- First everybody accepts the new keys, then everybody uses them, then every connection is tested, and only then the old keys stop
  working. No request is refused in the meantime and no server has to be restarted. When the test shows different keys, the old ones
  come back. When an application stops answering in the middle, both keys work until the change is finished by the next attempt.
- Messages are signed (Ed25519) and new keys are encrypted with keys made for one change only. The keys of the applications
  themselves are changed as well.
- The user of the web server and of cron must be allowed to write `.env` and its directory. `KEY_ROTATION_ALLOWED_IPS` in the members
  should contain the address of the coordinator. Every server of one application needs its own name and entry.
- Every change removes the cached configuration (`config:cache`), because it contains the old keys.
- Own keys: read the current one with `atom_module(KeyRotation::class)->ring()->value('SHOP_API_SECRET')` and accept every key from
  `->accepted('SHOP_API_SECRET')`.

What it does not do: it does not change passwords of the database, Redis or mail, and it does not help against somebody who can still
read `.env`. Somebody who has just stolen the whole `.env` can pretend to be the application until the next change.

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
| `{{t:cart.title}}`, `{{js:t:cart.title}}` | text in the language of the visitor, see [Translations](#translations) |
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

## Runner: Templates

A view named `<name>.runner.php` is a template with directives similar to Blade. It is used before `<name>.php`, and both kinds
can be mixed: a template may stand in a PHP layout and the other way round. Everything from
[Quick](#quick-placeholders-in-views-and-texts) works in templates too.

```html
{{-- resources/Views/shop/cart.runner.php, shown by renderView('shop/cart', [...]) or renderView('shop.cart', [...]) --}}
@extends('Layouts.shop')
@section('title', 'Cart')

@section('body')
    <h1>{{t:cart.title}}</h1>
    @forelse ($products as $product)
        <x-card :title="$product->name" class="{{ $loop->first ? 'first' : '' }}">
            {{product.name}} costs @money($product->price, 'PLN')
        </x-card>
    @empty
        <p>The cart is empty.</p>
    @endforelse

    <form method="post">@csrf <select name="status">@allowed('orders.status_id', $statusId)</select></form>
@endsection

@push('js')<script>const products = {{js: $products}};</script>@endpush
```

| Kind | In a template |
| --- | --- |
| Values | `{{ $user->name }}` or `{{ any(PHP) }}`, `{{user.name}}` (Quick key), `{!! $trustedHtml !!}`, `{{js: $value}}`, `{{url: $link}}` |
| Conditions | `@if @elseif @else @endif`, `@unless`, `@isset`, `@empty(...)`, `@switch @case @default`, `@auth`, `@guest`, `@can`, `@cannot`, `@canany`, `@env`, `@production`, `@once` |
| Loops | `@foreach`, `@forelse … @empty … @endforelse`, `@for`, `@while`, `@break($condition)`, `@continue($condition)`, and `$loop` with `index`, `iteration`, `first`, `last`, `even`, `odd`, `count`, `remaining`, `depth`, `parent` |
| Layouts | `@extends`, `@section … @endsection` or `@show`, `@parent`, `@yield('name', 'default')`, `@hasSection`, `@sectionMissing`, `@push`, `@pushOnce`, `@prepend`, `@stack`, `{{content}}` |
| Parts | `@include`, `@includeIf`, `@includeWhen`, `@includeUnless`, `@includeFirst`, `@each('row', $rows, 'row', 'empty')` |
| Forms | `@csrf`, `@field($model, 'email')`, `@error($model, 'email') {{ $message }} @enderror`, `@flash('saved') {{ $message }} @endflash`, `@allowed('users.status_id', $current)`, `@checked`, `@selected`, `@disabled`, `@readonly`, `@required`, `@class(['big', 'active' => $isActive])` |
| Texts | `@t('cart.title')`, `@number`, `@percent`, `@money`, `@date`, `@time`, `@dateTime`, `@ago` in the language of the visitor, `@json` |
| Other | `@head`, see below, `@php … @endphp`, `@use('App\Models\User')`, `@verbatim … @endverbatim`, `@dump`, `{{-- comment --}}`, `@@if` for the text `@if`, `@{{name}}` for a JavaScript template |

**Components** are templates in `resources/Views/Components/`. `<x-form.input>` or `<x-card>` shows
`Components/form/input.runner.php` or `Components/card.runner.php`:

```html
@props(['type' => 'info', 'title'])
<div @attributes(['class' => "card card-{$type}"])><h2>{{ $title }}</h2>{{ $slot }}</div>
```

`@props` names the values of the component; one without a default must be given. Other attributes go to `@attributes`, which joins
classes. `:name="$php"` passes a PHP value, and `<x-slot:footer>…</x-slot>` fills the variable `$footer`.

**Title and other tags of a page** go to `@head([...])` in the view, and `@head` alone prints them in the `<head>` of the layout,
together with the tags of the whole site (`APP_HEAD_*`):

```html
@extends('Layouts.shop')
@head([
    'title' => $product->name,
    'description' => t('product.about'),
    'image' => $product->photo,
])
```

It takes `title`, `description`, `keywords`, `author`, `robots`, `canonical`, `image` and `type`. An empty value is skipped, and a
value given in the layout is used when the page has none. Layouts written in PHP get them in `$this->title` and
`Atom::$app->headTag`.

**Own directives** are added before the first view, for example in `public/index.php`:

```php
runner()->directive('stars', static fn(int $count): string => str_repeat('★', $count));     // @stars(5), escaped for HTML
runner()->directive('badge', static fn(string $text) => runner()->html('<b>' . htmlspecialchars($text) . '</b>'));
runner()->if('premium', static fn(User $user): bool => $user->isPremium());                 // @premium($user) … @else … @endpremium
```

- `{{ }}` checks its place like Quick: in `<script>` and `onclick` write `{{js: $value}}`, at the start of `href` or `src` `{{url: $value}}`. A wrong place throws an exception that tells what to write.
- Text typed by visitors is never read as a template, also when it contains `{{…}}`, `@if` or `<x-card>`.
- Errors show the file and line of the template, not of the prepared file. `php atom.php view:check` prepares all views, so mistakes are found before deployment.
- Templates are prepared again when their file changes. A change inside a directive added by `runner()` works at once.
- A template `_error.runner.php` is the page shown after an error, the same as `_error.php`.
- `@method`, `@style` and components made of PHP classes do not exist. The router reads only the real HTTP method, and CSS built from values is not safe.

### Templates in the Terminal

```bash
# Create a template from an example; the view gets a title, and a layout when you name one
php atom.php view:make shop/cart --type=table --extends=shop --title="Your cart" --fields=name,price
php atom.php view:make shop --type=layout
php atom.php view:examples          # blank, page, layout, component, form, list, table, details, error, email
php atom.php view:examples form     # shows the example

# Show, set, or fill in the title and other tags of a page
php atom.php view:head shop/cart
php atom.php view:head shop/cart --title=t:cart.title --description="All your products" --robots=noindex
php atom.php view:head shop/cart --auto --remove=keywords

# Help while writing
php atom.php view:list              # all views with their layouts and titles
php atom.php view:show shop/cart    # its parts, and the values it needs from the controller
php atom.php view:directives loop   # what can be written in a template
php atom.php view:check             # mistakes, and layouts or components that do not exist
```

- In `--title` and `--description` write a text, `t:cart.title` for a translated text, or `'$product->name'` for a variable. Use single quotes in the shell, so that it does not read `$product` itself.
- `--auto` takes a missing title from the first `<h1>` and a missing description from the first paragraph with plain text.
- `view:make` never replaces a file without `--force`. It also stops when a plain PHP view has the same name, because the template would be shown instead of it.
- `view:convert shop/cart` makes a template of the plain view `cart.php`, and `view:convert --all` does it for all of them. Conditions, loops, printed values and `use` become directives; code without an equivalent stays as PHP. `--show` only prints the result.
- After `view:convert` the PHP file stays, but the template is shown instead of it. Compare the page, then delete the PHP file (or use `--remove` at once). Deleting the template brings the old view back.
- `view:convert` lists values printed without escaping. They become `{!! !!}`, because they may be HTML; `--escape` changes them to `{{ }}`.
- Own examples are files `resources/examples/<name>.runner.php`, used with `--type=<name>`. Write `%title%`, `%name%`, and `%field%` or `%label%` in a line that should be repeated for every field. A file named like a built-in example replaces it.

## Allowed Values

The table `allowed_values` keeps the values allowed in a column, such as roles, statuses and types of accounts. Use their
names in code instead of numbers. A misspelt name throws an exception that lists the correct ones:

```php
$status = allowed('users.status_id');
$status->id('active');                                    // the number
$status->is($user->statusId, 'active', 'pending_verification');
$status->label($user->statusId);                          // "Aktywne" or "Active", in the language of the visitor
$status->options($user->statusId);                        // for a <select>
$status->forScript();                                     // for JavaScript
```

- A model checks its columns by itself: the list `orders.status_id` is used for the column `status_id` of the table `orders`. Name another list in `allowedLists()`, and values for new records in `allowedDefaults()`: `['statusId' => 'active']`.
- Labels in other languages are in `resources/lang/<language>/allowed.php`. Without them the label from the table is used.
- After a change made straight in the database, other processes may use the old list for `DB_ALLOWED_VALUES_CACHE_SECONDS`.

The module `AllowedValueManager` changes the lists safely (`MODULE_ALLOWED_VALUE_MANAGER=true`, then
`php atom.php module:migrate AllowedValueManager`):

```bash
php atom.php allowed:show users.status_id
php atom.php allowed:add users.status_id on_leave --label="On leave" --order=50
php atom.php allowed:off users.status_id on_leave
```

In code use `$app->modul->get('AllowedValueManager')->admin()`, and over HTTP `/atpi/v1/values/...` after
`DB_ALLOWED_VALUES_API=true`. Every change needs the permission `values.edit` and is written in the history. Names used by the
framework cannot be deleted, and a value cannot be deleted while a row uses it; switch it off instead.

### Allowed Values in JavaScript

`resources/js/AtomAllowed.js` gives the same lists to a script. Put them in the page, or read them from the server:

```js
const allowed = new AtomAllowed({{js:lists}});                      // 'lists' => $app->allowedValues->forScript(['orders.status_id'])
const allowed = await AtomAllowed.load(['orders.status_id']);       // or from /_atom/allowed?lists=orders.status_id

const status = allowed.list('orders.status_id');
status.is(order.status_id, 'sent', 'delivered');
status.label(order.status_id);                                      // in the language of the visitor
status.fill(document.querySelector('#status'), order.status_id);    // options of a <select>
```

`load()` reads only lists named in `DB_ALLOWED_VALUES_SCRIPT_LISTS=orders.status_id,users.account_type_id`. **Anybody can read
them**, so do not name lists that should stay private. Without this setting the module `AllowedValueScript` opens no address.
The server must still check every value it receives; models do it by themselves.

## Permissions

Roles and their permissions are written in `config/permission.php`; the role of a person is in `users.role_id`:

```php
'permissions' => ['articles.edit' => 'Editing all articles', 'articles.delete' => 'Deleting articles'],
'roles' => [
    'guest' => ['allow' => []],
    'user' => ['inherits' => ['guest'], 'allow' => []],
    'editor' => ['allow' => ['articles.*'], 'deny' => ['articles.delete']],
],
```

Every signed-in person also has the role `user`, and a visitor who is not signed in has `guest`. The role `super_admin`
has no limits. When `permissions` is not empty, asking about a name that is not there throws an exception. Roles from
`config/permission.php`, from the module `PermissionManager` and from the list `users.role_id` in `allowed_values` have the
same names, so a role made in the application can also be the main role of a person.

People can get roles by themselves, from the status or the type of the account. A role that only refuses takes permissions away:

```php
'automaticRoles' => [
    'users.status_id' => ['pending_verification' => 'unverified'],     // 'unverified' => ['deny' => ['comments.*']]
    'users.account_type_id' => ['premium' => 'premium_member'],
],
```

```php
if (can('articles.edit')) { ... }                       // in code and in views
$app->permissions->authorize('articles.edit');          // stops with 403 and writes the reason in the log
$app->permissions->of($otherUser)->can('articles.edit');

$app->router->get('/articles', [ArticleController::class, 'index'], ['permission' => 'articles.edit']);
$app->router->group('/admin', $routes, ['permission' => 'admin.enter']);
$app->atpi->delete('/articles/{id}', $handler, permission: 'articles.delete');

#[RequirePermission('articles.edit')]                   // on a controller, its method or a function
public function edit(Request $request): string
```

A rule in code decides about one thing, for example that authors may edit their own articles. True allows, false
refuses and null leaves the decision to the roles. A refusal of a role still wins:

```php
$app->permissions->rule('articles.edit', static fn(?UserModel $user, mixed $article): ?bool
    => $user !== null && $article instanceof Article && $article->authorId === $user->id ? true : null);

can('articles.edit', $article);
```

A route asks without a thing, so check `can('articles.edit', $article)` in the action when a rule should let the author in.
JavaScript gets answers with `$app->permissions->current()->answers(['articles.edit'])`. They may only hide buttons; the
server must check every action itself.

OAuth tokens may do only what their scopes name (`articles.*`), and never more than their owner; the scope `*` means everything
the owner may do. `OAUTH_PERMISSIONS_FROM_SCOPES=false` turns this off.

### Typing the Password Again

Before a sensitive operation ask for the password once more. It counts for 15 minutes (`AUTH_PASSWORD_CONFIRMATION_SECONDS`),
and signing in with the password counts too:

```php
#[ConfirmPassword]                                        // or the option of a route: ['confirmPassword' => true]
public function deleteAccount(Request $request): string
```

Without it the visitor goes to your page from `AUTH_PASSWORD_CONFIRMATION_PAGE`, or gets the status 403; ATPI answers with the
code `PASSWORD_REQUIRED`. Your page calls `PasswordConfirmation::forApplication($app)->confirm($password)` and returns to
`backAddress()`. For a window in JavaScript set `AUTH_PASSWORD_CONFIRMATION_ROUTE=true` and send the field `password` to
`POST /_atom/confirm-password`.

### Finding Open Routes

`php atom.php route:review` lists routes that need no permission. Mark those that should be open with `['public' => true]` or
`#[PublicRoute]`; the command ends with code 1 while others remain, so it can stop a deployment. `--all` lists every route.
The mark only informs, it does not open a protected route.

### Module `PermissionManager`

It adds roles and rules kept in the database, for applications that change them while they work. It has no pages, so every
application makes its own. Turn it on with `MODULE_PERMISSION_MANAGER=true`, then:

```bash
php atom.php module:migrate PermissionManager
php atom.php permission:main-role boss@example.com super_admin   # the first person without limits
php atom.php permission:assign 15 moderator --in=forum:3 --for=7d
php atom.php permission:explain 15 posts.hide --in=forum:3
```

```php
$admin = $app->modul->get('PermissionManager')->admin();       // acts for the signed-in person
$admin->createRole('helpers', 'Helpers', inherits: ['user']);
$admin->allowRole('helpers', 'comments.*');
$admin->assignRole($userId, 'helpers', in: 'forum:3', until: strtotime('+7 days'), note: 'Holidays');
$admin->deny($userId, 'comments.delete');
can('comments.edit', in: 'forum:3');
```

Its parts (`roles`, `userRoles`, `userRules`, `scopes`, `temporary`, `history`, `api`, `approval`, `apiKeys`, `confirmPassword`) are switched separately with
`PERMISSION_MANAGER_*`. Every change is checked, whoever writes the page:

- It needs `permissions.users` (people) or `permissions.roles` (roles), also when given only in one place; `permissions.view` lets see them. Rules written in code do not count here.
- Nobody changes their own permissions or a role they have, nor a person or a role that may do more than they may.
- Nobody gives a permission they do not have, also by a role, by inheritance, by removing a refusal or for longer than they have it.
- A role without any rules can be given only by a person who has it, because its name may mean something in the code.
- A refused change changes nothing. Changes are written in the table `permission_history` and in the log.

**Preview.** See who gains and who loses what before saving; nothing is written:

```php
$effect = $admin->preview(static fn(PermissionAdmin $admin) => $admin->denyRole('helpers', 'comments.edit'));
$effect->toArray();
```

In the terminal add `--preview` to a command, over HTTP the parameter `preview=1`.

**A second person.** Giving the role `super_admin`, or anything named in `PERMISSION_APPROVAL_ROLES` and
`PERMISSION_APPROVAL_PERMISSIONS`, waits until another person who could make this change agrees. The method then returns a result with
`requestId`, and nothing changes yet. Use `$admin->requests()`, `previewRequest($id)`, `approve($id)` and `reject($id, 'Why')`, or
`permission:requests`, `permission:approve` and `permission:reject`. Requests expire after `PERMISSION_APPROVAL_HOURS`.
Changes made in the terminal do not wait.

**Keys for programs.** A key has a list of permissions and may do only what is on it and what its owner may do at that moment:

```php
$key = $app->modul->get('PermissionManager')->apiKeys()->create($userId, 'Shop', ['orders.view'], strtotime('+1 year'));
$key['key'];          // shown only once; the program sends it in the header X-API-Key
```

Making keys needs the permission `permissions.keys`, and everybody makes them only for themselves; the terminal can make them for
anybody. A key cannot change permissions or make other keys.

`PermissionActor::trusted('installer')` works without these limits, as the terminal does; never use it for something a visitor
asked for. With `PERMISSION_MANAGER_API=true` the same is available over HTTP:

| Address under `/atpi/v1/permissions` | Methods and fields |
| --- | --- |
| `/me?ask=articles.edit,users.edit&in=forum:3` | `GET`: own roles and answers |
| `/list`, `/roles`, `/history?user=&role=&limit=&offset=` | `GET` |
| `/roles`, `/roles/{role}` | `POST` with `name`, `label`, `description`, `inherits`; `PATCH`, `DELETE` |
| `/roles/{role}/rules` | `PUT` with `permission`, `effect` (`allow` or `deny`); `DELETE` with `permission` |
| `/roles/{role}/active` | `PUT` with `active` |
| `/requests`, `/requests/{id}/effect` | `GET`: changes waiting for a second person and what they would do |
| `/requests/{id}/approve`, `/requests/{id}/reject` | `POST`, the second one with `note` |
| `/keys`, `/keys/{id}` | `GET`, `POST` with `name`, `permissions`, `until`; `DELETE`: own keys |
| `/users/{id}/keys`, `/users/{id}/keys/{key}` | `GET`, `DELETE`: keys of another person |
| `/users/{id}?in=` | `GET`: everything given to a person and what follows from it |
| `/users/{id}/main-role` | `PUT` with `role` |
| `/users/{id}/roles` | `PUT` with `role`, `in`, `until` (Unix time), `note`; `DELETE` with `role`, `in` |
| `/users/{id}/rules` | `PUT` with `permission`, `effect`, `in`, `until`, `note`; `DELETE` with `permission`, `in` |

Changes need a password typed a moment ago (`PERMISSION_MANAGER_CONFIRM_PASSWORD`). A change that waits for a second person is
answered with the status 202 and `request_id`.

## Translations

Texts are in `resources/lang/<language>/<group>.php`, `.json` or [`.tlang`](#format-tlang). A name in braces is replaced with a value, and `count` also
chooses the form of the text by the rules of the language:

```php
// resources/lang/pl/cart.php
return [
    'title' => 'Koszyk',
    'items' => ['one' => '{count} rzecz', 'few' => '{count} rzeczy', 'many' => '{count} rzeczy', 'other' => '{count} rzeczy', '=0' => 'Koszyk jest pusty'],
];

t('cart.title');
t('cart.items', ['count' => 3]);
t('cart.title', locale: 'en');
$app->translator->using($user->language, static fn(): string => t('mail.hello', ['name' => $name]));
$app->translator->remember('en');       // language chosen by the visitor, kept in a cookie
```

- `t()` does not escape HTML. In views write `{{t:cart.title}}`, or escape the result yourself.
- The language comes from `?lang=en`, the cookie, `users.language` and the browser, in this order (`TRANSLATION_DETECT`). Only languages from `TRANSLATION_LOCALES` are accepted. `{{atom.language}}` gives it to a view, and `$request->getLocale()` to a route or a controller.
- A missing text is taken from `APP_FALLBACK_LOCALE` and written in the log. `TRANSLATION_MISSING=throw` throws an exception instead.
- `php atom.php translation:check` finds missing texts and forms; it ends with code 1, so it can stop a deployment.
- With `TRANSLATION_DATABASE=true` and `php atom.php module:migrate Translation` the application can change texts without touching files: `$app->translator->change('pl', 'cart.title', 'Twój koszyk')` and `reset()`. Check who may do it, for example with `can('translations.edit')`.

Messages of the framework, such as errors of forms and the pages 403 and 404, are in the same language. Change them in
`resources/lang/<language>/atom.php`; write only the texts that should be different.

### Format `.tlang`

Texts written as `key = text`, one under another or in one line with `||` between them:

```ini
# resources/lang/pl/cart.tlang
title = Koszyk
items.one = {count} rzecz || items.few = {count} rzeczy || items.many = {count} rzeczy || items.other = {count} rzeczy
items.=0 = Koszyk jest pusty
button.pay = Zapłać
```

- Levels and forms for numbers are written with dots, so `button.pay` in `cart.tlang` is `t('cart.button.pay')`.
- Only the first `=` separates, so a text may have more of them. Spaces around the key and the text do not count.
- A line beginning with `#` is a comment.
- In a text `\n` is a new line, `\t` a tab, `\s` a space at the beginning or at the end, and `\\` one `\`. Write `||` inside a text as `\|\|`.
- A wrong line or a key written twice throws an exception with the name of the file and the number of the line.
- An import keeps comments, the order and the way of writing. A new language gets files in the same format as the main one.

When a group has many files, `.php` is more important than `.json`, and `.json` than `.tlang`.

### More about Translations

**Numbers and dates** (they need the PHP extension `intl`):

```php
$format = $app->translator->format();       // or format('en')
$format->money('12345.50', 'PLN');          // 12 345,50 zł
$format->date($order->createdAt, 'long');   // 31 grudnia 2026
$format->ago($comment->addedAt);            // 3 godziny temu
$format->number(12.5); $format->percent(0.25); $format->time($date); $format->dateTime($date); $format->list(['a', 'b']);
```

Texts with a time are read as UTC, as in the database, and shown in `APP_TO_TIMEZONE` or `TRANSLATION_TIME_ZONE`.

**Content of the database**, such as names of products. The original stays in its table, and translations go to
`content_translations` (`php atom.php module:migrate Translation`):

```php
final class Product extends DbModel
{
    use HasTranslations;

    public static function translatedFields(): array
    {
        return ['name', 'description'];
    }
}

$product->saveTranslations('en', ['name' => 'Chair']);
$products = Product::withTranslations(Product::findAll());  // one query for the whole list
$product->translated('name');                               // the original when there is no translation
Product::deleteTranslations($product->id);                  // call it when you delete the product
```

`php atom.php translation:content products name,description en` lists rows without a translation, or with one older than its
original. Without a model use `$app->translator->contents()`.

**Languages in addresses.** With `TRANSLATION_DETECT=path,cookie,user,header` the address `/en/cart` opens the route `/cart` in
English; routes stay as they are. The main language has no prefix, so `/pl/cart` moves to `/cart`. Tags `hreflang` for
search engines are in `$app->headTag`; a layout that does not print it uses `$app->translator->headTags()`. Make links with `$app->translator->url('/cart')`, and a choice of languages with `alternates()`. In a subdirectory
set `TRANSLATION_PATH_BASE`.

**Files for a translator:**

```bash
php atom.php translation:export en texts-en.csv --missing    # .csv for a spreadsheet, .json or .tlang
php atom.php translation:import en texts-en.csv --preview    # shows changes and mistakes
php atom.php translation:import en texts-en.csv              # --to=database keeps the files unchanged
php atom.php translation:usage                               # texts nobody uses, and keys that do not exist
```

An import with a mistake, such as a wrong name in braces, changes nothing. `translation:usage` ends with code 1 when the code asks
for a text that does not exist. A key built while the program works (`t($key)`) cannot be found, so check before you delete an
"unused" text.

In JavaScript use `resources/js/AtomTranslate.js`:

```html
<script>
    const lang = new AtomTranslate({{js:texts}});          // 'texts' => $app->translator->forScript(['cart'])
    title.textContent = lang.t('cart.items', {count: 3});
    price.textContent = lang.money(12.5, 'PLN');           // also number, percent, date and ago
</script>
```

Or read them from the server with `await AtomTranslate.load('pl', ['cart'])`. Only groups listed in
`TRANSLATION_SCRIPT_GROUPS` are public there. In a subdirectory set `TRANSLATION_SCRIPT_PATH` and give the same address,
with `/` at the end, as the third argument.

## Testing & Code Quality

Temporary files created during test runs are stored in `runtime/temp/` and cleaned up automatically. Both `tests/Atom` and per-module `Atom/Modules/*/tests` suites run together during global test execution:

```bash
# Database tests always run on SQLite; to include MySQL and PostgreSQL, set ATOM_TEST_MYSQL_DSN
# and ATOM_TEST_PGSQL_DSN (see tests/Atom/Database/TestDatabases.php)
# Run PHPUnit tests (Core + App + Modules)
composer test

# Run PHPStan static analysis (level 10)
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

See [License.md](License.md) (Community License (FCL) 2.0). Atom is provided "as is", without any warranty, and you use it at your own
risk (section 10 of the license).

The library Tdom in `Atom/Modules/Dom/Tdom` has its [own license](Atom/Modules/Dom/Tdom/LICENSE). It is off by default. **Any use of
Tdom, such as `MODULE_DOM=true` in `.env`, automatically means that you accept its license and must follow it.** It allows free private, educational and non-commercial use;
commercial use needs written consent of the author and an agreed fee. Unmodified Tdom may be passed on as part of Atom, but not separately. If you do not accept it, leave `MODULE_DOM=false`.

## Authors

- [@Timonix](https://www.github.com/di-Timonix)
