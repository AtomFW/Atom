<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use InvalidArgumentException;

/**
 * Built-in backup scope profiles for `Atom\Modules\Updater\BackupManager`.
 */
enum BackupProfile: string
{
    /**
     * Essential configuration, `.env`, SQL migrations, and dependency lockfiles.
     */
    case Essential = 'essential';

    /**
     * Full application snapshot (`config/`, `.env`, `migrations/`, `app/`, `Atom/`, `resources/`, `public/`).
     */
    case Full = 'full';

    /**
     * Custom caller-supplied list of project-relative files and directories.
     */
    case Custom = 'custom';

    /**
     * Resolves a `BackupProfile` enum from an enum instance, case-insensitive string, or default fallback.
     */
    public static function fromInput(self|string|null $input, self $default = self::Essential): self
    {
        if ($input instanceof self) {
            return $input;
        }

        if ($input === null || \trim($input) === '') {
            return $default;
        }

        $normalized = \strtolower(\trim($input));
        $resolved = self::tryFrom($normalized);
        if ($resolved === null) {
            throw new InvalidArgumentException(
                "Unsupported backup profile '{$input}'. Allowed profiles: essential, full, custom."
            );
        }

        return $resolved;
    }
}
