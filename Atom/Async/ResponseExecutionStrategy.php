<?php

declare(strict_types=1);

namespace Atom\Async;

/**
 * Defines whether the active PHP runtime must execute all work synchronously before returning,
 * or whether it can flush the HTTP response to the client first and execute final code afterwards.
 */
enum ResponseExecutionStrategy: string
{
    /**
     * Runtime cannot detach the client HTTP stream early; deferred tasks must execute immediately
     * (or right before finishing the response).
     */
    case ImmediateOnly = 'immediate_only';

    /**
     * Runtime can send/flush the response payload to the user first (`fastcgi_finish_request()`,
     * `frankenphp_finish_request()`, `litespeed_finish_request()`, or Swoole/OpenSwoole `$response->end()`)
     * and continue executing post-response code without blocking the client.
     */
    case ReturnThenContinue = 'return_then_continue';
}
