<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

use RuntimeException;

/**
 * The package cannot be accepted. The message is meant for the sender, so it never contains the token or the content of files.
 */
class PackageException extends RuntimeException
{
}
