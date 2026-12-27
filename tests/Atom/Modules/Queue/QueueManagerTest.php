<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Queue;

use Atom\Modules\Queue\Driver\MessageDriverInterface;
use Atom\Modules\Queue\Driver\RedisDriver;
use Atom\Modules\Queue\QueueManager;
use Atom\Modules\Queue\TaskInterface;
use Atom\Server\ServerIdentity;
use PHPUnit\Framework\TestCase;


final class QueueManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists('Redis')) {
            $this->markTestSkipped('ext-redis is required for QueueManager tests.');
        }
    }
    private function makeConfig(array $overrides = []): array
    {
        $base = [
            'drivers' => [
                'default' => [
                    'dsn' => 'redis://localhost/queue', // not used; we inject fake afterwards
                    'options' => [],
                ],
                'b' => [
                    'dsn' => 'redis://localhost/b',
                    'options' => [],
                ],
            ],
            'retryPolicy' => [
                'max_retries' => 3,
                'delay_ms' => 10,
                'multiplier' => 2.0,
            ],
            'scheduler' => [],
        ];
        return array_replace_recursive($base, $overrides);
    }

    private function injectDriver(QueueManager $qm, string $name, MessageDriverInterface $driver): void
    {
        // Use reflection to replace private drivers for tests
        $ref = new \ReflectionClass($qm);
        $prop = $ref->getProperty('drivers');
        $drivers = $prop->getValue($qm);
        $drivers[$name] = $driver;
        $prop->setValue($qm, $drivers);
    }

    /**
     * Test dispatch stores envelope and count increments.
     */
    public function testDispatchStoresEnvelopeAndCountIncrements(): void
    {
        $qm = new QueueManager($this->makeConfig());
        $fake = new InMemoryDriver();
        $this->injectDriver($qm, 'default', $fake);

        $id = $qm->dispatch(new DummyTask('A'));
        $this->assertNotEmpty($id);
        $this->assertSame(1, $qm->count('default'));

        $env = $fake->getMessage($id);
        $this->assertIsArray($env);
        $this->assertSame(DummyTask::class, $env['class']);
        $this->assertSame(0, $env['attempts']);
    }

    /**
     * Test run worker processes ready message and removes it.
     */
    public function testRunWorkerProcessesReadyMessageAndRemovesIt(): void
    {
        $handled = [];
        $handlers = [
            DummyTask::class => [function (DummyTask $t) use (&$handled) { $handled[] = $t->name; }],
        ];
        $qm = new QueueManager($this->makeConfig(), $handlers);
        $fake = new InMemoryDriver();
        $this->injectDriver($qm, 'default', $fake);

        $qm->dispatch(new DummyTask('B'));
        $this->assertSame(1, $qm->count());

        $qm->runWorker('default', ['sleep_ms' => 0, 'limit' => 1]);

        $this->assertSame(['B'], $handled);
        $this->assertSame(0, $qm->count());
    }

    /**
     * Test delayed messages are skipped until available.
     */
    public function testDelayedMessagesAreSkippedUntilAvailable(): void
    {
        $handled = [];
        $handlers = [
            DummyTask::class => [function (DummyTask $t) use (&$handled) { $handled[] = $t->name; }],
        ];
        $qm = new QueueManager($this->makeConfig(), $handlers);
        $fake = new InMemoryDriver();
        $this->injectDriver($qm, 'default', $fake);

        // Manually insert an envelope with future available_at
        $now = (int) (microtime(true) * 1000);
        $id = $fake->saveMessage([
            'id' => null,
            'class' => DummyTask::class,
            'body' => ['name' => 'C'],
            'attempts' => 0,
            'available_at' => $now + 100000, // far future
            'created_at' => $now,
            'meta' => [],
        ]);

        $qm->runWorker('default', ['sleep_ms' => 0, 'limit' => 1]);

        $this->assertSame([], $handled, 'Delayed message should not be processed');
        $this->assertNotNull($fake->getMessage($id), 'Message should remain in queue');
    }

    /**
     * Test retry policy applies exponential backoff and eventually removes.
     */
    public function testRetryPolicyAppliesExponentialBackoffAndEventuallyRemoves(): void
    {
        $attempts = 0;
        $handlers = [
            DummyTask::class => [function (DummyTask $t) use (&$attempts) { $attempts++; throw new \RuntimeException('fail'); }],
        ];
        $qm = new QueueManager($this->makeConfig([
            'retryPolicy' => [
                'max_retries' => 2,
                'delay_ms' => 1,
                'multiplier' => 2.0,
            ],
        ]), $handlers);
        $fake = new InMemoryDriver();
        $this->injectDriver($qm, 'default', $fake);

        $id = $qm->dispatch(new DummyTask('D'));
        // process attempt 1 -> requeued
        $qm->runWorker('default', ['sleep_ms' => 0, 'limit' => 1]);
        $env1 = current($fake->dumpEnvelopes());
        $this->assertGreaterThan((int)(microtime(true)*1000)-1, $env1['available_at']);
        $this->assertSame(1, $env1['attempts']);
        $server = ServerIdentity::current()->uuid;
        $this->assertSame(['added_by' => $server, 'run_by' => $server], $env1['meta']);

        // force availability now, then process again (attempt 2 -> requeued or removed depending on policy)
        $env1['available_at'] = (int) (microtime(true) * 1000) - 1;
        $fake->clearAndReplace([$env1]);
        $qm->runWorker('default', ['sleep_ms' => 0, 'limit' => 1]);
        $env2 = current($fake->dumpEnvelopes());
        $this->assertSame(2, $env2['attempts']);

        // next run should exceed max_retries and remove permanently
        $env2['available_at'] = (int) (microtime(true) * 1000) - 1;
        $fake->clearAndReplace([$env2]);
        $qm->runWorker('default', ['sleep_ms' => 0, 'limit' => 1]);

        $this->assertSame(0, $qm->count(), 'Message should be removed after exceeding max retries');
        $this->assertSame(3, $attempts, 'Handler should be invoked for each attempt including the final one');
    }

    public function testDelayedMessageDoesNotStopTheReadyOnes(): void
    {
        $handled = [];
        $qm = new QueueManager($this->makeConfig(), [
            DummyTask::class => function (DummyTask $t) use (&$handled) { $handled[] = $t->name; },
        ]);
        $fake = new InMemoryDriver();
        $this->injectDriver($qm, 'default', $fake);
        $fake->saveMessage(['class' => DummyTask::class, 'body' => ['name' => 'later'], 'available_at' => PHP_INT_MAX]);
        $qm->dispatch(new DummyTask('now'));

        $qm->runWorker('default', ['sleep_ms' => 0, 'limit' => 5]);

        $this->assertSame(['now'], $handled);
        $this->assertSame(1, $qm->count());
    }

    public function testMessageWithoutAHandlerOrClassIsReportedInsteadOfLost(): void
    {
        $failures = [];
        $qm = new QueueManager(
            $this->makeConfig(['retryPolicy' => ['max_retries' => 0]]),
            ['App\\Removed' => static fn() => null],
            static function (\Throwable $e) use (&$failures): void { $failures[] = $e->getMessage(); },
        );
        $fake = new InMemoryDriver();
        $this->injectDriver($qm, 'default', $fake);
        $qm->dispatch(new DummyTask('nobody'));
        $fake->saveMessage(['class' => 'App\\Removed', 'body' => [], 'available_at' => 0]);

        $qm->runWorker('default', ['sleep_ms' => 0, 'limit' => 2]);

        $this->assertCount(2, $failures);
        $this->assertStringContainsString('No handler is registered', $failures[0]);
        $server = ServerIdentity::current()->uuid;
        $this->assertStringContainsString("added by the server {$server}, run by {$server}", $failures[0]);
        $this->assertStringContainsString("added by the server unknown, run by {$server}", $failures[1]);
    }

    public function testSchedulerKeepsTheInterval(): void
    {
        $qm = new QueueManager($this->makeConfig(['scheduler' => [
            ['message_class' => DummyTask::class, 'expression' => '10 minutes'],
        ]]));
        $this->injectDriver($qm, 'default', new InMemoryDriver());

        $qm->processScheduler();
        $qm->processScheduler();
        $this->assertSame(1, $qm->count());
    }

    public function testRedisGivesOneMessageToOneWorker(): void
    {
        $redis = new \Redis();
        try {
            $redis->connect('127.0.0.1', 6379, 0.3);
            $redis->select(15);
        } catch (\RedisException) {
            $this->markTestSkipped('This test needs a local Redis server.');
        }

        $queue = 'atom-test-' . bin2hex(random_bytes(4));
        $first = new RedisDriver($redis, $queue);
        $second = new RedisDriver($redis, $queue);
        $id = $first->saveMessage(['class' => DummyTask::class, 'body' => [], 'attempts' => 0, 'available_at' => 5]);

        $message = $first->reserve($id, 60_000);
        $this->assertNotNull($message);
        $this->assertNull($second->reserve($id, 60_000));
        $first->release(['attempts' => 1] + $message);
        $this->assertSame(1, $second->reserve($id, 30)['attempts'] ?? null);
        usleep(60_000);
        $this->assertNotNull($first->reserve($id, 60_000), 'A message of a stopped worker comes back');
        $second->release($message);
        $this->assertNull($second->reserve($id, 60_000), 'A late worker does not remove the lock of another one');
        $this->assertSame([$id], $first->listKeys());

        $first->remove($id);
        $this->assertSame([], $redis->keys("queue:{$queue}:*"));
    }

    /**
     * Test transfer all moves messages between drivers with optional transform.
     */
    public function testTransferAllMovesMessagesBetweenDriversWithOptionalTransform(): void
    {
        $qm = new QueueManager($this->makeConfig());
        $a = new InMemoryDriver();
        $b = new InMemoryDriver();
        $this->injectDriver($qm, 'default', $a);
        $this->injectDriver($qm, 'b', $b);

        $id1 = $a->saveMessage([
            'id' => null,
            'class' => DummyTask::class,
            'body' => ['name' => 'X'],
            'attempts' => 0,
            'available_at' => (int)(microtime(true)*1000) - 1,
            'created_at' => (int)(microtime(true)*1000) - 1,
            'meta' => [],
        ]);

        $map = $qm->transferAll('default', 'b', false, function(array $env){ $env['body']['name'] = 'Y'; return $env; });
        $this->assertArrayHasKey($id1, $map);
        $copied = $b->getMessage($map[$id1]);
        $this->assertSame('Y', $copied['body']['name']);
    }
}

