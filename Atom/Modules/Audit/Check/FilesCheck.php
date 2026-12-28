<?php

declare(strict_types=1);

namespace Atom\Modules\Audit\Check;

use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Finding;
use Override;

/**
 * Directories that must be writable, and files that a browser must not download.
 */
final readonly class FilesCheck implements AuditCheckInterface
{
    private const array WRITABLE = ['runtime', 'runtime/cache', 'runtime/log', 'runtime/state', 'runtime/temp', 'runtime/tempUpload'];

    private const string PRIVATE_FILE = '/^\.(?:env|git|svn)|\.(?:sql|sqlite|bak|old|orig|log|zip|tar|gz|7z|rar|pem|key)$|~$|^(?:phpinfo|adminer)\.php$|^composer\.(?:json|lock|phar)$/i';

    #[Override]
    public function area(): string
    {
        return 'files';
    }

    #[Override]
    public function check(AuditContext $context): iterable
    {
        yield from $this->directories($context);
        yield from $this->publicFiles($context);

        $environment = $context->path('.env');
        if (\PHP_OS_FAMILY !== 'Windows' && \is_file($environment) && ((int) \fileperms($environment) & 0o007) !== 0) {
            yield Finding::warning('Every user of this server may read the passwords in .env.', 'Run: chmod 640 .env', '.env');
        }
        if (\is_dir($context->path('.git')) && !$this->isEnvironmentIgnored($context)) {
            yield Finding::error('Git does not ignore .env, so passwords may be sent with the code.', 'Add the line .env to .gitignore.', '.gitignore');
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function directories(AuditContext $context): iterable
    {
        $isUnknown = self::isWindowsShare($context->path('runtime'));
        if ($isUnknown) {
            yield Finding::info(
                'Rights to write were not checked, because PHP on Windows does not know them for a network share.',
                'Run the audit on the server itself.',
                'runtime',
            );
        }
        foreach (self::WRITABLE as $directory) {
            $path = $context->path($directory);
            if (!\is_dir($path)) {
                // Atom makes them itself when it may write in the one above.
                if ($directory === 'runtime') {
                    yield Finding::error('The directory is missing.', 'Create it and let PHP write in it.', $directory);

                    return;
                }
            } elseif (!$isUnknown && !\is_writable($path)) {
                yield Finding::error('PHP cannot write in this directory.', 'Give the right to write to the user of the web server.', $directory);
            }
        }
    }

    /**
     * `is_writable()` says no about every directory such as `\\server\share`, also when writing works.
     */
    public static function isWindowsShare(string $path, bool $isWindows = \DIRECTORY_SEPARATOR === '\\'): bool
    {
        return $isWindows && \str_starts_with(\strtr($path, '\\', '/'), '//');
    }

    /**
     * @return iterable<Finding>
     */
    private function publicFiles(AuditContext $context): iterable
    {
        if (!\is_file($context->path('public/index.php'))) {
            yield Finding::error('There is no file that starts the application.', 'Create public/index.php as in README.md.', 'public/index.php');
        }
        foreach (['public', 'storage/public', 'storage/assets'] as $directory) {
            foreach (\is_dir($context->path($directory)) ? \scandir($context->path($directory)) ?: [] : [] as $name) {
                if ($name !== '.' && $name !== '..' && \preg_match(self::PRIVATE_FILE, $name) === 1) {
                    yield Finding::error('Anybody may download this from the website.', 'Move it outside this directory.', "{$directory}/{$name}");
                }
            }
        }
        if (!\is_file($context->path('.htaccess'))) {
            yield Finding::info(
                'Without .htaccess in the main directory only the settings of the web server protect .env and runtime/.',
                'Point the web server at public/, or copy .htaccess from Atom.',
                '.htaccess',
            );
        }
    }

    private function isEnvironmentIgnored(AuditContext $context): bool
    {
        $file = $context->path('.gitignore');

        return \is_file($file) && \preg_match('~^/?\.env\*?\s*$~m', (string) \file_get_contents($file)) === 1;
    }
}
