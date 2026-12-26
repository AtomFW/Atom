<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use RuntimeException;

/**
 * A text cannot be translated: it is missing, has a mistake, or a value for its placeholder was not given.
 */
final class TranslationException extends RuntimeException
{
}
