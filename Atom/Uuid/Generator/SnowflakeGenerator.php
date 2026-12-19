<?php

declare(strict_types=1);

namespace Atom\Uuid\Generator;

use Atom\Uuid\Exception\ClockDriftException;
use Atom\Uuid\Exception\InvalidUidException;
use Atom\Uuid\SnowflakeId;
use Closure;
use Generator;

/**
 * Worker-local, non-blocking Snowflake ID generator.
 *
 * - Holds only three bounded integers of state — zero memory growth in long-lived Swoole / FrankenPHP workers.
 * - Never busy-waits or sleeps (safe for Swoole / Fiber event loops): on sequence exhaustion it borrows the next
 *   logical millisecond, keeping IDs strictly increasing.
 * - Tolerates small backwards wall-clock jumps (NTP slew) up to `$maxClockDriftMs`, otherwise throws `ClockDriftException`.
 */
final class SnowflakeGenerator
{
    private int $lastRealMs = -1;
    private int $lastMs = -1;
    private int $sequence = 0;

    private readonly int $sequenceMask;
    private readonly int $maxTimeDelta;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param (Closure(): int)|null $clock Returns current Unix epoch milliseconds (injectable for tests).
     */
    public function __construct(
        public readonly int $nodeId = 0,
        public readonly int $epochMs = SnowflakeId::DEFAULT_EPOCH_MS,
        public readonly int $nodeBits = SnowflakeId::DEFAULT_NODE_BITS,
        public readonly int $sequenceBits = SnowflakeId::DEFAULT_SEQUENCE_BITS,
        public readonly int $maxClockDriftMs = 10,
        ?Closure $clock = null,
    ) {
        if ($nodeBits < 0 || $sequenceBits < 1 || $nodeBits + $sequenceBits > 22) {
            throw new InvalidUidException('Snowflake layout requires nodeBits + sequenceBits <= 22 and sequenceBits >= 1.');
        }

        if ($nodeId < 0 || $nodeId > ((1 << $nodeBits) - 1)) {
            throw new InvalidUidException("Snowflake nodeId {$nodeId} does not fit in {$nodeBits} bits.");
        }

        $this->sequenceMask = (1 << $sequenceBits) - 1;
        $this->maxTimeDelta = (1 << (63 - $nodeBits - $sequenceBits)) - 1;
        $this->clock = $clock ?? static fn(): int => (int) \floor(\microtime(true) * 1000);
    }

    /**
     * Creates a generator using the classic Twitter split (`5-bit datacenter` + `5-bit worker`).
     */
    public static function forDatacenter(
        int $datacenterId,
        int $workerId,
        int $epochMs = SnowflakeId::DEFAULT_EPOCH_MS,
        int $maxClockDriftMs = 10,
        ?Closure $clock = null,
    ): self {
        if ($datacenterId < 0 || $datacenterId > 31 || $workerId < 0 || $workerId > 31) {
            throw new InvalidUidException('Datacenter and worker IDs must each be between 0 and 31.');
        }

        return new self(($datacenterId << 5) | $workerId, $epochMs, 10, 12, $maxClockDriftMs, $clock);
    }

    /**
     * Generates the next strictly increasing Snowflake ID.
     */
    public function next(): SnowflakeId
    {
        $realMs = ($this->clock)() - $this->epochMs;
        if ($realMs < 0) {
            throw new ClockDriftException('System clock is earlier than the configured Snowflake epoch.');
        }

        if ($this->lastRealMs >= 0 && $realMs < $this->lastRealMs - $this->maxClockDriftMs) {
            $drift = $this->lastRealMs - $realMs;
            throw new ClockDriftException("System clock moved backwards by {$drift} ms (tolerance {$this->maxClockDriftMs} ms).");
        }

        $this->lastRealMs = \max($this->lastRealMs, $realMs);
        $ms = \max($realMs, $this->lastMs);

        if ($ms === $this->lastMs) {
            $this->sequence = ($this->sequence + 1) & $this->sequenceMask;
            if ($this->sequence === 0) {
                $ms++;
            }
        } else {
            $this->sequence = 0;
        }

        if ($ms > $this->maxTimeDelta) {
            throw new InvalidUidException('Snowflake timestamp space exhausted for the configured epoch.');
        }

        $this->lastMs = $ms;
        $value = ($ms << ($this->nodeBits + $this->sequenceBits)) | ($this->nodeId << $this->sequenceBits) | $this->sequence;

        return new SnowflakeId($value, $this->epochMs, $this->nodeBits, $this->sequenceBits);
    }

    /**
     * Lazily generates `$count` sequential IDs with `O(1)` memory.
     *
     * @return Generator<int, SnowflakeId>
     */
    public function stream(int $count): Generator
    {
        for ($i = 0; $i < $count; $i++) {
            yield $this->next();
        }
    }
}
