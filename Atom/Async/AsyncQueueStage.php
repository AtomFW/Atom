<?php

declare(strict_types=1);

namespace Atom\Async;

/**
 * Defines when a queued asynchronous event should be executed during the request/process lifecycle.
 */
enum AsyncQueueStage: string
{
    /**
     * Executes asynchronously after the specified `\Time\Duration` delay (or immediately on the async loop)
     * and resolves a `Future<T>` whose return value can be awaited directly by application code.
     */
    case Timed = 'timed';

    /**
     * Executes asynchronously at the end of request processing, right BEFORE headers and body are sent to the user.
     */
    case BeforeResponse = 'before_response';

    /**
     * Executes asynchronously immediately AFTER the response is flushed/sent to the user when PHP allows
     * (`fastcgi_finish_request()`, FrankenPHP, LiteSpeed, or Swoole/OpenSwoole `$response->end()`),
     * falling back safely to pre-response / shutdown execution when the runtime is `ImmediateOnly`.
     */
    case AfterResponse = 'after_response';
}
