<?php

declare(strict_types=1);

namespace Atom\Modules\Audit\Check;

use Atom\Config\Settings;
use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Finding;
use Override;

/**
 * PHP and libraries. The command line may use another `php.ini` than the web server, so `audit` run by an agent over HTTP can
 * show something else.
 */
final readonly class ServerCheck implements AuditCheckInterface
{
    /** Extensions needed by Atom itself; the libraries name their own. */
    private const array EXTENSIONS = ['ctype', 'curl', 'fileinfo', 'filter', 'hash', 'json', 'mbstring', 'openssl', 'pdo', 'session', 'sodium', 'tokenizer'];

    /** Parts of `composer.json` from which Composer counts `content-hash`. */
    private const array HASHED = [
        'name', 'version', 'require', 'require-dev', 'conflict', 'replace', 'provide', 'minimum-stability', 'prefer-stable', 'repositories', 'extra',
    ];

    #[Override]
    public function area(): string
    {
        return 'server';
    }

    #[Override]
    public function check(AuditContext $context): iterable
    {
        yield from $this->libraries($context);
        yield from $this->extensions($context);
        yield from $this->settings($context);
    }

    /**
     * @return iterable<Finding>
     */
    private function extensions(AuditContext $context): iterable
    {
        $needed = \array_fill_keys(self::EXTENSIONS, 'Atom');
        $provided = [];
        foreach (self::packages($context, 'vendor/composer/installed.json') as $name => $package) {
            foreach ($package->section('require')->all() as $requirement => $version) {
                if (\str_starts_with($requirement, 'ext-')) {
                    $needed[\substr($requirement, 4)] ??= $name;
                }
            }
            $provided += $package->section('provide')->all();
        }
        $driver = $context->chosen('database')->string('driver');
        if ($driver !== '' && $context->usesDatabase()) {
            $needed["pdo_{$driver}"] ??= 'the chosen database';
        }
        foreach ($needed as $extension => $by) {
            if (!\extension_loaded($extension) && !isset($provided["ext-{$extension}"])) {
                yield Finding::error("The PHP extension {$extension} is missing. Needed by: {$by}.", 'Switch it on in php.ini.', "ext-{$extension}");
            }
        }
        if ($context->isModuleOn('Images') && !\extension_loaded('imagick') && !\extension_loaded('gd')) {
            yield Finding::warning('The module Images needs the PHP extension imagick or gd.', 'Switch one of them on in php.ini, or set MODULE_IMAGES=false.', 'ext-gd');
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function libraries(AuditContext $context): iterable
    {
        $composer = self::json($context, 'composer.json')->all();
        $minimum = \preg_match('/\d+\.\d+(?:\.\d+)?/', Settings::of($composer)->section('require')->string('php'), $match) === 1 ? $match[0] : '8.6.0';
        if (\version_compare(\PHP_VERSION, $minimum, '<')) {
            yield Finding::error('PHP ' . \PHP_VERSION . " is too old; at least {$minimum} is needed.", 'Update PHP.', 'composer.json');
        }

        $locked = self::packages($context, 'composer.lock');
        if ($composer === [] || $locked === []) {
            yield Finding::warning('There is no composer.lock, so every server may get other versions of libraries.', 'Run: composer update', 'composer.lock');

            return;
        }
        $hash = self::json($context, 'composer.lock')->string('content-hash');
        if ($hash !== '' && $hash !== self::contentHash($composer)) {
            yield Finding::warning('composer.json was changed, but composer.lock was not.', 'Run: composer update --lock', 'composer.lock');
        }

        $installed = self::packages($context, 'vendor/composer/installed.json');
        $different = [];
        foreach ($locked as $name => $package) {
            $version = ($installed[$name] ?? null)?->string('version');
            if ($version !== $package->string('version')) {
                $different[] = $name . ($version === null ? ' (missing)' : '');
            }
        }
        if ($different !== []) {
            yield Finding::error(
                'Installed libraries differ from composer.lock: ' . \implode(', ', \array_slice($different, 0, 10)) . (\count($different) > 10 ? ' and others.' : '.'),
                'Run: composer install',
                'vendor',
            );
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function settings(AuditContext $context): iterable
    {
        if ($context->isProduction()) {
            // The command line always shows errors, so only the value written in the file matters.
            $shows = \PHP_SAPI === 'cli' ? \get_cfg_var('display_errors') : \ini_get('display_errors');
            if (\is_string($shows) && !\in_array(\strtolower($shows), ['', '0', 'off', 'stderr'], true)) {
                yield Finding::warning('PHP shows its errors to visitors.', 'Set display_errors=0 in php.ini.', 'display_errors');
            }
            if (!\extension_loaded('Zend OPcache')) {
                yield Finding::warning('OPcache is off, so PHP reads and compiles every file again for each request.', 'Switch it on in php.ini.', 'opcache');
            }
        }
        $post = \ini_parse_quantity((string) \ini_get('post_max_size'));
        $upload = \ini_parse_quantity((string) \ini_get('upload_max_filesize'));
        if ($post > 0 && $upload > $post) {
            yield Finding::warning('upload_max_filesize is greater than post_max_size, so PHP refuses files allowed by the first one.', 'Raise post_max_size in php.ini.', 'post_max_size');
        }
    }

    /**
     * @return array<string, Settings> Libraries needed in production, by name
     */
    private static function packages(AuditContext $context, string $file): array
    {
        $json = self::json($context, $file);
        $development = $json->section('dev-package-names')->all();
        $packages = [];
        foreach ($json->section('packages')->all() as $values) {
            $package = Settings::of($values);
            if (!\in_array($package->string('name'), $development, true)) {
                $packages[$package->string('name')] = $package;
            }
        }

        return $packages;
    }

    private static function json(AuditContext $context, string $file): Settings
    {
        $path = $context->path($file);

        return Settings::of(\is_file($path) ? \json_decode((string) \file_get_contents($path), true) : null);
    }

    /**
     * Counted in the same way as in Composer (`Locker::getContentHash()`).
     *
     * @param array<string, mixed> $composer
     */
    private static function contentHash(array $composer): string
    {
        $relevant = \array_intersect_key($composer, \array_flip(self::HASHED));
        $config = Settings::of($composer['config'] ?? null)->all();
        if (isset($config['platform'])) {
            $relevant['config'] = ['platform' => $config['platform']];
        }
        \ksort($relevant);

        return \hash('md5', (string) \json_encode($relevant));
    }
}
