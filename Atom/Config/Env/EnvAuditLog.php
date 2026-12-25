<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use RuntimeException;

/**
 * Append-only journal of changes and refused attempts (`runtime/log/env_changes.log`, one JSON object per line).
 */
final readonly class EnvAuditLog
{
    public function __construct(
        private string $file,
    ) {
    }

    /**
     * @param array<string, scalar|null> $record Never contains a refused value
     * @throws RuntimeException When the record cannot be stored
     */
    public function write(array $record): void
    {
        $line = \json_encode(
            ['time' => \gmdate('Y-m-d\TH:i:s\Z'), ...$record],
            \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE,
        );

        \set_error_handler(static fn(): bool => true);
        try {
            $directory = \dirname($this->file);
            $stored = (\is_dir($directory) || \mkdir($directory, 0750, true) || \is_dir($directory))
                && \file_put_contents($this->file, $line . "\n", \FILE_APPEND | \LOCK_EX) !== false;
        } finally {
            \restore_error_handler();
        }

        if (!$stored) {
            throw new RuntimeException('The change journal in runtime/log cannot be written, so nothing was changed.');
        }
    }
}
