<?php

declare(strict_types=1);

namespace Atom\Modules\Queue;

use Atom\Config\Settings;
use Atom\DataBase\Database;
use Atom\Modules\Queue\Driver\DoctrineDriver;
use Atom\Modules\Queue\Driver\MessageDriverInterface;
use Atom\Modules\Queue\Driver\RedisDriver;
use Atom\Server\ServerIdentity;
use Closure;
use SensitiveParameter;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Uri\Rfc3986\Uri;

/**
 * Stateless-friendly task queue manager with lazy driver connections,
 * RFC 3986 DSN parsing, and exponential backoff retry handling.
 *
 * Every message has in `meta` the UUID of the server that added it (`added_by`) and, after a failure, of the one that ran it
 * (`run_by`).
 */
final class QueueManager
{
    private QueueConfig $config;

    /** @var array<string, MessageDriverInterface> */
    private array $drivers = [];

    /** @var array<string, list<callable>> */
    private array $handlers = [];

    /** @var array<string, array<int|string, float>> Time of the next run of every scheduler entry, by driver */
    private array $nextRuns = [];

    private Serializer $serializer;

    /** @var (Closure(\Throwable): void)|null */
    private ?Closure $onFailure;

    /**
     * @param QueueConfig|array<string, mixed> $cfg
     * @param array<string, array<int, callable>|callable> $handlers
     * @param (callable(\Throwable): void)|null $onFailure
     */
    public function __construct(#[SensitiveParameter] QueueConfig|array $cfg, array $handlers = [], ?callable $onFailure = null)
    {
        $this->config = $cfg instanceof QueueConfig ? $cfg : QueueConfig::fromArray($cfg);
        $this->serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);
        $this->onFailure = $onFailure !== null ? $onFailure(...) : null;

        foreach ($handlers as $msgClass => $handlerList) {
            // One handler may also be an array: [$object, 'method'].
            $this->handlers[$msgClass] = \is_callable($handlerList) ? [$handlerList] : \array_values($handlerList);
        }

        foreach ($this->config->drivers as $name => $info) {
            $this->drivers[$name] = $this->createDriverFromDsn($info['dsn'], $info['options'] ?? []);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function createDriverFromDsn(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options = []): MessageDriverInterface
    {
        $settings = Settings::of($options);
        $lower = \strtolower($dsn);
        if (\str_starts_with($lower, 'redis://') || \str_starts_with($lower, 'rediss://')) {
            $uri = new Uri($dsn);
            $host = $uri->getHost() ?? '127.0.0.1';
            $port = $uri->getPort() ?? 6379;
            $path = \trim($uri->getPath(), '/');
            $userInfo = $uri->getUserInfo();
            $password = null;
            if (\is_string($userInfo) && $userInfo !== '') {
                $parts = \explode(':', $userInfo, 2);
                $password = $parts[1] ?? $parts[0];
            }

            $tls = \str_starts_with($lower, 'rediss://');
            $timeout = $settings->float('timeout', 2.5);
            $queueName = $path !== '' ? $path : $settings->string('queue', 'default');

            if (!empty($options['redis']) && $options['redis'] instanceof \Redis) {
                return new RedisDriver($options['redis'], $queueName);
            }

            $factory = static function () use ($host, $port, $password, $tls, $timeout): \Redis {
                $redis = new \Redis();
                $targetHost = $tls ? 'tls://' . $host : $host;
                $redis->connect($targetHost, $port, $timeout);
                if ($password !== null && $password !== '') {
                    $redis->auth($password);
                }
                return $redis;
            };

            return new RedisDriver($factory, $queueName);
        }

        if (\str_starts_with($lower, 'doctrine://') || \str_starts_with($lower, 'mysql://')) {
            $database = $options['pdo'] ?? null;
            if (!$database instanceof \PDO && !$database instanceof Database) {
                throw new \InvalidArgumentException(
                    'Doctrine driver requires a PDO or Database instance passed in options["pdo"] when used outside of Symfony.',
                );
            }

            return new DoctrineDriver($database, $settings->string('table', 'queue_messages'));
        }

        throw new \InvalidArgumentException('Unsupported DSN: ' . $dsn);
    }

    public function getDriver(string $name): MessageDriverInterface
    {
        if (!isset($this->drivers[$name])) {
            throw new \RuntimeException("Driver {$name} not configured.");
        }

        return $this->drivers[$name];
    }

    public function dispatch(TaskInterface $task, string $driver = 'default', bool $prepend = false): string
    {
        $driverObj = $this->getDriver($driver);
        $nowMs = (int) (\microtime(true) * 1000);

        $envelope = [
            'id' => null,
            'class' => $task::class,
            'body' => $this->serializer->normalize($task),
            'attempts' => 0,
            'available_at' => $nowMs,
            'created_at' => $nowMs,
            'meta' => ['added_by' => ServerIdentity::current()->uuid],
        ];

        return $driverObj->saveMessage($envelope, $prepend ? 'prepend' : 'append');
    }

    /**
     * @param (callable(array<string, mixed>): array<string, mixed>)|null $transform
     * @return array<string, string>
     */
    public function transferAll(
        string $from,
        string $to,
        bool $prepend = false,
        ?callable $transform = null,
    ): array {
        $src = $this->getDriver($from);
        $dst = $this->getDriver($to);
        $map = [];

        foreach ($src->listKeys() as $id) {
            $env = $src->getMessage($id);
            if ($env === null) {
                continue;
            }
            $newEnv = $transform !== null ? $transform($env) : $env;
            $newEnv['id'] = null;
            $newId = $dst->saveMessage($newEnv, $prepend ? 'prepend' : 'append');
            $src->remove($id);
            $map[$id] = $newId;
        }

        return $map;
    }

    public function count(string $driver = 'default'): int
    {
        $keys = $this->getDriver($driver)->listKeys();
        if (\is_array($keys)) {
            return \count($keys);
        }

        $n = 0;
        foreach ($keys as $_) {
            $n++;
        }

        return $n;
    }

    public function isDriverOnline(string $driver = 'default'): bool
    {
        return $this->getDriver($driver)->isOnline();
    }

    /**
     * Runs waiting messages. With `limit` it stops after that many messages or when nothing is ready any more.
     *
     * Several workers can share one queue. `lease_ms` (5 minutes by default) must be longer than the longest task,
     * because later another worker may take the message.
     *
     * @param array{sleep_ms?: int, limit?: int, lease_ms?: int} $opts
     */
    public function runWorker(string $driver = 'default', array $opts = []): void
    {
        $sleepMs = \clamp((int) ($opts['sleep_ms'] ?? 200), 0, 60_000);
        $leaseMs = \clamp((int) ($opts['lease_ms'] ?? 300_000), 1_000, 86_400_000);
        $limit = isset($opts['limit']) ? (int) $opts['limit'] : null;
        $processed = 0;
        $driverObj = $this->getDriver($driver);

        while (true) {
            $processedBefore = $processed;

            foreach ($driverObj->listKeys() as $id) {
                $env = $this->takeMessage($driverObj, $id, $leaseMs);
                if ($env === null) {
                    continue;
                }

                $this->processMessage($driverObj, $id, $env);

                $processed++;
                if ($limit !== null && $processed >= $limit) {
                    return;
                }
            }

            $this->processScheduler($driver);

            if ($limit !== null && $processed === $processedBefore) {
                return;
            }

            if ($sleepMs > 0) {
                \usleep($sleepMs * 1000);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function takeMessage(MessageDriverInterface $driver, string $id, int $leaseMs): ?array
    {
        $env = $driver->getMessage($id);
        if ($env === null || Settings::of($env)->int('available_at') > (int) (\microtime(true) * 1000)) {
            return null;
        }

        return $driver->reserve($id, $leaseMs);
    }

    /**
     * @param array<string, mixed> $env
     */
    private function processMessage(MessageDriverInterface $driver, string $id, array $env): void
    {
        try {
            $class = Settings::of($env)->string('class');
            $handlers = $this->handlers[$class] ?? [];
            if ($handlers === []) {
                throw new \RuntimeException("No handler is registered for the task {$class}.");
            }

            $task = $this->serializer->denormalize($env['body'] ?? [], $class);
            foreach ($handlers as $handler) {
                $handler($task);
            }
        } catch (\Throwable $e) {
            $this->retryOrDrop($driver, $id, $env, $e);

            return;
        }

        $driver->remove($id);
    }

    /**
     * @param array<string, mixed> $env
     */
    private function retryOrDrop(MessageDriverInterface $driver, string $id, array $env, \Throwable $e): void
    {
        $env['attempts'] = Settings::of($env)->int('attempts') + 1;
        $meta = \is_array($env['meta'] ?? null) ? $env['meta'] : [];
        $env['meta'] = [...$meta, 'run_by' => ServerIdentity::current()->uuid];
        $rp = $this->config->retryPolicy;

        if ($env['attempts'] > $rp['max_retries']) {
            $driver->remove($id);
            if ($this->onFailure !== null) {
                $servers = "added by the server {$this->serverIn($env, 'added_by')}, run by {$this->serverIn($env, 'run_by')}";
                ($this->onFailure)(new \RuntimeException("Message {$id} ({$servers}) failed permanently: " . $e->getMessage(), 0, $e));
            }

            return;
        }

        $delayMs = (int) \min(86_400_000, $rp['delay_ms'] * ($rp['multiplier'] ** ($env['attempts'] - 1)));
        $env['available_at'] = (int) (\microtime(true) * 1000) + $delayMs;
        $driver->release($env);
    }

    /**
     * @param array<string, mixed> $env
     */
    private function serverIn(array $env, string $role): string
    {
        return Settings::of($env)->section('meta')->string($role, 'unknown');
    }

    /**
     * Adds the messages of the scheduler to the queue: at the start of the worker and then every `expression`
     * (for example `10 seconds`).
     */
    public function processScheduler(string $driver = 'default'): void
    {
        $now = \microtime(true);

        foreach ($this->config->scheduler as $name => $entry) {
            if (($this->nextRuns[$driver][$name] ?? 0.0) > $now) {
                continue;
            }

            $this->nextRuns[$driver][$name] = $now + self::intervalSeconds((string) $entry['expression']);
            $msgClass = $entry['message_class'];
            $message = new $msgClass(...($entry['options']['constructor_args'] ?? []));
            if ($message instanceof TaskInterface) {
                $this->dispatch($message, $driver);
            }
        }
    }

    private static function intervalSeconds(string $expression): int
    {
        $start = new \DateTimeImmutable('@0');
        try {
            $seconds = $start->add(\DateInterval::createFromDateString(\trim($expression)))->getTimestamp();
        } catch (\Exception $e) {
            throw new \InvalidArgumentException("Invalid interval of the scheduler: '{$expression}'.", 0, $e);
        }

        if ($seconds < 1) {
            throw new \InvalidArgumentException("The interval of the scheduler must be at least one second: '{$expression}'.");
        }

        return $seconds;
    }
}
