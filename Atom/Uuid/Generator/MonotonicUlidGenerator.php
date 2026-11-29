<?php

declare(strict_types=1);

namespace Atom\Uuid\Generator;

use Atom\Uuid\Ulid;
use Atom\Uuid\Uuid;
use Closure;
use Generator;
use Random\Engine\Secure;
use Random\Randomizer;

/**
 * Worker-local, strictly monotonic ULID generator (official ULID spec "monotonicity" section).
 *
 * Within the same millisecond (or on a small clock regression) the previous ULID's 80-bit randomness is
 * incremented by one; on 80-bit overflow the next logical millisecond is borrowed (no sleeping / blocking).
 */
final class MonotonicUlidGenerator
{
    private ?Ulid $last = null;

    private readonly Randomizer $rng;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param (Closure(): int)|null $clock Returns current Unix epoch milliseconds (injectable for tests).
     */
    public function __construct(?Randomizer $rng = null, ?Closure $clock = null)
    {
        $this->rng = $rng ?? new Randomizer(new Secure());
        $this->clock = $clock ?? static fn(): int => (int) \floor(\microtime(true) * 1000);
    }

    public function next(): Ulid
    {
        $nowMs = \clamp(($this->clock)(), 0, 0xFFFF_FFFF_FFFF);
        $previous = $this->last;

        if ($previous === null || $nowMs > $previous->getTimestampMs()) {
            return $this->last = Ulid::fromBinary(Uuid::encode48BitInt($nowMs) . $this->rng->getBytes(10));
        }

        if ($previous->getRandomnessBytes() === \str_repeat("\xFF", 10)) {
            $nextMs = $previous->getTimestampMs() + 1;
            return $this->last = Ulid::fromBinary(Uuid::encode48BitInt($nextMs) . $this->rng->getBytes(10));
        }

        return $this->last = $previous->increment();
    }

    /**
     * Lazily generates `$count` strictly increasing ULIDs with `O(1)` memory.
     *
     * @return Generator<int, Ulid>
     */
    public function stream(int $count): Generator
    {
        for ($i = 0; $i < $count; $i++) {
            yield $this->next();
        }
    }
}
