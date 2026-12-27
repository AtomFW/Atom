<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use RuntimeException;
use Throwable;

/**
 * Exception thrown when an update or downgrade fails, carrying the structured `UpdateReport`
 * (including any automatic rollback actions executed before aborting).
 */
final class UpdaterException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly UpdateReport $report,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 500, $previous);
    }
}
