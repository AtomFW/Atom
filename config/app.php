<?php

declare(strict_types=1);

use Atom\Head\Enum\ColorScheme;

/**
 * Application configuration template
 */

return [
    /**
     * Name of the application.
     *
     * @var string
     */
    'name' => env('APP_NAME', 'Atom'), // Name of the application, defaults to 'Atom'

    /**
     * Environment of the application.
     *
     * Can be one of 'production', 'staging', 'development' or 'test'.
     *
     * @var string
     */
    'env' => env('APP_ENV', 'production'), // Environment of the application, defaults to 'production'

    /**
     * Debug mode of the application.
     *
     * When set to true, the application will display detailed error messages.
     *
     * @var bool
     */
    'debug' => (bool) env('APP_DEBUG', false), // Debug mode of the application, defaults to false

    /**
     * Read every other file of the `config/` folder, also in the terminal and in cron, without `Config::register()`.
     * Each of them must return an array.
     *
     * @var bool
     */
    'autoLoadConfig' => (bool) env('APP_CONFIG_AUTOLOAD', false),

    /**
     * Base URL of the application.
     *
     * This is the URL that will be used when generating links.
     *
     * @var string
     */
    'uri' => env('APP_URL', 'http://localhost'), // Base URL of the application, defaults to 'http://localhost'

    /**
     * Timezone of the application.
     *
     * This is the timezone that will be used by the application.
     *
     * @var string
     */
    'timezone' => 'UTC', // Timezone of the application, defaults to 'UTC'

    /**
     * The timezone to which the application should convert dates.
     *
     * This is the timezone that will be used when converting dates from the default timezone.
     *
     * @var string
     */
    'toTimezone' => env('APP_TO_TIMEZONE', 'Europe/Warsaw'),

    /**
     * The format that the application should use when converting dates to strings.
     *
     * This is the format that will be used when converting dates to strings.
     *
     * @var string
     */
    'datetimeFormat' => env('APP_DATETIME_FORMAT', 'd.m.Y H:i'),
    /**
     * The format that the application should use when converting dates to strings.
     *
     * This is the format that will be used when converting dates to strings.
     *
     * @var string
     */
    'dateFormat' => env('APP_DATE_FORMAT', 'd.m.Y'), // Format of the date, defaults to 'd.m.Y'
    /**
     * The format that the application should use when converting times to strings.
     *
     * This is the format that will be used when converting times to strings.
     *
     * @var string
     */
    'timeFormat' => env('APP_TIME_FORMAT', 'H:i'), // Format of the time, defaults to 'H:i'


    /**
     * The locale that the application should use.
     *
     * This is the locale that will be used by the application.
     *
     * @var string
     */
    'locale' => env('APP_LOCALE', 'pl'), // The locale that the application should use, defaults to 'pl'

    /**
     * The fallback locale of the application.
     *
     * This is the locale that will be used by the application when the requested locale is not available.
     *
     * @var string
     */
    'fallbackLocale' => env('APP_FALLBACK_LOCALE', 'en'), // The fallback locale of the application, defaults to 'en'

    /**
     * The locale that the Faker library should use.
     *
     * This is the locale that will be used by the Faker library.
     *
     * @var string
     */
    'fakerLocale' => env('APP_FAKER_LOCALE', 'pl_PL'), // The locale that the Faker library should use, defaults to 'pl_PL'

    /**
     * Whether pages opened over HTTP should be moved to HTTPS.
     *
     * Works only for the host given in `APP_URL`, when `APP_URL` starts with `https://`. Local addresses, forms
     * and ATPI calls are not redirected. When a proxy terminates HTTPS, add it to `APP_TRUSTED_PROXIES`.
     *
     * @var bool
     */
    'forceHttps' => env('APP_FORCE_HTTPS', true), // Whether the application should force the use of HTTPS, defaults to true

    /**
    * The role of the application.
    *
    * website      - full website serving HTML views, assets, and optional API/SSE routes
    * atpi         - pure API server returning structured data (JSON/NDJSON/Problem+JSON) with zero HTML view overhead
    * livedata     - real-time Server-Sent Events (`EventSource` / `text/event-stream`) server with zero HTML overhead
    * microservice - stateless DB-free microservice node
    * storage      - storage node serving files to other Atom applications
    * database     - data node serving structured queries to other Atom applications
    * core         - control-plane application managing child Atom nodes
    * node         - distributed worker/replica node
    *
    * supported: website, atpi, livedata, microservice
    *
    * @var string
    */
    'atomRole' => env('APP_ATOM_ROLE', 'website'),

    /**
     * Disable all database usage in Atom (`noDB` mode).
     *
     * When set to true (or when `stateless.microservice.on` is true), Atom operates in 100%
     * database-free stateless mode: no database connection is opened, SQL migrations are skipped,
     * and user/connection/system events are written to standard `T4LOG` files instead of DB tables.
     *
     * Defaults to false.
     *
     * @var bool
     */
    'noDB' => (bool) env('APP_NO_DB', false),

    /**
     * Constant UUID of this server, saved with migrations, tasks, events and entries in the log.
     *
     * Empty means that Atom draws it once and keeps it in `runtime/state/server.json`. Set it only where this file does not
     * survive, for example in a container without a volume; every server needs its own.
     *
     * @var string
     */
    'serverUuid' => (string) env('APP_SERVER_UUID', ''),

    /**
     * Whether to use get_browser() for browser detection.
     * If get_browser is disabled in php.ini return null
     *
     * This requires a properly configured browscap.ini file and the get_browser function to be available.
     *
     * @var bool
     */
    'browserDetector' => env('APP_BROWSER_DETECTOR', true),

    /**
     * Connection information settings.
     *
     * @var array
     */
    'connectionInformation' => [
        /**
         * Whether to enable connection information collection.
         *
         * When set to true, the application will collect information about the user's connection.
         *
         * Defaults to false.
         *
         * @var bool
         */
        'on' => env('APP_CONNECTION_INFORMATION', false),

        /**
         * Whether to attempt to load CrawlerDetect.
         *
         * When set to true, the application will attempt to load CrawlerDetect via Composer
         * and keep an instance in a static property (only once).
         *
         * Defaults to false.
         *
         * @var bool
         */
        'extension' => env('APP_CONNECTION_INFORMATION_EXTENSION', false),
    ],

    /**
     * Bot detection settings.
     *
     * @var array
     */
    'botDetection' => [
        /**
         * Whether to enable bot detection.
         *
         * When set to true, the application will use bot detection.
         *
         * Defaults to false.
         *
         * @var bool
         */
        'on' => env('APP_BOT_DETECTION', false),

        /**
         * Whether to attempt to load CrawlerDetect.
         *
         * When set to true, the application will attempt to load CrawlerDetect via Composer
         * and keep an instance in a static property (only once).
         *
         * Defaults to false.
         *
         * @var bool
         */
        'extension' => env('APP_BOT_DETECTION_EXTENSION', false),
    ],

    'shrink' => [
        /**
         * Whether to enable minified CSS/JS asset path resolution (`storage/assets`).
         *
         * When set to true, the application resolves CSS/JS paths to minified assets.
         *
         * Defaults to true.
         *
         * @var bool
         */
        'on' => (bool) env('APP_SHRINK', true),

        /**
         * Automatically scan and minify CSS and JS source files in the Atom kernel on startup.
         *
         * Disabled by default to avoid per-request filesystem scanning and CPU overhead;
         * enable explicitly only when automatic runtime minification is desired, or use `php atom.php minify`.
         *
         * Defaults to false.
         *
         * @var bool
         */
        'autoMinify' => (bool) env('APP_SHRINK_AUTO_MINIFY', false),
        /**
         * if true all js and css files will be merged into one file
         * more speed one file one transfer
         *
         * Defaults to false.
         *
         * @var bool
         */
        'singleFile' => env('APP_SHRINK_SINGLE_FILE', false),
        /**
         * if true scanner will auto map resources to minify
         *
         * Defaults to true.
         *
         * @var bool
         */
        'autoMapResources' => env('APP_SHRINK_AUTO_MAP_RESOURCES', true),
        /**
         * if true only root dir will be scanned
         *
         * Defaults to false.
         *
         * @var bool
         */
        'onlyRootDir' => env('APP_SHRINK_ONLY_ROOT_DIR', false),
        /**
         * Name of the root CSS directory.
         *
         * This is the name of the CSS directory that will be used as the root directory for minifying CSS files.
         *
         * Defaults to 'global'.
         *
         * @var string
         */
        'rootCssDirName' => env('APP_SHRINK_ROOT_CSS_DIR_NAME', 'global'),
        /**
         * Name of the root JS directory.
         *
         * This is the name of the JS directory that will be used as the root directory for minifying JS files.
         *
         * Defaults to 'global'.
         *
         * @var string
         */
        'rootJsDirName' => env('APP_SHRINK_ROOT_JS_DIR_NAME', 'global'),
        /**
         * Name of the single CSS file.
         *
         * This is the name of the single CSS file that will be generated by the scanner.
         *
         * Defaults to 'main'.
         *
         * @var string
         */
        'cssSingleFileName' => env('APP_SHRINK_CSS_SINGLE_FILE_NAME', 'main'),
        /**
         * Name of the single JS file.
         *
         * This is the name of the single JS file that will be generated by the scanner.
         *
         * Defaults to 'main'.
         *
         * @var string
         */
        'jsSingleFileName' => env('APP_SHRINK_JS_SINGLE_FILE_NAME', 'main'),
    ],

    'head' => [
        /**
         * Whether to enable head.
         *
         * When set to true, the application will use head.
         *
         * Defaults to true.
         *
         * @var bool
         */
        'on' => env('APP_HEAD', true),
        'autoGenerate' => env('APP_HEAD_AUTO_GENERATE', true), // only default template
        'autoGenerateTitle' => env('APP_HEAD_AUTO_GENERATE_TITLE', true),
        'autoGenerateDescription' => env('APP_HEAD_AUTO_GENERATE_DESCRIPTION', true),
        'autoGenerateCanonical' => env('APP_HEAD_AUTO_GENERATE_CANONICAL', true),
        'separator' => env('APP_HEAD_SEPARATOR', "|"),
        'robot' => env('APP_HEAD_ROBOT', "index, follow"),
        'description' => env('APP_HEAD_DESCRIPTION', "Atom WebSite"),
        'autoGenerateOG' => env('APP_HEAD_AUTO_GENERATE_OG', true),
        'autoGenerateApple' => env('APP_HEAD_AUTO_GENERATE_APPLE', false),
        'isDarkMode' => env('APP_HEAD_IS_DARK_MODE', true),
        'colorTheme' => env('APP_HEAD_COLOR_THEME', '#000000'),
        'colorScheme' => env('APP_HEAD_COLOR_SCHEME', ColorScheme::DARKLIGHT),
        'iconIco' => env('APP_HEAD_ICON_ICO', "img/favicon.ico"),
        'iconPng' => env('APP_HEAD_ICON_PNG', "img/favicon.png"),
        'iconWebp' => env('APP_HEAD_ICON_WEBP', "img/favicon.webp"),
        'iconSvg' => env('APP_HEAD_ICON_SVG', "svg/favicon.svg"),
        'iconWidth' => env('APP_HEAD_ICON_WIDTH', "480"),
        'iconHeight' => env('APP_HEAD_ICON_HEIGHT', "480"),
    ],

    'scheme' => [
        'on' => env('APP_SCHEME', true),
        'iconSvg' => env('APP_SCHEME_ICON_SVG', "svg/favicon.svg"),
        'automaticallyFreeMemory' => env('APP_SCHEME_AUTOMATICALLY_FREE_MEMORY', true),
    ],
    
    'webManifest' => [
        'on' => env('APP_WEB_MANIFEST', true),
        'iconSvg' => env('APP_WEB_MANIFEST_ICON_SVG', "svg/favicon.svg"),
        'colorTheme' => env('APP_WEB_MANIFEST_COLOR_THEME', '#000000'),
        'backgroundColor' => env('APP_WEB_MANIFEST_BACKGROUND_COLOR', env('APP_WEB_MANIFEST_COLOR_THEME', '#000000')),
        'autoSave' => env('APP_WEB_MANIFEST_AUTO_SAVE', true),
    ],

    'webPush' => [
        'mail' => env('APP_WEB_PUSH_EMAIL', "example@example.com"),
        'publicKey' => env('APP_WEB_PUSH_PUBLIC_KEY'),
        'privateKey' => env('APP_WEB_PUSH_PRIVATE_KEY'),
    ],

    'connectionSaving' => [
        'on' => env('APP_CONNECTION_SAVING', true),
    ],

    'actionEventSaving' => [
        'on' => env('APP_ACTION_EVENT_SAVING', true),
    ],

    /**
     * Automatic migration execution settings during Atom startup.
     *
     * Disabled by default. When enabled (and Atom is not in `noDB` or `microservice` mode),
     * pending migrations from `Atom/DataBase/migrations`, enabled modules, and `/migrations`
     * are executed automatically.
     *
     * @var array
     */
    'autoMigrate' => [
        /**
         * Master switch for automatic migrations on kernel boot.
         *
         * Defaults to false.
         *
         * @var bool
         */
        'on' => (bool) env('APP_AUTO_MIGRATE', false),

        /**
         * Automatically run Atom core migrations (`Atom/DataBase/migrations`).
         *
         * Defaults to true (when `autoMigrate.on` is enabled).
         *
         * @var bool
         */
        'core' => (bool) env('APP_AUTO_MIGRATE_CORE', true),

        /**
         * Automatically migrate enabled Atom module SQL files (`Atom/Modules/<Module>/migration`).
         *
         * Defaults to true (when `autoMigrate.on` is enabled).
         *
         * @var bool
         */
        'modules' => (bool) env('APP_AUTO_MIGRATE_MODULES', true),

        /**
         * Automatically migrate application SQL/PHP files (`/migrations`).
         *
         * Defaults to true (when `autoMigrate.on` is enabled).
         *
         * @var bool
         */
        'app' => (bool) env('APP_AUTO_MIGRATE_APP', true),
    ],

    /**
     * Runtime and temporary directory paths configuration.
     *
     * All temporary files, generated artifacts, working uploads, and caches
     * must stay strictly inside the runtime directory.
     *
     * @var array
     */
    'runtime' => [
        /**
         * Base path for all runtime artifacts and temporary data.
         *
         * @var string
         */
        'basePath' => env('RUNTIME_BASE_PATH', __DIR__ . '/../runtime'),

        /**
         * Temporary working files directory path.
         *
         * @var string
         */
        'tempPath' => env('RUNTIME_TEMP_PATH', __DIR__ . '/../runtime/temp'),

        /**
         * Temporary file uploads directory path before validation and moving to target storage.
         *
         * @var string
         */
        'tempUploadPath' => env('RUNTIME_TEMP_UPLOAD_PATH', __DIR__ . '/../runtime/tempUpload'),

        /**
         * Cached artifacts root directory path.
         *
         * @var string
         */
        'cachePath' => env('RUNTIME_CACHE_PATH', __DIR__ . '/../runtime/cache'),

        /**
         * Application logs directory path.
         *
         * @var string
         */
        'logPath' => env('RUNTIME_LOG_PATH', __DIR__ . '/../runtime/log'),

        /**
         * Generated documentation output directory path.
         *
         * @var string
         */
        'docsPath' => env('RUNTIME_DOCS_PATH', __DIR__ . '/../runtime/docs'),

        /**
         * Automatically clean expired temporary files.
         *
         * @var bool
         */
        'autoCleanTemp' => (bool) env('RUNTIME_AUTO_CLEAN_TEMP', true),

        /**
         * Maximum lifetime (TTL) in seconds for temporary files before cleanup.
         *
         * @var int
         */
        'tempTtlSeconds' => (int) env('RUNTIME_TEMP_TTL_SECONDS', 3600),
    ],

    /**
     * Security and HTTP hardening configuration.
     *
     * Safe defaults protecting against XSS, clickjacking, MIME sniffing,
     * oversized payloads, and brute-force abuse.
     *
     * @var array
     */
    'security' => [
        /**
         * Whether to automatically emit hardened HTTP security headers.
         *
         * @var bool
         */
        'on' => (bool) env('APP_SECURITY_HEADERS', true),

        /**
         * Strict-Transport-Security (HSTS) header, sent only over HTTPS and never for local addresses.
         *
         * Browsers remember it for the given time and refuse plain HTTP. Add `; includeSubDomains` only when every
         * subdomain works over HTTPS.
         *
         * @var string
         */
        'hsts' => env('APP_SECURITY_HSTS', 'max-age=31536000'),

        /**
         * X-Frame-Options header value ('DENY' or 'SAMEORIGIN').
         *
         * @var string
         */
        'frameOptions' => env('APP_SECURITY_FRAME_OPTIONS', 'SAMEORIGIN'),

        /**
         * X-Content-Type-Options header value.
         *
         * @var string
         */
        'contentTypeOptions' => env('APP_SECURITY_CONTENT_TYPE_OPTIONS', 'nosniff'),

        /**
         * Referrer-Policy header value.
         *
         * @var string
         */
        'referrerPolicy' => env('APP_SECURITY_REFERRER_POLICY', 'strict-origin-when-cross-origin'),

        /**
         * Permissions-Policy header value restricting sensitive browser APIs by default.
         *
         * @var string
         */
        'permissionsPolicy' => env('APP_SECURITY_PERMISSIONS_POLICY', 'camera=(), microphone=(), geolocation=()'),

        /**
         * Content-Security-Policy header: from where a page may load scripts, styles and other content, and where it may send data.
         *
         * Add here the hosts that your views use. `'unsafe-inline'` stays because the views have scripts and `onclick` in HTML;
         * remove it from `script-src` when yours do not. Whether other pages may show this one in a frame is decided by
         * `frameOptions`. An empty text sends no header.
         *
         * @var string
         */
        'csp' => env(
            'APP_SECURITY_CSP',
            "default-src 'self'; "
            . "script-src 'self' 'unsafe-inline' https://timonix.pl https://code.jquery.com https://cdnjs.cloudflare.com; "
            . "style-src 'self' 'unsafe-inline' https://timonix.pl; "
            . "font-src 'self' data: https://timonix.pl; "
            . "img-src 'self' data: blob: https:; "
            . "object-src 'none'; base-uri 'self'; form-action 'self'",
        ),

        /**
         * Content-Security-Policy-Report-Only header, to try a stricter policy: the browser blocks nothing and writes in its
         * console what it would block. Empty by default.
         *
         * @var string
         */
        'cspReportOnly' => env('APP_SECURITY_CSP_REPORT_ONLY', ''),

        /**
         * Other sites to which `redirect()` may send visitors, separated by commas, e.g. `pay.example.com,login.example.com:8443`.
         * Paths and the host of `APP_URL` are always allowed.
         *
         * @var string
         */
        'redirectHosts' => (string) env('APP_REDIRECT_HOSTS', ''),

        /**
         * Accept requests with an `Authorization: Bearer <token>` header.
         *
         * While it is false, such requests get 403. Signing in with OAuth tokens and Bearer keys of ATPI and of the MCP
         * server need true. The `X-API-Key` header and Basic credentials do not depend on this setting.
         *
         * @var bool
         */
        'allowBearer' => \filter_var(env('APP_SECURITY_ALLOW_BEARER', false), \FILTER_VALIDATE_BOOL),

        /**
         * CSRF protection settings for state-changing requests.
         *
         * @var array
         */
        'csrf' => [
            /**
             * Refuse POST, PUT, PATCH and DELETE requests sent by pages of other sites (CSRF).
             *
             * Requests of programs that use an allowed Bearer token, an API key or no session cookie are not affected.
             *
             * @var bool
             */
            'on' => (bool) env('APP_SECURITY_CSRF', true),

            /**
             * CSRF token lifetime in seconds.
             *
             * @var int
             */
            'ttlSeconds' => (int) env('APP_SECURITY_CSRF_TTL', 7200),

            /**
             * Other sites that may send forms to this application, separated by commas,
             * e.g. `https://panel.example.com`.
             *
             * @var string
             */
            'trustedOrigins' => (string) env('APP_SECURITY_CSRF_TRUSTED_ORIGINS', ''),

            /**
             * Paths that accept requests from any site, separated by commas; `*` matches any text.
             *
             * Needed for pages to which another site returns the visitor with a form, such as payments (3-D Secure)
             * or signing in with `response_mode=form_post`. Such a page must verify the data by itself.
             *
             * @var string
             */
            'except' => (string) env('APP_SECURITY_CSRF_EXCEPT', ''),
        ],

        /**
         * Global rate-limiting defaults (backed by external shared cache/Redis in microservices).
         *
         * @var array
         */
        'rateLimiter' => [
            /**
             * Enable early kernel request rate limiting.
             *
             * @var bool
             */
            'on' => (bool) env('APP_RATE_LIMITER', true),

            /**
             * Backing counter store ('redis' for multi-node clusters or 'memory' for local APCu/SysV/RAM).
             *
             * @var string
             */
            'driver' => (string) env('APP_RATE_LIMITER_DRIVER', 'memory'),

            /**
             * Maximum allowed requests within the window.
             *
             * @var int
             */
            'maxAttempts' => (int) env('APP_RATE_LIMITER_MAX_ATTEMPTS', 120),

            /**
             * Rate limiter time window in seconds.
             *
             * @var int
             */
            'decaySeconds' => (int) env('APP_RATE_LIMITER_DECAY_SECONDS', 60),

            /**
             * Comma-separated list of trusted/internal IPs exempt from rate limiting.
             *
             * @var string
             */
            'exemptIps' => (string) env('APP_RATE_LIMITER_EXEMPT_IPS', ''),

            /**
             * Enforce HTTP rate limiting even when invoked from PHP CLI SAPI (used in test harnesses).
             *
             * @var bool
             */
            'enforceInCli' => (bool) env('APP_RATE_LIMITER_ENFORCE_CLI', false),
        ],

        /**
         * Early-kernel IP, CIDR, client fingerprint, ISO country, ASN, and threat blocker (`Atom\Modules\AccessGuard`).
         *
         * Every rule below is directly controllable via `.env` variables without code changes.
         *
         * @var array<string, mixed>
         */
        'blocker' => [
            /**
             * Master switch enabling early-kernel traffic & connection blocking.
             *
             * @var bool
             */
            'on' => (bool) env('SECURITY_BLOCKER_ON', env('MODULE_ACCESS_GUARD', true)),

            /**
             * Backing dynamic ban cache driver (`'memory'` or `'redis'`).
             *
             * @var string
             */
            'driver' => (string) env('SECURITY_BLOCKER_DRIVER', 'memory'),

            /**
             * HTTP status code returned for blocked requests (defaults to `403`).
             *
             * @var int
             */
            'statusCode' => (int) env('SECURITY_BLOCKER_STATUS_CODE', 403),

            /**
             * Comma-separated allowlisted IPs or IPv4/IPv6 CIDR subnets bypassing all blocks.
             *
             * @var string
             */
            'allowedIps' => (string) env('SECURITY_ALLOWED_IPS', ''),

            /**
             * Comma-separated blocked IPs or IPv4/IPv6 CIDR subnets (`e.g. 192.0.2.0/24,2001:db8::/32`).
             *
             * @var string
             */
            'blockedIps' => (string) env('SECURITY_BLOCKED_IPS', ''),

            /**
             * Comma-separated blocked client/TLS/HTTP fingerprint hashes (`X-Client-Fingerprint` or computed 32-hex).
             *
             * @var string
             */
            'blockedFingerprints' => (string) env('SECURITY_BLOCKED_FINGERPRINTS', ''),

            /**
             * Secret HMAC salt used when computing stateless HTTP client fingerprints. Empty: every server draws its own and
             * keeps it in `runtime/state/salts.json`. Servers with common bans need the same value.
             *
             * @var string
             */
            'fingerprintSalt' => (string) env('SECURITY_FINGERPRINT_SALT', ''),

            /**
             * Comma-separated blocked ISO-3166-1 alpha-2 country codes (`e.g. KP,IR`).
             *
             * @var string
             */
            'blockedCountries' => (string) env('SECURITY_BLOCKED_COUNTRIES', ''),

            /**
             * Optional strict country allowlist (`e.g. PL,DE,CZ`). When non-empty, all other countries are blocked.
             *
             * The country is read from the web server (GeoIP) or from a proxy listed in `APP_TRUSTED_PROXIES`,
             * for example Cloudflare. Without either of them the country is unknown and every visitor is blocked.
             *
             * @var string
             */
            'allowedCountries' => (string) env('SECURITY_ALLOWED_COUNTRIES', ''),

            /**
             * Comma-separated blocked Autonomous System Numbers (`e.g. AS64496,AS64500`).
             *
             * @var string
             */
            'blockedAsns' => (string) env('SECURITY_BLOCKED_ASNS', ''),

            /**
             * Comma-separated case-insensitive User-Agent substrings to block (`e.g. sqlmap,nikto,masscan`).
             *
             * @var string
             */
            'blockedUserAgents' => (string) env('SECURITY_BLOCKED_USER_AGENTS', 'sqlmap,nikto,masscan,acunetix,nessus'),

            /**
             * Block requests carrying an empty `User-Agent` header.
             *
             * @var bool
             */
            'blockEmptyUserAgent' => (bool) env('SECURITY_BLOCK_EMPTY_UA', false),

            /**
             * Block Tor exit nodes (`CF-IPCountry: T1` or `X-Tor-Exit: 1`).
             *
             * @var bool
             */
            'blockTorExit' => (bool) env('SECURITY_BLOCK_TOR_EXIT', false),

            /**
             * Block anonymous proxy headers (`X-Anonymous-Proxy: 1`).
             *
             * @var bool
             */
            'blockAnonymousProxy' => (bool) env('SECURITY_BLOCK_ANONYMOUS_PROXY', false),

            /**
             * Comma-separated URL path prefixes blocked immediately (`/.env`, `/.git`, etc.).
             *
             * @var string
             */
            'blockedPaths' => (string) env('SECURITY_BLOCKED_PATHS', '/.env,/.git'),

            /**
             * Comma-separated HTTP methods rejected immediately (`TRACE,TRACK`).
             *
             * @var string
             */
            'blockedMethods' => (string) env('SECURITY_BLOCKED_METHODS', 'TRACE,TRACK'),

            /**
             * Also query SQL tables (`connections_banned` & `access_guard_rules`) with RAM caching when DB is active.
             *
             * @var bool
             */
            'checkDatabaseBans' => (bool) env('SECURITY_CHECK_DB_BANS', false),

            /**
             * RAM cache TTL in seconds for SQL ban lookups.
             *
             * @var int
             */
            'dbCacheTtlSeconds' => (int) env('SECURITY_DB_BANS_CACHE_TTL', 60),

            /**
             * Enforce blocking rules even when invoked in bare PHP CLI SAPI.
             *
             * @var bool
             */
            'enforceInCli' => (bool) env('SECURITY_BLOCKER_ENFORCE_CLI', false),
        ],

        /**
         * Trusted reverse proxies / load balancers (Nginx, Kubernetes ingress) as comma-separated IPs or CIDR ranges.
         *
         * `X-Forwarded-For` and `X-Forwarded-Proto` are believed only when the request comes from one of them.
         * Set it when a proxy terminates HTTPS in front of the application, e.g. `127.0.0.1,10.0.0.0/8`.
         *
         * @var string
         */
        'trustedProxies' => env('APP_TRUSTED_PROXIES', ''),

        /**
         * Maximum allowed HTTP request body size in bytes (defaults to 10 MB).
         *
         * @var int
         */
        'maxBodyBytes' => (int) env('APP_MAX_BODY_BYTES', 10485760),
    ],

    /**
     * Stateless worker, Swoole coroutine server, and microservice scaling configuration.
     *
     * Keeps long-running workers memory-safe and enforces strict inter-service timeouts.
     *
     * @var array
     */
    'stateless' => [
        /**
         * Enforce strict stateless mode (disables local per-instance state assumptions).
         *
         * @var bool
         */
        'on' => (bool) env('APP_STATELESS', true),

        /**
         * Runtime execution engine ('fpm', 'openswoole', 'swoole', 'frankenphp', 'cli').
         *
         * Set `APP_RUNTIME_ENGINE=openswoole` (or `OPENSWOOLE_ON=true`) to switch the Atom core
         * to OpenSwoole coroutine HTTP worker mode with post-response async offloading.
         *
         * @var string
         */
        'runtimeEngine' => env('APP_RUNTIME_ENGINE', 'fpm'),

        /**
         * Automatically start the OpenSwoole / Swoole HTTP server when `$app->run()` is invoked from CLI
         * while Swoole / OpenSwoole mode is enabled.
         *
         * @var bool
         */
        'autoStartServerInCli' => (bool) env('APP_AUTO_START_SERVER_CLI', false),

        /**
         * OpenSwoole HTTP & coroutine worker settings (simplified turnkey deployment for Atom core).
         *
         * @var array<string, mixed>
         */
        'openswoole' => [
            /**
             * Enable OpenSwoole server mode configuration.
             *
             * @var bool
             */
            'on' => (bool) env('OPENSWOOLE_ON', false),

            /**
             * Bind host for the OpenSwoole HTTP server.
             *
             * @var string
             */
            'host' => (string) env('OPENSWOOLE_HOST', env('SWOOLE_HOST', '0.0.0.0')),

            /**
             * Bind port for the OpenSwoole HTTP server.
             *
             * @var int
             */
            'port' => (int) env('OPENSWOOLE_PORT', env('SWOOLE_PORT', 9501)),

            /**
             * Certificate (with intermediate ones) and its private key, in the PEM format, when this server has to serve HTTPS
             * without a proxy. Empty: plain HTTP. The files are read at the start, so restart the server after renewing them.
             *
             * @var string
             */
            'sslCertFile' => (string) env('OPENSWOOLE_SSL_CERT_FILE', env('SWOOLE_SSL_CERT_FILE', '')),
            'sslKeyFile' => (string) env('OPENSWOOLE_SSL_KEY_FILE', env('SWOOLE_SSL_KEY_FILE', '')),

            /**
             * Number of worker processes (0 = auto-detect CPU cores).
             *
             * @var int
             */
            'workerNum' => (int) env('OPENSWOOLE_WORKER_NUM', env('SWOOLE_WORKER_NUM', 0)),

            /**
             * Maximum requests handled by a worker before graceful restart to prevent memory leaks.
             *
             * @var int
             */
            'maxRequest' => (int) env('OPENSWOOLE_MAX_REQUEST', env('SWOOLE_MAX_REQUEST', 10000)),

            /**
             * Graceful worker reload wait time in seconds.
             *
             * @var int
             */
            'maxWaitTime' => (int) env('OPENSWOOLE_MAX_WAIT_TIME', env('SWOOLE_MAX_WAIT_TIME', 30)),

            /**
             * Enable preemptive OpenSwoole coroutine hooks for non-blocking I/O.
             *
             * @var bool
             */
            'enableCoroutine' => (bool) env('OPENSWOOLE_ENABLE_COROUTINE', true),

            /**
             * Maximum concurrent coroutines per worker.
             *
             * @var int
             */
            'maxCoroutine' => (int) env('OPENSWOOLE_MAX_COROUTINE', 100000),

            /**
             * PID file stored strictly inside the runtime directory.
             *
             * @var string
             */
            'pidFile' => (string) env('OPENSWOOLE_PID_FILE', __DIR__ . '/../runtime/temp/openswoole.pid'),
        ],

        /**
         * Swoole / OpenSwoole HTTP & coroutine worker settings.
         *
         * @var array
         */
        'swoole' => [
            /**
             * Enable Swoole server mode configuration.
             *
             * @var bool
             */
            'on' => (bool) env('SWOOLE_ON', false),

            /**
             * Bind host for the Swoole HTTP server.
             *
             * @var string
             */
            'host' => env('SWOOLE_HOST', '0.0.0.0'),

            /**
             * Bind port for the Swoole HTTP server.
             *
             * @var int
             */
            'port' => (int) env('SWOOLE_PORT', 9501),

            /**
             * Certificate (with intermediate ones) and its private key, in the PEM format, when this server has to serve HTTPS
             * without a proxy. Empty: plain HTTP. The files are read at the start, so restart the server after renewing them.
             *
             * @var string
             */
            'sslCertFile' => (string) env('SWOOLE_SSL_CERT_FILE', ''),
            'sslKeyFile' => (string) env('SWOOLE_SSL_KEY_FILE', ''),

            /**
             * Number of worker processes (0 = auto-detect CPU cores).
             *
             * @var int
             */
            'workerNum' => (int) env('SWOOLE_WORKER_NUM', 0),

            /**
             * Maximum requests handled by a worker before graceful restart to prevent memory leaks.
             *
             * @var int
             */
            'maxRequest' => (int) env('SWOOLE_MAX_REQUEST', 10000),

            /**
             * Graceful worker reload wait time in seconds.
             *
             * @var int
             */
            'maxWaitTime' => (int) env('SWOOLE_MAX_WAIT_TIME', 30),

            /**
             * Enable preemptive Swoole coroutine hooks for non-blocking I/O.
             *
             * @var bool
             */
            'enableCoroutine' => (bool) env('SWOOLE_ENABLE_COROUTINE', true),

            /**
             * Maximum concurrent coroutines per worker.
             *
             * @var int
             */
            'maxCoroutine' => (int) env('SWOOLE_MAX_COROUTINE', 100000),

            /**
             * PID file stored strictly inside the runtime directory.
             *
             * @var string
             */
            'pidFile' => env('SWOOLE_PID_FILE', __DIR__ . '/../runtime/temp/swoole.pid'),
        ],

        /**
         * Microservice communication, health-check, and DB-free stateless mode settings.
         *
         * When `on` is true, Atom runs in dedicated stateless microservice mode: database usage
         * is completely disabled and connection/event/auth logs are routed to standard log files.
         *
         * @var array
         */
        'microservice' => [
            /**
             * Enable dedicated stateless microservice mode (disables all database connections and queries).
             *
             * Defaults to false.
             *
             * @var bool
             */
            'on' => (bool) env('APP_MICROSERVICE', false),

            /**
             * Logical service name in distributed tracing and service mesh.
             *
             * @var string
             */
            'serviceName' => env('SERVICE_NAME', env('APP_NAME', 'Atom')),

            /**
             * Unique node/instance identifier (stateless replica ID).
             *
             * @var string
             */
            'instanceId' => env('SERVICE_INSTANCE_ID', 'node-default'),

            /**
             * Default outbound HTTP/RPC request timeout in milliseconds.
             *
             * @var int
             */
            'requestTimeoutMs' => (int) env('SERVICE_REQUEST_TIMEOUT_MS', 3000),

            /**
             * Default outbound connection timeout in milliseconds.
             *
             * @var int
             */
            'connectTimeoutMs' => (int) env('SERVICE_CONNECT_TIMEOUT_MS', 1000),

            /**
             * Maximum automatic retries for idempotent inter-service calls.
             *
             * @var int
             */
            'maxRetries' => (int) env('SERVICE_MAX_RETRIES', 2),

            /**
             * Header name propagated across microservices for distributed correlation.
             *
             * @var string
             */
            'correlationHeader' => env('SERVICE_CORRELATION_HEADER', 'X-Correlation-ID'),
        ],
    ],

    /**
     * LiveData (`EventSource` / Server-Sent Events SSE) real-time streaming settings.
     *
     * @var array<string, mixed>
     */
    'liveData' => [
        /**
         * Enable LiveData SSE subsystem (`Atom\LiveData\LiveData`).
         *
         * @var bool
         */
        'on' => (bool) env('APP_LIVEDATA_ON', true),

        /**
         * Client `EventSource` reconnection delay hint (`retry:`) in milliseconds.
         *
         * @var int
         */
        'retryMs' => (int) env('APP_LIVEDATA_RETRY_MS', 3000),

        /**
         * Keep-alive `: heartbeat` interval in seconds during idle SSE streams.
         *
         * @var int
         */
        'heartbeatSeconds' => (int) env('APP_LIVEDATA_HEARTBEAT_SECONDS', 15),

        /**
         * Maximum duration of a single SSE stream cycle in seconds before graceful client auto-reconnect.
         *
         * @var int
         */
        'maxStreamSeconds' => (int) env('APP_LIVEDATA_MAX_STREAM_SECONDS', 25),

        /**
         * Bounded ring-buffer size per channel for `Last-Event-ID` catch-up replay (`O(1)` memory).
         *
         * @var int
         */
        'maxChannelBuffer' => (int) env('APP_LIVEDATA_MAX_CHANNEL_BUFFER', 128),

        /**
         * Channel replay buffer TTL in seconds.
         *
         * @var int
         */
        'channelTtlSeconds' => (int) env('APP_LIVEDATA_CHANNEL_TTL_SECONDS', 3600),
    ],

    /**
     * Quick feature switches mirrored for cluster & MCP server awareness at the app level.
     *
     * @var array<string, mixed>
     */
    'mcpServer' => [
        /**
         * Enable the built-in Model Context Protocol (MCP) server (`config/mcp.php`).
         *
         * @var bool
         */
        'on' => (bool) env('MCP_SERVER_ON', false),
    ],
];
