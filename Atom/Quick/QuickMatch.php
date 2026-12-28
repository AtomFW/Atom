<?php

declare(strict_types=1);

namespace Atom\Quick;

/**
 * Result of looking for one key: the value, or the reason why there is none.
 */
final readonly class QuickMatch
{
    private function __construct(
        public bool $isFound,
        public mixed $value,
        public string $problem,
        public int $depth,
        public bool $isForbidden = false,
    ) {
    }

    public static function found(mixed $value): self
    {
        return new self(true, $value, '', 0);
    }

    /**
     * @param int $depth How many parts of the key were found; the deepest result explains a mistake best
     */
    public static function missing(string $problem, int $depth = 0): self
    {
        return new self(false, null, $problem, $depth);
    }

    /**
     * A value that exists but may not be shown. A text given after `??` does not hide it.
     */
    public static function forbidden(string $problem): self
    {
        return new self(false, null, $problem, 0, true);
    }
}
