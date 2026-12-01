<?php

declare(strict_types=1);

namespace Atom\Log\Contract;

use Atom\Log\GlobalErrorEvent;
use Atom\Log\LogTraceEvent;

/**
 * Contract for external tools, profilers, and debuggers subscribing to `T4LOG` events.
 *
 * When attached via `T4LOG::attachTraceObserver($tool)`, the observer is held inside a `\WeakMap`
 * so PHP's Garbage Collector frees it automatically as soon as the tool or request lifecycle ends.
 */
interface LogTraceObserverInterface
{
    /**
     * Invoked inline whenever `T4LOG` records a log entry or error (zero history buffering).
     */
    public function onLogTrace(LogTraceEvent $event): void;

    /**
     * Invoked inline whenever `T4LOG` captures a global PHP error, uncaught exception, or fatal shutdown error.
     */
    public function onGlobalError(GlobalErrorEvent $event): void;
}
