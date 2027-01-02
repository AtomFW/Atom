<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

/**
 * Updates from packages are off, or the sender gave a wrong token.
 */
final class PackageDeniedException extends PackageException
{
}
