<?php

declare(strict_types=1);

namespace Atom\Uuid\Generator;

use Atom\Uuid\Exception\InvalidUidException;
use Atom\Uuid\Uuid;
use Closure;
use Generator;
use Random\Engine\Secure;
use Random\Randomizer;

/**
 * Worker-local, strictly monotonic RFC 9562 UUIDv7 generator (Section 6.2 Method 2 — "monotonic random").
 *
 * - Within the same millisecond (or on a small clock regression) the 74-bit `rand_a | rand_b` counter is
 *   incremented by a random step instead of being re-rolled, guaranteeing strictly increasing IDs per worker.
 * - On counter overflow the generator borrows the next logical millisecond — never sleeps (Swoole / Fiber safe).
 * - Holds only three bounded integers of state (no memory growth in long-running workers).
 */
final class MonotonicUuidV7Generator
{
    private const int RAND_B_MAX = 0x3FFF_FFFF_FFFF_FFFF;
    private const int RAND_A_MAX = 0x0FFF;
    private const int MAX_MS = 0xFFFF_FFFF_FFFF;

    private int $lastMs = -1;
    private int $randA = 0;
    private int $randB = 0;

    private readonly Randomizer $rng;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param int $maxStepBits Upper bound (in bits) for the random increment step (`1..32`), keeping IDs unguessable.
     * @param (Closure(): int)|null $clock Returns current Unix epoch milliseconds (injectable for tests).
     */
    public function __construct(
        private readonly int $maxStepBits = 20,
        ?Randomizer $rng = null,
        ?Closure $clock = null,
    ) {
        if ($maxStepBits < 1 || $maxStepBits > 32) {
            throw new InvalidUidException('MonotonicUuidV7Generator maxStepBits must be between 1 and 32.');
        }

        $this->rng = $rng ?? new Randomizer(new Secure());
        $this->clock = $clock ?? static fn(): int => (int) \floor(\microtime(true) * 1000);
    }

    public function next(): Uuid
    {
        $nowMs = \clamp(($this->clock)(), 0, self::MAX_MS);

        if ($nowMs > $this->lastMs) {
            $this->lastMs = $nowMs;
            $this->randA = $this->rng->getInt(0, self::RAND_A_MAX);
            // Keep the top bit of rand_b clear so the counter has a full 2^61 headroom within one millisecond
            $this->randB = $this->rng->getInt(0, self::RAND_B_MAX >> 1);
        } else {
            $step = $this->rng->getInt(1, (1 << $this->maxStepBits) - 1);
            if ($this->randB > self::RAND_B_MAX - $step) {
                $this->randB = $this->rng->getInt(0, self::RAND_B_MAX >> 1);
                $this->randA++;
                if ($this->randA > self::RAND_A_MAX) {
                    $this->randA = 0;
                    $this->lastMs++;
                    if ($this->lastMs > self::MAX_MS) {
                        throw new InvalidUidException('UUIDv7 48-bit timestamp space exhausted.');
                    }
                }
            } else {
                $this->randB += $step;
            }
        }

        $tail = \pack('J', $this->randB);
        $tail[0] = \chr((\ord($tail[0]) & 0x3F) | 0x80);

        return Uuid::fromBinary(
            Uuid::encode48BitInt($this->lastMs)
            . \pack('n', 0x7000 | $this->randA)
            . $tail,
        );
    }

    /**
     * Lazily generates `$count` strictly increasing UUIDv7 values with `O(1)` memory.
     *
     * @return Generator<int, Uuid>
     */
    public function stream(int $count): Generator
    {
        for ($i = 0; $i < $count; $i++) {
            yield $this->next();
        }
    }
}
