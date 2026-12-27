<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use Closure;
use RuntimeException;
use SensitiveParameter;

/**
 * Changes many variables of `.env` at once: other processes see either all of the changes or none.
 */
final readonly class EnvEditor
{
    private const int LOCK_ATTEMPTS = 20;

    private string $projectRoot;

    public function __construct(string $projectRoot)
    {
        $this->projectRoot = \rtrim($projectRoot, '/\\');
    }

    /**
     * Saves the variables returned by the function. Values are never written to messages or to the journal.
     *
     * @param Closure(EnvFile): array<string, string> $change Gets the current file, which nobody else changes in the meantime
     * @param string $source Name written to the journal `runtime/log/env_changes.log`
     * @param list<string> $changedLater Variables that will be changed in the next steps, so it must be possible to change them
     * @throws RuntimeException When nothing was changed
     */
    public function change(Closure $change, string $source, array $changedLater = []): void
    {
        $lock = $this->lock();
        try {
            $file = EnvFile::load($this->projectRoot . \DIRECTORY_SEPARATOR . '.env');
            $values = \array_filter(
                $change($file),
                static fn(string $value, string $key): bool => ($file->find($key)->value ?? '') !== $value,
                \ARRAY_FILTER_USE_BOTH,
            );
            foreach ($changedLater as $key) {
                self::with($file, $key, $file->find($key)->value ?? '');
            }
            if ($values === []) {
                return;
            }

            foreach ($values as $key => $value) {
                $file = self::with($file, $key, $value);
            }
            new EnvAuditLog($this->projectRoot . '/runtime/log/env_changes.log')
                ->write(['source' => $source, 'action' => 'set', 'key' => \implode(',', \array_keys($values))]);
            $file->save();
            $this->forgetConfigCache();
        } finally {
            \flock($lock, \LOCK_UN);
            \fclose($lock);
        }
    }

    /**
     * Waits until nobody else changes the file. The lock ends when the handle is closed.
     *
     * @return resource
     */
    public function lock(string $name = 'env'): mixed
    {
        $directory = $this->projectRoot . '/runtime/temp';
        \set_error_handler(static fn(): bool => true);
        try {
            $handle = \is_dir($directory) || \mkdir($directory, 0750, true) || \is_dir($directory)
                ? \fopen("{$directory}/{$name}.lock", 'c')
                : false;
        } finally {
            \restore_error_handler();
        }
        if ($handle === false) {
            throw new RuntimeException('The lock file in runtime/temp cannot be created, so nothing was changed.');
        }

        for ($attempt = 0; $attempt < self::LOCK_ATTEMPTS; $attempt++) {
            if (\flock($handle, \LOCK_EX | \LOCK_NB)) {
                return $handle;
            }
            \usleep(100_000);
        }
        \fclose($handle);

        throw new RuntimeException('Another change of the .env file is in progress. Try again in a moment.');
    }

    private static function with(EnvFile $file, string $key, #[SensitiveParameter] string $value): EnvFile
    {
        if (\getenv($key) !== false && \getenv($key) !== ($file->find($key)->value ?? '')) {
            throw new RuntimeException("{$key} is set by the system, so its line in .env is not used. Remove it from the environment of the process.");
        }

        return $file->with($key, $value);
    }

    private function forgetConfigCache(): void
    {
        $files = \glob($this->projectRoot . '/runtime/cache/config/*.php');
        \set_error_handler(static fn(): bool => true);
        try {
            \array_map(\unlink(...), $files !== false ? $files : []);
        } finally {
            \restore_error_handler();
        }
    }
}
