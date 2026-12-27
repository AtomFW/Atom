<?php

declare(strict_types=1);

namespace Atom\Cache;

use Atom\Async\Async;

/**
 * Open connections to Redis that nobody uses at the moment.
 *
 * A new connection for every command would use up the ports of the system in about a minute on a busy server.
 */
final class RespConnections
{
    /** Redis or a firewall may close a connection that is idle for long. */
    private const int MAX_IDLE_SECONDS = 30;

    /** @var array<string, list<array{socket: resource, usedAt: int}>> */
    private static array $idle = [];

    private static int $processId = 0;

    /**
     * @return resource|null Null when a new connection is needed
     */
    public static function take(string $server): mixed
    {
        self::forgetConnectionsOfParent();
        $key = self::key($server);
        while (($entry = \array_pop(self::$idle[$key])) !== null) {
            if ($entry['usedAt'] >= \time() - self::MAX_IDLE_SECONDS && self::isOpen($entry['socket'])) {
                return $entry['socket'];
            }
            \fclose($entry['socket']);
        }

        return null;
    }

    /**
     * @param resource $socket Connection with no answer left to read
     */
    public static function giveBack(string $server, mixed $socket): void
    {
        self::forgetConnectionsOfParent();
        $key = self::key($server);
        self::$idle[$key][] = ['socket' => $socket, 'usedAt' => \time()];

        // The last one given back is taken first, so after busy hours the oldest ones wait at the beginning.
        if (self::$idle[$key][0]['usedAt'] < \time() - self::MAX_IDLE_SECONDS) {
            \fclose(\array_shift(self::$idle[$key])['socket']);
        }
    }

    /**
     * A process about to start others must do it, because they would share its connections.
     */
    public static function closeIdle(): void
    {
        foreach (self::$idle as $entries) {
            foreach ($entries as $entry) {
                \fclose($entry['socket']);
            }
        }
        self::$idle = [];
    }

    /**
     * A connection opened in a coroutine does not work outside of it.
     */
    private static function key(string $server): string
    {
        $key = (Async::isInSwooleCoroutine() ? 'coroutine ' : '') . $server;
        self::$idle[$key] ??= [];

        return $key;
    }

    private static function forgetConnectionsOfParent(): void
    {
        $processId = (int) \getmypid();
        if (self::$processId !== $processId) {
            self::closeIdle();
            self::$processId = $processId;
        }
    }

    /**
     * @param resource $socket
     */
    private static function isOpen(mixed $socket): bool
    {
        \stream_set_blocking($socket, false);
        $isOpen = !\feof($socket);
        \stream_set_blocking($socket, true);

        return $isOpen;
    }
}
