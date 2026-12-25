<?php

declare(strict_types=1);

namespace Atom\Async;

/**
 * External event source driven by `FiberScheduler` next to its own timers and streams
 * (for example the cURL multi engine of `Atom\HttpClient`).
 *
 * The source stays attached only while it has work in progress, so an idle scheduler pays nothing for it.
 */
interface PollSourceInterface
{
    /**
     * Tells whether the source still waits for anything. The loop does not end while it does.
     */
    public function hasPending(): bool;

    /**
     * Advances the source and blocks for at most `$maxWaitSeconds` until something happens (`0.0` = never block).
     */
    public function poll(float $maxWaitSeconds): void;
}
