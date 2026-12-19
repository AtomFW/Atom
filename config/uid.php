<?php

declare(strict_types=1);

use Atom\Uuid\Enum\UuidNamespace;
use Atom\Uuid\NanoId;
use Atom\Uuid\SnowflakeId;

/**
 * Unique identifier (UUID / ULID / TypeID / NanoID / KSUID / Snowflake) configuration template (`Atom\Uuid\UidFactory`)
 */

return [
    /**
     * Master switch for the native Atom identifier subsystem (`Atom::$app->uid`, `atom_uid()`).
     *
     * Defaults to true.
     *
     * @var bool
     */
    'on' => (bool) env('UID_ON', true),

    /**
     * Default identifier driver used by `UidFactory::generate()`.
     *
     * - 'uuid7'     : RFC 9562 UUIDv7 (recommended primary key, K-sortable, index friendly)
     * - 'uuid4'     : RFC 9562 UUIDv4 (pure CSPRNG)
     * - 'uuid1'     : RFC 9562 UUIDv1 (legacy Gregorian, random multicast node)
     * - 'uuid6'     : RFC 9562 UUIDv6 (K-sortable Gregorian)
     * - 'uuid8'     : RFC 9562 UUIDv8 sharded (48-bit ms + 26-bit shard/tenant + 48-bit random)
     * - 'ulid'      : ULID (26-char Crockford Base32, K-sortable)
     * - 'typeid'    : TypeID (`prefix_` + UUIDv7 in lowercase Base32)
     * - 'nanoid'    : NanoID (compact URL-safe random token)
     * - 'ksuid'     : KSUID (27-char Base62, 160-bit, second precision)
     * - 'snowflake' : 63-bit Snowflake (41-bit ms + 10-bit node + 12-bit sequence)
     *
     * Defaults to 'uuid7'.
     *
     * @var string
     */
    'default' => (string) env('UID_DRIVER', 'uuid7'),

    /**
     * Driver-specific options resolved by `Atom\Config\Config::get('uid')` into the `driver` key.
     *
     * @var array<string, array<string, mixed>>
     */
    'choices' => [
        /**
         * RFC 9562 UUIDv7 — strictly monotonic per worker when `monotonic` is true.
         *
         * @var array<string, mixed>
         */
        'uuid7' => [
            'driver' => 'uuid7',
            'monotonic' => (bool) env('UID_MONOTONIC', true),
        ],

        /**
         * RFC 9562 UUIDv4 — 122 bits of CSPRNG entropy.
         *
         * @var array<string, mixed>
         */
        'uuid4' => [
            'driver' => 'uuid4',
        ],

        /**
         * RFC 9562 UUIDv1 — legacy compatibility only (privacy-safe random node).
         *
         * @var array<string, mixed>
         */
        'uuid1' => [
            'driver' => 'uuid1',
        ],

        /**
         * RFC 9562 UUIDv6 — K-sortable reordered Gregorian timestamp.
         *
         * @var array<string, mixed>
         */
        'uuid6' => [
            'driver' => 'uuid6',
        ],

        /**
         * RFC 9562 UUIDv8 — sharded / multi-tenant K-sortable layout (`v8.shardId`).
         *
         * @var array<string, mixed>
         */
        'uuid8' => [
            'driver' => 'uuid8',
        ],

        /**
         * ULID — strictly monotonic per worker when `monotonic` is true.
         *
         * @var array<string, mixed>
         */
        'ulid' => [
            'driver' => 'ulid',
            'monotonic' => (bool) env('UID_MONOTONIC', true),
        ],

        /**
         * TypeID — prefixed UUIDv7 (`typeId.defaultPrefix`).
         *
         * @var array<string, mixed>
         */
        'typeid' => [
            'driver' => 'typeid',
            'monotonic' => (bool) env('UID_MONOTONIC', true),
        ],

        /**
         * NanoID — compact random token (`nanoId.size`, `nanoId.alphabet`).
         *
         * @var array<string, mixed>
         */
        'nanoid' => [
            'driver' => 'nanoid',
        ],

        /**
         * KSUID — Segment-compatible 160-bit K-sortable identifier.
         *
         * @var array<string, mixed>
         */
        'ksuid' => [
            'driver' => 'ksuid',
        ],

        /**
         * Snowflake — 63-bit integer IDs (`snowflake.*`), BIGINT friendly.
         *
         * @var array<string, mixed>
         */
        'snowflake' => [
            'driver' => 'snowflake',
        ],
    ],

    /**
     * Default namespace for deterministic name-based UUIDs (`UidFactory::v5()`, `UidFactory::v8Sha256()`).
     *
     * One of the RFC 9562 namespaces (DNS, URL, OID, X500) or any custom canonical UUID string.
     *
     * Defaults to the RFC 9562 URL namespace.
     *
     * @var string
     */
    'namespace' => (string) env('UID_NAMESPACE', UuidNamespace::Url->value),

    /**
     * TypeID settings.
     *
     * @var array<string, mixed>
     */
    'typeId' => [
        /**
         * Default TypeID prefix (empty or 1..63 lowercase letters with single underscores).
         *
         * Defaults to ''.
         *
         * @var string
         */
        'defaultPrefix' => (string) env('UID_TYPEID_PREFIX', ''),
    ],

    /**
     * NanoID settings.
     *
     * @var array<string, mixed>
     */
    'nanoId' => [
        /**
         * Token length (21 chars of the URL-safe alphabet ~= 126 bits of entropy).
         *
         * Defaults to 21.
         *
         * @var int
         */
        'size' => (int) env('UID_NANOID_SIZE', NanoId::DEFAULT_SIZE),

        /**
         * Alphabet used for NanoID generation (2..256 unique ASCII characters).
         *
         * Defaults to the URL-safe 64-character alphabet.
         *
         * @var string
         */
        'alphabet' => NanoId::ALPHABET_URL_SAFE,
    ],

    /**
     * Snowflake settings (each worker / node MUST use a unique `datacenterId` + `workerId` pair).
     *
     * @var array<string, mixed>
     */
    'snowflake' => [
        /**
         * Custom epoch in Unix milliseconds (default `2024-01-01T00:00:00Z`). Never change after IDs were issued.
         *
         * @var int
         */
        'epochMs' => (int) env('UID_SNOWFLAKE_EPOCH_MS', SnowflakeId::DEFAULT_EPOCH_MS),

        /**
         * Datacenter identifier (`0..31`).
         *
         * @var int
         */
        'datacenterId' => (int) env('UID_SNOWFLAKE_DATACENTER_ID', 0),

        /**
         * Worker identifier (`0..31`).
         *
         * @var int
         */
        'workerId' => (int) env('UID_SNOWFLAKE_WORKER_ID', 0),

        /**
         * Maximum tolerated backwards wall-clock jump in milliseconds before `ClockDriftException` is thrown.
         *
         * Defaults to 10.
         *
         * @var int
         */
        'maxClockDriftMs' => (int) env('UID_SNOWFLAKE_MAX_CLOCK_DRIFT_MS', 10),
    ],

    /**
     * RFC 9562 UUIDv8 settings.
     *
     * @var array<string, mixed>
     */
    'v8' => [
        /**
         * Default 26-bit shard / tenant identifier for `uuid8` (`0..67108863`).
         *
         * Defaults to 0.
         *
         * @var int
         */
        'shardId' => (int) env('UID_V8_SHARD_ID', 0),

        /**
         * Secret key for keyed, unforgeable HMAC-SHA256 UUIDv8 (`UidFactory::v8Hmac()`). Keep empty to disable.
         *
         * @var string
         */
        'hmacSecret' => (string) env('UID_HMAC_SECRET', ''),
    ],

    /**
     * Database storage settings.
     *
     * @var array<string, mixed>
     */
    'database' => [
        /**
         * Store UUIDs as `BINARY(16)` with MySQL `UUID_TO_BIN(uuid, 1)` time-swapped layout (`uuid_swap` cast type).
         *
         * Defaults to true.
         *
         * @var bool
         */
        'mysqlSwapTime' => (bool) env('UID_MYSQL_SWAP_TIME', true),
    ],
];
