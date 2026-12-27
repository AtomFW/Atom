<?php

declare(strict_types=1);

namespace Tests\Atom\Database;

use Atom\DataBase\ConnectionPool;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConnectionPoolTest extends TestCase
{
    private int $opened = 0;

    public function testFreeConnectionIsUsedAgain(): void
    {
        $pool = new ConnectionPool($this->open(...));
        $first = $pool->take();
        $second = $pool->take();
        self::assertNotSame($first, $second);

        $pool->give($first);
        self::assertSame($first, $pool->take());
        self::assertSame(2, $this->opened);
        self::assertSame(['open' => 2, 'free' => 0, 'waiting' => 0, 'max' => 10], $pool->state());
    }

    public function testConnectionsAreNotKeptWhenThePoolIsOff(): void
    {
        $pool = ConnectionPool::fromConfig($this->open(...), ['on' => false, 'maxConnections' => 1]);
        $pool->give($pool->take());
        self::assertSame(0, $pool->state()['open']);

        $pool->take();
        self::assertSame(2, $this->opened);
    }

    public function testLimitIsKeptAndDroppedConnectionMakesPlace(): void
    {
        $pool = new ConnectionPool($this->open(...), maxConnections: 1, waitTimeoutMs: 10);
        $pool->take();
        try {
            $pool->take();
            self::fail('The second connection should not be opened.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('All 1 database connections', $e->getMessage());
        }
        self::assertSame(0, $pool->state()['waiting']);

        $pool->drop();
        $pool->take();
        self::assertSame(2, $this->opened);
    }

    public function testFailedOpeningDoesNotTakeAPlace(): void
    {
        $isDown = true;
        $pool = new ConnectionPool(function () use (&$isDown): PDO {
            return $isDown ? throw new RuntimeException('down') : $this->open();
        }, maxConnections: 1, waitTimeoutMs: 10);
        try {
            $pool->take();
            self::fail('The failure should be passed on.');
        } catch (RuntimeException $e) {
            self::assertSame('down', $e->getMessage());
        }

        $isDown = false;
        $pool->take();
        self::assertSame(1, $pool->state()['open']);
    }

    public function testFreeConnectionsAreCheckedAfterOneWasLost(): void
    {
        $dead = new class ('sqlite::memory:') extends PDO {
            public bool $isDead = false;

            #[\Override]
            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                return $this->isDead ? throw new \PDOException('gone away') : parent::query($query);
            }
        };
        $ready = [$dead, $this->open()];
        $pool = new ConnectionPool(function () use (&$ready): PDO {
            return \array_shift($ready) ?? $this->open();
        }, minConnections: 5);

        $first = $pool->take();
        $pool->take();
        $pool->give($first);
        $dead->isDead = true;
        $pool->drop(wasLost: true);

        self::assertNotSame($dead, $pool->take());
        self::assertSame(1, $pool->state()['open']);
    }

    private function open(): PDO
    {
        $this->opened++;

        return new PDO('sqlite::memory:');
    }
}
