<?php

declare(strict_types=1);

namespace Atom\Runner;

use RuntimeException;
use Throwable;

/**
 * A mistake in a Runner template. `getFile()` and `getLine()` show the template, not its prepared copy.
 */
final class RunnerException extends RuntimeException
{
    public function __construct(string $message, string $file = '', int $line = 0, ?Throwable $previous = null)
    {
        parent::__construct($file === '' ? $message : "{$message} ({$file} on line {$line})", 0, $previous);
        if ($file !== '') {
            $this->file = $file;
            $this->line = $line;
        }
    }
}
