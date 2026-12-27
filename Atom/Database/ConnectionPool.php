<?php

declare(strict_types=1);

namespace Atom\DataBase;

use Atom\Async\Channel;
use Atom\Async\Exception\AsyncTimeoutException;
use Atom\Config\Settings;
use Closure;
use PDO;
use RuntimeException;
use Throwable;
use Time\Duration;

/**
 * Connections of one worker process of Swoole / OpenSwoole, where many coroutines work at the same time.
 *
 * One connection can serve only one coroutine at a time, so each of them takes its own and gives it back. When all are
 * taken, the next coroutine waits. Settings are in `config/database.php` (`pool`).
 */
final class ConnectionPool
{
    /** @var list<array{pdo: PDO, since: int}> Free connections, the last one was used most recently */
    private array $free = [];

    /** Connections that are free, taken or being opened. */
    private int $size = 0;

    /** @var array<int, Channel> Coroutines waiting for a connection, the longest waiting one is first */
    private array $waiting = [];

    private readonly int $maxConnections;
    private readonly int $minConnections;
    private readonly int $waitTimeoutMs;
    private readonly int $maxIdleSeconds;
    private readonly int $checkAfterSeconds;

    /**
     * @param Closure(): PDO $open
     * @param bool $keepsConnections When `false`, a connection is closed as soon as nobody needs it
     * @param int $minConnections Free connections kept also when they are not used for a long time
     * @param int $checkAfterSeconds A connection unused for this long is checked before it is used again
     */
    public function __construct(
        private readonly Closure $open,
        private readonly bool $keepsConnections = true,
        int $minConnections = 2,
        int $maxConnections = 10,
        int $waitTimeoutMs = 5000,
        int $maxIdleSeconds = 60,
        int $checkAfterSeconds = 30,
    ) {
        $this->maxConnections = \clamp($maxConnections, 1, 10_000);
        $this->minConnections = \clamp($minConnections, 0, $this->maxConnections);
        $this->waitTimeoutMs = \clamp($waitTimeoutMs, 1, 600_000);
        $this->maxIdleSeconds = \max(1, $maxIdleSeconds);
        $this->checkAfterSeconds = \max(0, $checkAfterSeconds);
    }

    /**
     * @param Closure(): PDO $open
     * @param array<string, mixed> $config Entry `pool` of a driver in `config/database.php`
     */
    public static function fromConfig(Closure $open, array $config): self
    {
        $settings = Settings::of($config);

        return new self(
            open: $open,
            keepsConnections: $settings->bool('on', true),
            minConnections: $settings->int('minConnections', 2),
            maxConnections: $settings->int('maxConnections', 10),
            waitTimeoutMs: $settings->int('waitTimeoutMs', 5000),
            maxIdleSeconds: $settings->int('maxIdleTimeSeconds', 60),
            checkAfterSeconds: $settings->int('heartbeatIntervalSeconds', 30),
        );
    }

    /**
     * @throws RuntimeException When no connection became free in time
     */
    public function take(): PDO
    {
        $deadline = \hrtime(true) + $this->waitTimeoutMs * 1_000_000;
        while (true) {
            while (($entry = \array_pop($this->free)) !== null) {
                if ($this->isUsable($entry['pdo'], \time() - $entry['since'])) {
                    return $entry['pdo'];
                }
                $this->size--;
            }

            if ($this->size < $this->maxConnections) {
                return $this->open();
            }

            $pdo = $this->waitForAnother($deadline);
            if ($pdo !== null) {
                return $pdo;
            }
        }
    }

    /**
     * Gives back a connection that works and has no open transaction.
     */
    public function give(PDO $pdo): void
    {
        $next = $this->nextWaiting();
        if ($next !== null) {
            $next->push($pdo);
            return;
        }

        if (!$this->keepsConnections) {
            $this->size--;
            return;
        }

        $this->free[] = ['pdo' => $pdo, 'since' => \time()];
        $this->closeUnused();
    }

    /**
     * Forgets a taken connection that must not be used again.
     *
     * @param bool $wasLost The database closed it, so it probably closed the free ones too and they need checking
     */
    public function drop(bool $wasLost = false): void
    {
        $this->size--;
        if ($wasLost) {
            $checkedBefore = \time() - $this->checkAfterSeconds;
            foreach ($this->free as $index => $entry) {
                $this->free[$index]['since'] = \min($entry['since'], $checkedBefore);
            }
        }
        $this->nextWaiting()?->push(true);
    }

    /**
     * @return array{open: int, free: int, waiting: int, max: int}
     */
    public function state(): array
    {
        return [
            'open' => $this->size,
            'free' => \count($this->free),
            'waiting' => \count($this->waiting),
            'max' => $this->maxConnections,
        ];
    }

    private function open(): PDO
    {
        // Opening lets other coroutines work, so the place is reserved first.
        $this->size++;
        try {
            return ($this->open)();
        } catch (Throwable $e) {
            $this->drop();
            throw $e;
        }
    }

    /**
     * @return PDO|null Null when there is a place for a new connection
     */
    private function waitForAnother(int $deadline): ?PDO
    {
        $channel = new Channel(1);
        $id = \spl_object_id($channel);
        $this->waiting[$id] = $channel;
        try {
            $given = $channel->pop(Duration::fromNanoseconds(\max(1_000_000, $deadline - \hrtime(true))));
        } catch (AsyncTimeoutException) {
            $given = null;
        } finally {
            unset($this->waiting[$id]);
        }

        if ($given === null) {
            throw new RuntimeException(\sprintf(
                'All %d database connections of this worker are in use. Raise DB_POOL_MAX, or call releaseConnection() before a long wait.',
                $this->maxConnections,
            ));
        }

        return $given instanceof PDO ? $given : null;
    }

    private function nextWaiting(): ?Channel
    {
        $id = \array_key_first($this->waiting);
        if ($id === null) {
            return null;
        }

        $channel = $this->waiting[$id];
        unset($this->waiting[$id]);

        return $channel;
    }

    private function isUsable(PDO $pdo, int $unusedSeconds): bool
    {
        if ($unusedSeconds > $this->maxIdleSeconds && $this->size > $this->minConnections) {
            return false;
        }
        if ($unusedSeconds < $this->checkAfterSeconds) {
            return true;
        }

        try {
            $query = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'oci' ? 'SELECT 1 FROM DUAL' : 'SELECT 1';

            return $pdo->query($query) !== false;
        } catch (Throwable) {
            // The database closed it, for example after `wait_timeout` or a restart.
            return false;
        }
    }

    private function closeUnused(): void
    {
        $oldest = \time() - $this->maxIdleSeconds;
        while ($this->size > $this->minConnections && $this->free !== [] && $this->free[0]['since'] < $oldest) {
            \array_shift($this->free);
            $this->size--;
        }
    }
}
