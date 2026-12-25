<?php

declare(strict_types=1);

/**
 * Asynchronous HTTP client and webhook receiver configuration template (`Atom\HttpClient\HttpClient`)
 */

return [
    /**
     * `User-Agent` header sent to other sites (empty = none).
     *
     * @var string
     */
    'userAgent' => (string) env('HTTPCLIENT_USER_AGENT', 'Atom'),

    /**
     * Preferred protocol version.
     *
     * - 'auto' : HTTP/2 when the server supports it, otherwise HTTP/1.1
     * - '1.1'  : HTTP/1.1 only
     * - '2'    : same as 'auto'
     * - '3'    : HTTP/3 (falls back to 'auto' when the installed cURL has no HTTP/3)
     *
     * @var string
     */
    'version' => (string) env('HTTPCLIENT_VERSION', 'auto'),

    /**
     * Largest number of redirects followed (`0` = return the 3xx response).
     *
     * @var int
     */
    'maxRedirects' => (int) env('HTTPCLIENT_MAX_REDIRECTS', 5),

    /**
     * Largest decompressed response kept in memory, in bytes (`0` = unlimited). Downloads to files are not limited.
     *
     * @var int
     */
    'maxResponseBytes' => (int) env('HTTPCLIENT_MAX_RESPONSE_BYTES', 67108864),

    /**
     * Connection limits and reuse.
     *
     * @var array<string, mixed>
     */
    'connections' => [
        /**
         * Requests in progress at the same time in one PHP process. Further ones wait for their turn.
         *
         * @var int
         */
        'maxConcurrent' => (int) env('HTTPCLIENT_MAX_CONCURRENT', 256),

        /**
         * Requests in progress at the same time to one site.
         *
         * @var int
         */
        'maxPerHost' => (int) env('HTTPCLIENT_MAX_PER_HOST', 64),

        /**
         * Open connections kept for reuse.
         *
         * @var int
         */
        'maxIdle' => (int) env('HTTPCLIENT_MAX_IDLE', 128),

        /**
         * Keep connections, TLS sessions, and DNS answers between requests served by the same PHP worker.
         *
         * - 'auto' : on in PHP-FPM and other web servers, off in CLI and Swoole (the process keeps them anyway)
         * - true / false
         *
         * @var string|bool
         */
        'persistent' => env('HTTPCLIENT_PERSISTENT', 'auto'),
    ],

    /**
     * Time limits in seconds (`0` = unlimited).
     *
     * @var array<string, float>
     */
    'timeouts' => [
        /**
         * Establishing a connection.
         *
         * @var float
         */
        'connect' => (float) env('HTTPCLIENT_CONNECT_TIMEOUT', 5),

        /**
         * One whole attempt including redirects.
         *
         * @var float
         */
        'total' => (float) env('HTTPCLIENT_TIMEOUT', 30),

        /**
         * Silence of a streamed response or a file download.
         *
         * @var float
         */
        'idle' => (float) env('HTTPCLIENT_IDLE_TIMEOUT', 60),
    ],

    /**
     * Automatic repetition of failed requests. POST and PATCH are repeated only when it is safe.
     *
     * @var array<string, mixed>
     */
    'retry' => [
        /**
         * Additional attempts (`0` = off; a single client can change it with `retry()`).
         *
         * @var int
         */
        'times' => (int) env('HTTPCLIENT_RETRY_TIMES', 0),

        /**
         * Seconds before the first repetition, doubled each time.
         *
         * @var float
         */
        'baseDelay' => (float) env('HTTPCLIENT_RETRY_BASE_DELAY', 0.1),

        /**
         * Longest pause in seconds. A server asking for more (`Retry-After`) gets no repetition.
         *
         * @var float
         */
        'maxDelay' => (float) env('HTTPCLIENT_RETRY_MAX_DELAY', 10),
    ],

    /**
     * Outgoing proxy server.
     *
     * @var array<string, string>
     */
    'proxy' => [
        /**
         * Proxy address, for example `http://proxy.example:3128` (empty = direct connections).
         *
         * @var string
         */
        'url' => (string) env('HTTPCLIENT_PROXY', ''),

        /**
         * Comma-separated hosts reached directly.
         *
         * @var string
         */
        'except' => (string) env('HTTPCLIENT_PROXY_EXCEPT', ''),
    ],

    /**
     * Protection of outgoing connections. TLS certificates are always verified.
     *
     * @var array<string, mixed>
     */
    'security' => [
        /**
         * Block connections to loopback, private, and link-local addresses, so that an address supplied by a user
         * cannot reach internal services (SSRF).
         *
         * @var bool
         */
        'blockPrivateNetworks' => (bool) env('HTTPCLIENT_BLOCK_PRIVATE_NETWORKS', true),

        /**
         * Comma-separated trusted internal hosts: names, `*.suffix` patterns, IP addresses, or CIDR ranges.
         *
         * @var string
         */
        'allowedPrivateHosts' => (string) env('HTTPCLIENT_ALLOWED_PRIVATE_HOSTS', ''),

        /**
         * CA bundle in PEM format (empty = the one configured in PHP or cURL).
         *
         * @var string
         */
        'caFile' => (string) env('HTTPCLIENT_CA_FILE', ''),
    ],

    /**
     * Sites which send webhooks to this application: `$app->http->webhooks('<name>')`.
     *
     * @var array<string, array<string, mixed>>
     */
    'webhooks' => [
        /**
         * - `scheme`    : 'standard' (Standard Webhooks, also other Atom sites), 'github', 'stripe', or 'hmac'
         * - `secret`    : shared secret, or a list of them while it is being changed
         * - `tolerance` : largest age of a message in seconds
         * - `header`    : signature header, only for 'hmac'
         *
         * @var array<string, mixed>
         */
        'default' => [
            'scheme' => (string) env('WEBHOOK_SCHEME', 'standard'),
            'secret' => (string) env('WEBHOOK_SECRET', ''),
            'tolerance' => (int) env('WEBHOOK_TOLERANCE', 300),
            'header' => (string) env('WEBHOOK_HEADER', 'X-Signature'),
        ],
    ],
];
