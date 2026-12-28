<?php

declare(strict_types=1);

/**
 * ATPI (Atom API) subsystem configuration template (`Atom\Atpi\Atpi`)
 */

return [
    /**
     * Master switch enabling the ATPI subsystem across Atom.
     *
     * @var bool
     */
    'on' => (bool) env('ATPI_ON', true),

    /**
     * Base URL path prefix used when registering routes via `$app->atpi->...`.
     *
     * @var string
     */
    'prefix' => (string) env('ATPI_PREFIX', '/atpi'),

    /**
     * Default API version tag exposed in `meta.version` and `versionGroup()`.
     *
     * @var string
     */
    'version' => (string) env('ATPI_VERSION', 'v1'),

    /**
     * Default output format enforced for ATPI responses unless overridden by a specific route or controller.
     * Allowed values: 'json', 'xml', 'problem+json', 'ndjson', 'text', 'binary'.
     *
     * @var string
     */
    'defaultFormat' => (string) env('ATPI_DEFAULT_FORMAT', 'json'),

    /**
     * Root XML element name used when serializing `AtpiEnvelope` or structured arrays in `xml` mode.
     *
     * @var string
     */
    'xmlRootElement' => (string) env('ATPI_XML_ROOT', 'response'),

    /**
     * Strictly forbid HTML view rendering and non-conforming markup in `APP_ATOM_ROLE=atpi` mode
     * and on all ATPI routes (throws `ResponseFormatViolationException` on mismatch).
     *
     * @var bool
     */
    'strictFormat' => (bool) env('ATPI_STRICT_FORMAT', true),

    /**
     * Automatically activate strict ATPI mode for any request URL matching `prefix`
     * even when registered through standard `$app->router` methods without `atpi: true`.
     *
     * @var bool
     */
    'enforceOnPrefix' => (bool) env('ATPI_ENFORCE_ON_PREFIX', false),

    /**
     * Automatically skip HTML DOM, CSS/JS Shrink, WebManifest, JSON-LD Scheme, and `<head>` construction
     * during `Atom::__construct()` when the incoming request targets the ATPI `prefix`.
     *
     * @var bool
     */
    'skipUiOnPrefix' => (bool) env('ATPI_SKIP_UI_ON_PREFIX', true),

    /**
     * Standardized JSON envelope settings (`AtpiEnvelope`).
     *
     * @var array<string, mixed>
     */
    'envelope' => [
        /**
         * Automatically wrap raw array/DTO/Model return values from ATPI routes into `AtpiEnvelope`.
         *
         * @var bool
         */
        'wrapAutoData' => (bool) env('ATPI_WRAP_AUTO_DATA', true),

        /**
         * Include `meta` block (`request_id`, `version`, `timestamp`, `duration_ms`) in envelopes.
         *
         * @var bool
         */
        'includeMeta' => (bool) env('ATPI_INCLUDE_META', true),

        /**
         * Include correlation / UID `request_id` in envelope metadata and `X-Request-ID` header.
         *
         * @var bool
         */
        'includeRequestId' => (bool) env('ATPI_INCLUDE_REQUEST_ID', true),

        /**
         * Include sub-millisecond execution duration (`duration_ms`) in envelope metadata.
         *
         * @var bool
         */
        'includeDurationMs' => (bool) env('ATPI_INCLUDE_DURATION_MS', true),
    ],

    /**
     * Cross-Origin Resource Sharing (CORS) settings for ATPI and LiveData endpoints.
     *
     * @var array<string, mixed>
     */
    'cors' => [
        /**
         * Automatically emit CORS headers and answer `OPTIONS` preflight requests on ATPI routes.
         *
         * @var bool
         */
        'on' => (bool) env('ATPI_CORS_ON', true),

        /**
         * Another site whose pages may call the endpoints from a browser, e.g. `https://panel.example.com`.
         *
         * Empty: only pages of this site. `*` lets every site in, so use it only when all endpoints are public and none needs
         * a key or a token. Programs outside a browser do not depend on this setting.
         *
         * @var string
         */
        'allowOrigin' => (string) env('ATPI_CORS_ORIGIN', ''),

        /**
         * Allowed HTTP methods for CORS preflight.
         *
         * @var list<string>
         */
        'allowMethods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

        /**
         * Allowed HTTP request headers for CORS preflight.
         *
         * @var list<string>
         */
        'allowHeaders' => [
            'Content-Type',
            'Authorization',
            'X-API-Key',
            'X-Correlation-ID',
            'Idempotency-Key',
            'X-ATPI-Signature',
            'X-ATPI-Timestamp',
            'Last-Event-ID',
        ],

        /**
         * Browser preflight cache lifetime in seconds.
         *
         * @var int
         */
        'maxAgeSeconds' => (int) env('ATPI_CORS_MAX_AGE', 86400),

        /**
         * Allow credentials (`Access-Control-Allow-Credentials: true` when origin is not `*`).
         *
         * @var bool
         */
        'allowCredentials' => (bool) env('ATPI_CORS_CREDENTIALS', false),
    ],

    /**
     * Inter-service HMAC signature and API-key authentication settings.
     *
     * @var array<string, mixed>
     */
    'auth' => [
        /**
         * Header name inspected for static/service API keys.
         *
         * @var string
         */
        'apiKeyHeader' => (string) env('ATPI_API_KEY_HEADER', 'X-API-Key'),

        /**
         * Shared HMAC-SHA256 secret for signed inter-Atom `atpi` requests.
         *
         * @var string
         */
        'hmacSecret' => (string) env('ATPI_HMAC_SECRET', ''),

        /**
         * Header carrying hex HMAC-SHA256 payload signature.
         *
         * @var string
         */
        'signatureHeader' => (string) env('ATPI_SIGNATURE_HEADER', 'X-ATPI-Signature'),

        /**
         * Header carrying Unix epoch timestamp of signed request (anti-replay).
         *
         * @var string
         */
        'timestampHeader' => (string) env('ATPI_TIMESTAMP_HEADER', 'X-ATPI-Timestamp'),

        /**
         * Maximum allowed clock skew in seconds for signed ATPI requests.
         *
         * @var int
         */
        'maxSignatureSkewSeconds' => (int) env('ATPI_SIGNATURE_MAX_SKEW', 300),

        /**
         * Also accept signatures of applications that still use the older Atom core.
         *
         * The older signature does not cover the query string. Turn it off as soon as all applications are updated.
         *
         * @var bool
         */
        'acceptLegacySignature' => (bool) env('ATPI_ACCEPT_LEGACY_SIGNATURE', false),
    ],

    /**
     * Dedicated ATPI rate-limiting policy registered on `Atom::$app->rateLimiter`.
     *
     * @var array<string, mixed>
     */
    'rateLimit' => [
        /**
         * Enable dedicated `'atpi'` rate-limit bucket.
         *
         * @var bool
         */
        'on' => (bool) env('ATPI_RATE_LIMIT_ON', true),

        /**
         * Maximum ATPI requests allowed per client within `decaySeconds`.
         *
         * @var int
         */
        'maxAttempts' => (int) env('ATPI_RATE_LIMIT_MAX_ATTEMPTS', 300),

        /**
         * Time window in seconds for the `'atpi'` rate-limiter policy.
         *
         * @var int
         */
        'decaySeconds' => (int) env('ATPI_RATE_LIMIT_DECAY_SECONDS', 60),
    ],
];
