<?php

declare(strict_types=1);

namespace Atom\Quick;

use RuntimeException;

/**
 * A `{{key}}` that cannot be filled in: its value is missing, not allowed or cannot be shown as text.
 */
final class QuickException extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly string $placeholder,
        private readonly string $problem,
    ) {
        parent::__construct($message);
    }

    public static function because(string $placeholder, string $problem): self
    {
        return new self("{$placeholder} cannot be filled in: {$problem}", $placeholder, $problem);
    }

    /**
     * The same problem with the file and line in which the placeholder is written.
     */
    public function inFile(string $file, ?int $line = null): self
    {
        if ($line === null) {
            $source = \is_file($file) ? (string) \file_get_contents($file) : '';
            $position = \strpos($source, $this->placeholder);
            $line = $position === false ? null : \substr_count($source, "\n", 0, $position) + 1;
        }
        $place = $line === null ? $file : "{$file} on line {$line}";

        return new self("{$this->placeholder} in {$place} cannot be filled in: {$this->problem}", $this->placeholder, $this->problem);
    }
}
