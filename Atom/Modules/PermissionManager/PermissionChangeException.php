<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use RuntimeException;

/**
 * The change of permissions was not made. The message is safe to show to the person who asked for it.
 */
final class PermissionChangeException extends RuntimeException
{
    /**
     * The person must not make this change.
     */
    public static function forbidden(string $message): self
    {
        return new self($message, 403);
    }

    public static function notFound(string $message): self
    {
        return new self($message, 404);
    }

    /**
     * The change makes no sense or is written wrongly.
     */
    public static function invalid(string $message): self
    {
        return new self($message, 422);
    }
}
