<?php

declare(strict_types=1);

namespace Atom\Modules\Mail;

use Atom\Config\Config;
use Atom\Config\Settings;
use Atom\Modules\Mail\Driver\LogMailerDriver;
use Atom\Modules\Mail\Driver\PHPMailerDriver;
use Atom\Modules\Mail\Driver\SymfonyMailerDriver;
use Atom\Modules\Mail\Interface\MailerDriverInterface;
use Atom\Security\SecretMasker;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;

/**
 * Stateless, Swoole coroutine-safe factory that resolves `config/mail.php` (`Atom\Config\Config::get('mail')`)
 * into isolated per-message / per-task {@see MailerDriverInterface} or {@see MailerProxy} instances.
 */
final readonly class MailerFactory
{
    /**
     * @param array<string, mixed>|null $config Optional explicit `mail` config snapshot; when `null`,
     *        `Atom\Config\Config::get('mail')` is read dynamically on each creation call.
     */
    public function __construct(
        #[SensitiveParameter] private ?array $config = null,
        private LoggerInterface $logger = new NullLogger(),
        private SecretMasker $masker = new SecretMasker(),
    ) {
    }

    /**
     * Creates a fresh, isolated {@see MailerDriverInterface} configured from `config/mail.php`.
     */
    public function create(?string $driverName = null): MailerDriverInterface
    {
        $cfg = $this->resolveConfig();
        $driverOptions = $this->resolveDriverOptions($cfg, $driverName);
        $type = \strtolower(Settings::of($driverOptions)->string('driver', 'log'));

        $driver = match ($type) {
            'log' => new LogMailerDriver($driverOptions, $this->logger),
            'symfony' => new SymfonyMailerDriver($driverOptions, null, $this->logger),
            'smtp', 'local', 'sendmail', 'native', 'mail' => $this->createPhpMailerDriver($driverOptions),
            default => throw new \InvalidArgumentException(\sprintf('Unsupported mail driver "%s".', $type)),
        };

        $this->applySharedDefaults($driver, $cfg);

        return $driver;
    }

    /**
     * Creates a fresh, isolated {@see MailerProxy} configured from `config/mail.php`.
     * When the selected driver is `'log'`, `testMode` is automatically enabled so no network socket is opened.
     * The proxy is built on PHPMailer, so the `'symfony'` driver is available only through {@see self::create()}.
     */
    public function createProxy(?string $driverName = null): MailerProxy
    {
        $cfg = $this->resolveConfig();
        $driverOptions = $this->resolveDriverOptions($cfg, $driverName);
        $type = \strtolower(Settings::of($driverOptions)->string('driver', 'log'));

        $transport = match ($type) {
            'smtp' => 'smtp',
            'local', 'sendmail' => 'sendmail',
            'log', 'native', 'mail' => 'mail',
            'symfony' => throw new \InvalidArgumentException('MailerProxy cannot use the "symfony" driver. Use create() instead.'),
            default => throw new \InvalidArgumentException(\sprintf('Unsupported mail driver "%s".', $type)),
        };

        $dkim = $this->resolveDkim($cfg);
        $proxyOptions = [
            'mailer' => $transport,
            'charset' => Settings::of($driverOptions)->string('charset', 'UTF-8'),
            'timeout' => Settings::of($driverOptions)->int('timeout', 60),
            'smtp_keepalive' => (bool) ($driverOptions['keepalive'] ?? false),
            'smtp' => $type === 'smtp' ? $driverOptions : [],
            'dkim' => $dkim,
            'test_mode' => $type === 'log' || (bool) ($driverOptions['test_mode'] ?? false),
            'from' => \is_array($cfg['from'] ?? null) ? $cfg['from'] : null,
        ];

        return new MailerProxy(
            options: $proxyOptions,
            logger: $this->logger,
            exceptions: true,
            masker: $this->masker,
        );
    }

    /**
     * @param array<string, mixed> $driverOptions
     */
    private function createPhpMailerDriver(#[SensitiveParameter] array $driverOptions): PHPMailerDriver
    {
        $driver = new PHPMailerDriver($this->logger);
        $driver->setMailerOptions($driverOptions);

        return $driver;
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function applySharedDefaults(MailerDriverInterface $driver, #[SensitiveParameter] array $cfg): void
    {
        if (\is_array($cfg['from'] ?? null) && \is_string($cfg['from']['address'] ?? null) && $cfg['from']['address'] !== '') {
            $driver->setDefaultFrom(
                $cfg['from']['address'],
                \is_string($cfg['from']['name'] ?? null) ? $cfg['from']['name'] : '',
            );
        }

        $dkim = $this->resolveDkim($cfg);
        if ($dkim !== []) {
            $driver->setDKIM($dkim);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveConfig(): array
    {
        if ($this->config !== null) {
            return $this->config;
        }

        if (Config::isLoaded('mail')) {
            return Config::get('mail');
        }

        return [
            'default' => 'log',
            'choices' => [
                'log' => ['driver' => 'log'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $cfg
     * @return array<string, mixed>
     */
    private function resolveDriverOptions(#[SensitiveParameter] array $cfg, ?string $driverName): array
    {
        $choices = \is_array($cfg['choices'] ?? null) ? $cfg['choices'] : [];

        if ($driverName !== null && $driverName !== '') {
            if (!isset($choices[$driverName]) || !\is_array($choices[$driverName])) {
                throw new \InvalidArgumentException(\sprintf('Mail driver "%s" is not defined in choices.', $driverName));
            }

            return Settings::of($choices[$driverName])->all();
        }

        if (\is_array($cfg['driver'] ?? null)) {
            return Settings::of($cfg['driver'])->all();
        }

        $default = \is_string($cfg['default'] ?? null) ? $cfg['default'] : 'log';
        if (isset($choices[$default]) && \is_array($choices[$default])) {
            return Settings::of($choices[$default])->all();
        }

        return ['driver' => $default];
    }

    /**
     * @param array<string, mixed> $cfg
     * @return array<string, mixed>
     */
    private function resolveDkim(#[SensitiveParameter] array $cfg): array
    {
        $dkim = \is_array($cfg['dkim'] ?? null) ? $cfg['dkim'] : [];
        if ($dkim === []) {
            return [];
        }

        // Respect master `'on'` switch when present; allow legacy arrays without `'on'` when required fields exist.
        if (\array_key_exists('on', $dkim) && !(bool) $dkim['on']) {
            return [];
        }

        if (empty($dkim['domain']) || empty($dkim['selector']) || (empty($dkim['private_key_file']) && empty($dkim['private_key']))) {
            return [];
        }

        return Settings::of($dkim)->all();
    }
}
