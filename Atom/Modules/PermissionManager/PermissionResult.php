<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

/**
 * Whether a change was made, or waits until a second person agrees.
 */
final readonly class PermissionResult
{
    /**
     * @param int|null $requestId Number of the waiting request; null when the change was made
     */
    public function __construct(public ?int $requestId = null)
    {
    }

    public function isDone(): bool
    {
        return $this->requestId === null;
    }
}
