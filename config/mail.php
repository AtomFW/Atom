<?php

declare(strict_types=1);

use Uri\Rfc3986\Uri;

/**
 * Mail subsystem configuration template
 */

return [
    /**
     * Default mail transport driver.
     *
     * Allowed values: `'log'`, `'smtp'`, `'local'`, `'native'`, `'symfony'`.
     * Default: `'log'`.
     *
     * @var string
     */
    'default' => (string) env('MAIL_DRIVER', 'log'),

    /**
     * Available mail transport drivers resolved automatically by `Atom\Config\Config::get('mail')`.
     *
     * @var array<string, array<string, mixed>>
     */
    'choices' => [
        /**
         * Audit/development file & PSR-3 log mail driver (never opens network sockets).
         *
         * @var array<string, mixed>
         */
        'log' => [
            /**
             * Driver identifier.
             *
             * @var string
             */
            'driver' => 'log',

            /**
             * Sanitized mail audit log file path (strictly inside `runtime/log/`).
             *
             * @var string
             */
            'path' => (string) env(
                'MAIL_LOG_PATH',
                \dirname(__DIR__) . \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'log' . \DIRECTORY_SEPARATOR . 'mail.log',
            ),

            /**
             * Message character encoding.
             *
             * @var string
             */
            'charset' => (string) env('MAIL_CHARSET', 'UTF-8'),
        ],

        /**
         * Remote SMTP transport driver (STARTTLS / implicit TLS with strict peer verification by default).
         *
         * @var array<string, mixed>
         */
        'smtp' => [
            /**
             * Driver identifier.
             *
             * @var string
             */
            'driver' => 'smtp',

            /**
             * Encryption scheme (`'tls'` for STARTTLS, `'ssl'`/`'smtps'` for implicit TLS, `'none'` for plain).
             *
             * @var string
             */
            'scheme' => (string) env('MAIL_SCHEME', 'tls'),

            /**
             * Optional RFC 3986 SMTP URL (`smtp://host:587` or `smtps://host:465`).
             *
             * @var string
             */
            'url' => (string) env('MAIL_URL', 'smtp://127.0.0.1:587'),

            /**
             * SMTP server hostname or IP address.
             *
             * @var string
             */
            'host' => (string) env('MAIL_HOST', '127.0.0.1'),

            /**
             * SMTP server port (`587` recommended for STARTTLS submission, `465` for implicit TLS).
             *
             * @var int
             */
            'port' => (int) env('MAIL_PORT', 587),

            /**
             * Optional SMTP authentication username.
             *
             * @var string|null
             */
            'username' => env('MAIL_USERNAME'),

            /**
             * Optional SMTP authentication password.
             *
             * @var string|null
             */
            'password' => env('MAIL_PASSWORD'),

            /**
             * Enables SMTP authentication (`AUTH`).
             *
             * @var bool
             */
            'smtpAuth' => (bool) env('MAIL_SMTP_AUTH', false),

            /**
             * Enforces TLS peer & hostname certificate verification (`true` in production).
             *
             * @var bool
             */
            'verifyPeer' => (bool) env('MAIL_VERIFY_PEER', true),

            /**
             * Keeps SMTP TCP socket open across single sends (`false` recommended for Swoole workers).
             *
             * @var bool
             */
            'keepalive' => (bool) env('MAIL_KEEPALIVE', false),

            /**
             * Message character encoding.
             *
             * @var string
             */
            'charset' => (string) env('MAIL_CHARSET', 'UTF-8'),

            /**
             * Socket connection & command timeout in seconds.
             *
             * @var int
             */
            'timeout' => (int) env('MAIL_TIMEOUT', 10),

            /**
             * Local domain sent during SMTP `EHLO`/`HELO` handshake and used in `Message-ID`.
             *
             * @var string
             */
            'localDomain' => (string) env(
                'MAIL_EHLO_DOMAIN',
                (new Uri((string) env('APP_URL', 'https://localhost')))->getHost() ?? 'localhost',
            ),
        ],

        /**
         * Local MTA (`sendmail`) transport driver.
         *
         * @var array<string, mixed>
         */
        'local' => [
            /**
             * Driver identifier.
             *
             * @var string
             */
            'driver' => 'local',

            /**
             * Message character encoding.
             *
             * @var string
             */
            'charset' => (string) env('MAIL_CHARSET', 'UTF-8'),
        ],

        /**
         * Native PHP `mail()` transport driver.
         *
         * @var array<string, mixed>
         */
        'native' => [
            /**
             * Driver identifier.
             *
             * @var string
             */
            'driver' => 'native',

            /**
             * Message character encoding.
             *
             * @var string
             */
            'charset' => (string) env('MAIL_CHARSET', 'UTF-8'),
        ],

        /**
         * Optional Symfony Mailer DSN transport driver (`symfony/mailer` + `symfony/mime`).
         *
         * @var array<string, mixed>
         */
        'symfony' => [
            /**
             * Driver identifier.
             *
             * @var string
             */
            'driver' => 'symfony',

            /**
             * Symfony Mailer transport DSN (e.g. `smtp://user:pass@smtp.example.com:587`).
             *
             * @var string
             */
            'dsn' => (string) env('MAIL_DSN', env('MAIL_URL', 'smtp://127.0.0.1:587')),

            /**
             * Message character encoding.
             *
             * @var string
             */
            'charset' => (string) env('MAIL_CHARSET', 'UTF-8'),
        ],
    ],

    /**
     * Default sender identity applied when a message does not specify an explicit `From` header.
     *
     * @var array{name: string, address: string}
     */
    'from' => [
        /**
         * Display name of the default sender.
         *
         * @var string
         */
        'name' => (string) env('MAIL_FROM_NAME', 'Example by Atom'),

        /**
         * E-mail address of the default sender.
         *
         * @var string
         */
        'address' => (string) env('MAIL_FROM_ADDRESS', 'notify@example.com'),
    ],

    /**
     * Optional DKIM cryptographic message signing configuration.
     *
     * @var array{on: bool, domain: string, selector: string, private_key_file: string, passphrase: string, identity: string}
     */
    'dkim' => [
        /**
         * Master switch for DKIM message signing.
         *
         * @var bool
         */
        'on' => (bool) env('MAIL_DKIM_ENABLED', false),

        /**
         * Signing domain (`d=` tag).
         *
         * @var string
         */
        'domain' => (string) env('MAIL_DKIM_DOMAIN', ''),

        /**
         * DNS selector (`s=` tag).
         *
         * @var string
         */
        'selector' => (string) env('MAIL_DKIM_SELECTOR', ''),

        /**
         * Absolute path to the PEM private key file.
         *
         * @var string
         */
        'private_key_file' => (string) env('MAIL_DKIM_PRIVATE_KEY_FILE', ''),

        /**
         * Optional passphrase for an encrypted DKIM private key.
         *
         * @var string
         */
        'passphrase' => (string) env('MAIL_DKIM_PASSPHRASE', ''),

        /**
         * Optional signing identity (`i=` tag).
         *
         * @var string
         */
        'identity' => (string) env('MAIL_DKIM_IDENTITY', ''),
    ],
];
