<?php

declare(strict_types=1);

namespace Atom\Modules\Audit;

/**
 * One area of the audit. A check only reads: it never changes files, settings or the database.
 *
 * An application adds its own with `atom_module(Audit::class)->add(new MyCheck())`.
 */
interface AuditCheckInterface
{
    /** Short name used in `--area=`, such as `security`. */
    public function area(): string;

    /**
     * @return iterable<Finding>
     */
    public function check(AuditContext $context): iterable;
}
