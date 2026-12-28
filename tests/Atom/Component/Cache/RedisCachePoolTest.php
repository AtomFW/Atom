<?php

declare(strict_types=1);

namespace Tests\Atom\Component\Cache;

use Atom\Component\Cache\RedisCachePool;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RedisException;
use RuntimeException;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

final class RedisCachePoolTest extends TestCase
{
    public function testOneConnectionIsNeverUsedTwiceAtTheSameTime(): void
    {
        $made = 0;
        $pool = new RedisCachePool(static function () use (&$made): AdapterInterface {
            $made++;

            return new TagAwareAdapter(new ArrayAdapter());
        }, static fn(): null => null);

        $pool->using(static function (AdapterInterface $first) use ($pool): void {
            $pool->using(static fn(AdapterInterface $second): null => self::assertNotSame($first, $second));
        });
        self::assertSame(2, $made);

        $pool->getItem('a');
        self::assertSame(2, $made, 'A returned connection is used again.');

        $pool->releaseConnections();
        $pool->getItem('a');
        self::assertSame(3, $made);
    }

    public function testValuesAndTagsAreSaved(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $pool = new RedisCachePool(static fn(): AdapterInterface => $cache, static fn(): null => null);

        $pool->save($pool->getItem('a')->set(1)->tag('letters'));
        $pool->saveDeferred($pool->getItem('b')->set(2));
        self::assertSame([1, 2], \array_values(\array_map(static fn($item): mixed => $item->get(), [...$pool->getItems(['a', 'b'])])));

        $pool->invalidateTags(['letters']);
        self::assertFalse($pool->hasItem('a'));
        self::assertTrue($pool->hasItem('b'));
        self::assertTrue($pool->deleteItem('b'));
        self::assertFalse($pool->hasItem('b'));
    }

    public function testConnectionThatFailedOnlyInTheLogIsReplaced(): void
    {
        /** @var list<LoggerInterface> $logs */
        $logs = [];
        $told = [];
        $pool = new RedisCachePool(static function (LoggerInterface $log) use (&$logs): AdapterInterface {
            $logs[] = $log;

            return new TagAwareAdapter(new ArrayAdapter());
        }, static function (\Throwable $e) use (&$told): void {
            $told[] = $e->getMessage();
        });

        $pool->using(static fn(): null => $logs[0]->warning('A value cannot be saved.', ['exception' => new RuntimeException('Not about Redis.')]));
        $pool->getItem('a');
        self::assertCount(1, $logs, 'The connection still works.');

        $pool->using(static fn(): null => $logs[0]->warning('Failed to fetch items.', ['exception' => new RedisException('went away')]));
        self::assertSame(['went away'], $told);

        $pool->save($pool->getItem('a')->set(1));
        self::assertTrue($pool->hasItem('a'));
        self::assertCount(2, $logs, 'One new connection is used from now on.');
        self::assertSame(['went away'], $told);
    }

    public function testBrokenConnectionIsNotUsedAgainAndTheCacheIsThenEmpty(): void
    {
        $isWorking = true;
        $failures = 0;
        $pool = new RedisCachePool(static function () use (&$isWorking): AdapterInterface {
            return $isWorking ? new TagAwareAdapter(new ArrayAdapter()) : throw new RuntimeException('Redis is away.');
        }, static function () use (&$failures): void {
            $failures++;
        });

        try {
            $pool->using(static fn(): never => throw new RuntimeException('Connection lost.'));
        } catch (RuntimeException $e) {
            self::assertSame('Connection lost.', $e->getMessage());
        }
        $isWorking = false;

        self::assertFalse($pool->getItem('a')->isHit());
        self::assertFalse($pool->getItem('a')->isHit());
        self::assertSame(1, $failures, 'For a few seconds it does not try to connect again.');
    }
}
