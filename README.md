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

## Key Features

- **Adaptive PHP RAM Cache (`Atom\Cache\MemoryCacheManager`)**: Unified cross-platform in-memory cache automatically selecting `apcu`, System V IPC shared memory (`sysvshm` + `sysvsem` + `sysvmsg`), or bounded PHP runtime memory with automatic `\Time\Duration` TTL self-purging, tags, lists/sets, locks, and queues.
- **Rich Auto-Mapping & Validation (`Atom\DataBase\AutoMapped` / `Atom\Filter\TypeCaster`)**: Out-of-the-box bidirectional mapping between Database, PHP 8.6 models, and HTTP forms (`email`, `slug`, `phone`, `mac`, `hex_color`, `semver`, `ip`/`ip_bin`/`ipv4_int`, `uri`/`url`, `csv`, `set`, `int_list`, `gzjson`, `money`/`cents`, `percent`, `timestamp`, `duration`, `point`, `uuid_bin`, `ulid_bin`, enums, and custom callback validators in `Atom\Model`).
- **Extensible Module System (`Atom\Modules\Modul`)**: Configuration-driven modules in `Atom/Modules/` (`config/modul.php`) with required-module verification, kernel `boot()` hooks, custom CLI commands, per-module `migration/` SQL/PHP `up` & `down` runners, and automatic discovery of per-module `tests/` suites.
- **Graphical Debug Error Inspector (`Atom\Modules\ErrorDebugger`)**: Interactive dark-mode error diagnostics active strictly when `APP_DEBUG=true`, displaying `-5` / `+5` source context lines, full file path + line + column/verse, complete causal & lifecycle event tree, and `#[\SensitiveParameter]`-redacted arguments.
- **Atom CLI Terminal (`Atom\Terminal\Terminal` / `atom.php`)**: Interactive REPL and command runner with Atom ASCII banner, TSR/ZTS status, ANSI colors, `ProgressBar`, tab-completion (`bash`/`zsh`/`pwsh`), automatic CSS/JS minification (`minify`), module migrations, and dynamic invocation of any `Atom\*` class (`call`).

- **Async Engine (`Atom\Async`)**: Swoole / OpenSwoole coroutines when available, otherwise native `\Fiber` + `\Io\Poll\Context` scheduling on FPM, CLI, FrankenPHP, and Windows, with runtime detection.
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
- `migrations/` — Core database migrations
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

# Automatically scan and minify CSS and JS assets with progress bar
php atom.php minify

# Manage modules and module SQL migrations (up & downgrade)
php atom.php module:list
php atom.php module:verify
php atom.php module:migrate
php atom.php module:downgrade ErrorDebugger --steps=1

# Check migration status, or roll back core migrations
php atom.php migrate:status
php atom.php migrate:down

# Start the Swoole / OpenSwoole HTTP worker and inspect the runtime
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

## Testing & Code Quality

Temporary files created during test runs are stored in `runtime/temp/` and cleaned up automatically. Both `tests/Atom` and per-module `Atom/Modules/*/tests` suites run together during global test execution:

```bash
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