// ---------------------------------
// Helpers for tests
// ---------------------------------

final class InMemoryDriver implements MessageDriverInterface
{
    /** @var array<string,array> */
    private array $store = [];
    /** @var list<string> */
    private array $order = [];

    public function listKeys(): iterable { return $this->order; }

    public function getMessage(string $key): ?array { return $this->store[$key] ?? null; }

    public function saveMessage(array $envelope, string $position = 'append'): string
    {
        $id = $envelope['id'] ?? bin2hex(random_bytes(6));
        $envelope['id'] = $id;
        $this->store[$id] = $envelope;
        if ($position === 'prepend') { array_unshift($this->order, $id); }
        else { $this->order[] = $id; }
        return $id;
    }

    public function remove(string $key): bool
    {
        unset($this->store[$key]);
        $this->order = array_values(array_filter($this->order, fn($k) => $k !== $key));
        return true;
    }

    public function reserve(string $key, int $leaseMs): ?array { return $this->getMessage($key); }

    public function release(array $envelope): void { $this->store[$envelope['id']] = $envelope; }

    public function isOnline(): bool { return true; }

    /** @return list<array> */
    public function dumpEnvelopes(): array { return array_values($this->store); }

    /** @param list<array> $envs */
    public function clearAndReplace(array $envs): void
    {
        $this->store = [];
        $this->order = [];
        foreach ($envs as $e) { $this->saveMessage($e, 'append'); }
    }
}

final class DummyTask implements TaskInterface
{
    public string $name;
    public function __construct(string $name = 'n') { $this->name = $name; }
}
