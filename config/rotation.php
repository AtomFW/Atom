<?php

declare(strict_types=1);

/**
 * Regular change of keys shared by applications of Atom (module `KeyRotation`)
 *
 * The name, the list of applications and the keys themselves are not here: the module always reads them from `.env`,
 * because it changes them there.
 */

return [
    /**
     * `coordinator` starts the change of keys, `member` receives new keys from it. There is one coordinator in a group.
     *
     * @var string
     */
    'role' => (string) env('KEY_ROTATION_ROLE', 'member'),

    /**
     * Variables of `.env` with keys that may be changed, separated by commas. Every application has its own list and never
     * accepts other names. Own variables must end with `_SECRET`, `_KEY` or `_TOKEN`.
     *
     * @var string
     */
    'keys' => (string) env('KEY_ROTATION_KEYS', 'ATPI_HMAC_SECRET,EXCHANGE_SHARED_SECRET'),

    /**
     * Minutes between changes made by cron; used by `php atom.php keys:schedule`.
     *
     * @var int
     */
    'intervalMinutes' => (int) env('KEY_ROTATION_INTERVAL_MINUTES', 60),

    /**
     * Seconds for which the previous keys are still accepted after the change, for requests already on their way.
     *
     * @var int
     */
    'overlapSeconds' => (int) env('KEY_ROTATION_OVERLAP_SECONDS', 10),

    /**
     * Address under which a member receives new keys, the same in all applications.
     *
     * @var string
     */
    'path' => (string) env('KEY_ROTATION_PATH', '/_atom/keys'),

    /**
     * IP addresses and CIDR ranges of the coordinator, separated by commas. Empty: any address, only signatures count.
     *
     * @var string
     */
    'allowedIps' => (string) env('KEY_ROTATION_ALLOWED_IPS', ''),

    /**
     * Seconds to wait for an answer of another application.
     *
     * @var int
     */
    'timeoutSeconds' => (int) env('KEY_ROTATION_TIMEOUT_SECONDS', 10),

    /**
     * Whether certificates of other applications are checked. Messages are signed and new keys encrypted anyway, so it may be
     * switched off for a self-signed certificate.
     *
     * @var bool
     */
    'verifyTls' => (bool) env('KEY_ROTATION_VERIFY_TLS', true),

    /**
     * Whether the variables written by the module are already set. Their values are never copied to the configuration.
     *
     * @var array<string, bool>
     */
    'isSet' => [
        'name' => (string) env('KEY_ROTATION_NAME', '') !== '',
        'privateKey' => (string) env('KEY_ROTATION_PRIVATE_KEY', '') !== '',
        'privateKeyAlt' => (string) env('KEY_ROTATION_PRIVATE_KEY_ALT', '') !== '',
        'peers' => (string) env('KEY_ROTATION_PEERS', '') !== '',
        'state' => (string) env('KEY_ROTATION_STATE', '') !== '',
        'atpiAlt' => (string) env('ATPI_HMAC_SECRET_ALT', '') !== '',
        'exchangeAlt' => (string) env('EXCHANGE_SHARED_SECRET_ALT', '') !== '',
    ],
];
