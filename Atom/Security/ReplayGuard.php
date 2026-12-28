<?php

declare(strict_types=1);

namespace Atom\Security;

use SensitiveParameter;

/**
 * Recognizes signed messages that were already accepted, so a copied request cannot be sent again.
 *
 * With a `SharedCounter` all PHP processes of the server know about each other. Without it the messages are remembered
 * only by this object, which is enough for a single long-running process.
 */
final class ReplayGuard
{
    /** @var array<string, int> Identifier and the time it may be forgotten */
    private array $seen = [];

    public function __construct(
        private readonly ?SharedCounter $store = null,
        private readonly int $maxInMemory = 4096,
    ) {
    }

    /**
     * Guard shared by all processes, kept in `runtime/state/<name>`.
     */
    public static function shared(string $name): self
    {
        return new self(SharedCounter::inRuntime($name));
    }

    /**
     * Remembers the message and tells whether it came for the first time. Call it only after checking the signature.
     *
     * @param int $windowSeconds Largest accepted difference between the time in the message and the clock
     */
    public function accept(#[SensitiveParameter] string $id, int $windowSeconds): bool
    {
        // A message may be dated `$windowSeconds` ahead, so it stays valid for up to twice as long.
        $ttl = 2 * \max(1, $windowSeconds) + 1;
        if ($this->store !== null) {
            return $this->store->addOnce($id, $ttl);
        }

        $now = \time();
        if (($this->seen[$id] ?? 0) > $now) {
            return false;
        }
        if (\count($this->seen) >= $this->maxInMemory) {
            $this->seen = \array_filter($this->seen, static fn(int $expiresAt): bool => $expiresAt > $now);
            $this->seen = \array_slice($this->seen, \max(0, \count($this->seen) - $this->maxInMemory + 1), null, true);
        }
        unset($this->seen[$id]);
        $this->seen[$id] = $now + $ttl;

        return true;
    }
}
