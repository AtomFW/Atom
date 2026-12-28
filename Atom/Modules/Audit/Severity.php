<?php

declare(strict_types=1);

namespace Atom\Modules\Audit;

/**
 * How serious a finding of the audit is.
 */
enum Severity: string
{
    /** Something does not work or is open to an attack. */
    case Error = 'error';

    /** It works, but should be changed. */
    case Warning = 'warning';

    /** Good to know. */
    case Info = 'info';

    public function isAtLeast(self $lowest): bool
    {
        return $this->weight() >= $lowest->weight();
    }

    public function weight(): int
    {
        return match ($this) {
            self::Error => 3,
            self::Warning => 2,
            self::Info => 1,
        };
    }
}
