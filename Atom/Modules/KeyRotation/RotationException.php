<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use RuntimeException;

/**
 * The keys could not be changed. The message never contains a key.
 */
final class RotationException extends RuntimeException
{
    /**
     * @param bool $isMismatch The other application answered, but it does not take part in this change or has other keys
     */
    public function __construct(string $message, public readonly bool $isMismatch = false)
    {
        parent::__construct($message);
    }
}
