<?php

declare(strict_types=1);

namespace Atom\Cache;

use Atom\Async\Async;
use Atom\Async\Semaphore;
use Atom\Cache\Contract\RedisAdapterInterface;
use Atom\Config\Settings;
use Override;
use SensitiveParameter;
use Throwable;
use Time\Duration;

/**
 * Ultra-lightweight Redis adapter supporting BOTH native `ext-redis` (`\Redis`) when installed
 * AND a pure PHP RESP2 TCP socket client with time limits.
 *
 * The socket waits by itself, because Swoole / OpenSwoole can then serve other coroutines in the meantime; its sockets
 * do not work with `\Io\Poll\Context`.
 */
final class RespRedisAdapter implements RedisAdapterInterface
{
    /** Connections used at the same time in one worker, because the number of open files is limited */
    private const int MAX_CONNECTIONS = 64;
    private const int WAIT_SECONDS = 15;

    private const string ERROR_REPLY = 'Redis error: ';

    /** Commands that must not be sent again when it is not known whether Redis has done them */
    private const array ONCE = ['INCR', 'RPUSH', 'LPOP', 'GETDEL', 'PUBLISH'];

    private static ?Semaphore $turns = null;

    private string $host;
    private int $port;
    private ?string $username;
    private ?string $password;
    private int $database;
    private string $prefix;
    private Duration $connectTimeout;
    private Duration $ioTimeout;
    private bool $enabled;

    /** Everything that makes two connections different, without a readable password */
    private string $server;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        #[SensitiveParameter]
        array $config = [],
    ) {
        $settings = Settings::of($config);
        $this->enabled = $settings->bool('on', true);
        $this->host = $settings->string('host', '127.0.0.1');
        $this->port = \clamp($settings->int('port', 6379), 1, 65535);
        $this->username = isset($config['username']) && \is_string($config['username']) && $config['username'] !== ''
            ? $config['username']
            : null;
        $this->password = isset($config['password']) && \is_string($config['password']) && $config['password'] !== ''
            ? $config['password']
            : null;
        $this->database = \clamp($settings->int('database'), 0, 64);
        $this->prefix = $settings->string('prefix', 'atom:');
        $this->server = \hash('sha256', \implode("\0", [$this->host, $this->port, $this->username, $this->password, $this->database]));
        // `config/cache.php` gives these times in seconds, the other files in milliseconds.
        $connectMs = \clamp($settings->int('timeoutMs', (int) (1000 * $settings->float('timeout', 0.4))), 25, 30_000);
        $readMs = \clamp($settings->int('readTimeoutMs', isset($config['readTimeout']) ? (int) (1000 * $settings->float('readTimeout')) : $connectMs), 25, 30_000);
        $this->connectTimeout = Duration::fromMilliseconds($connectMs);
        $this->ioTimeout = Duration::fromMilliseconds($readMs);
    }

    #[Override]
    public function isAvailable(): bool
    {
        if (!$this->enabled) {
            return false;
        }

        try {
            $pong = $this->executeCommand(['PING']);
            return $pong === 'PONG' || $pong === '+PONG' || $pong === true;
        } catch (Throwable) {
            return false;
        }
    }

    #[Override]
    public function getDriverName(): string
    {
        return \extension_loaded('redis') && \class_exists(\Redis::class) ? 'ext-redis' : 'resp-socket';
    }

    #[Override]
    public function get(string $key): ?string
    {
        try {
            $res = $this->executeCommand(['GET', $this->prefixed($key)]);
            return \is_string($res) ? $res : null;
        } catch (Throwable) {
            return null;
        }
    }

    #[Override]
    public function set(string $key, string $value, ?int $ttlSeconds = null): bool
    {
        try {
            $cmd = $ttlSeconds !== null && $ttlSeconds > 0
                ? ['SET', $this->prefixed($key), $value, 'EX', (string) $ttlSeconds]
                : ['SET', $this->prefixed($key), $value];
            $res = $this->executeCommand($cmd);
            return $res === 'OK' || $res === true;
        } catch (Throwable) {
            return false;
        }
    }

    #[Override]
    public function setNx(string $key, string $value, int $ttlSeconds): bool
    {
        try {
            $safeTtl = \clamp($ttlSeconds, 1, 86_400 * 365);
            $res = $this->executeCommand(['SET', $this->prefixed($key), $value, 'EX', (string) $safeTtl, 'NX']);
            return $res === 'OK' || $res === true;
        } catch (Throwable) {
            return false;
        }
    }

    #[Override]
    public function getDel(string $key): ?string
    {
        try {
            $res = $this->executeCommand(['GETDEL', $this->prefixed($key)]);
            return \is_string($res) ? $res : null;
        } catch (Throwable) {
            return null;
        }
    }

    #[Override]
    public function del(string ...$keys): int
    {
        if ($keys === []) {
            return 0;
        }

        try {
            $prefixedKeys = \array_map($this->prefixed(...), \array_values($keys));
            $res = $this->executeCommand(['DEL', ...$prefixedKeys]);
            return \is_int($res) ? $res : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    #[Override]
    public function incr(string $key, ?int $ttlSeconds = null): int
    {
        try {
            $k = $this->prefixed($key);
            $val = self::number($this->executeCommand(['INCR', $k]));
            if ($ttlSeconds !== null && $ttlSeconds > 0 && $val === 1) {
                $this->executeCommand(['EXPIRE', $k, (string) $ttlSeconds]);
            }
            return $val;
        } catch (Throwable) {
            return 0;
        }
    }

    #[Override]
    public function rPush(string $key, string $value, int $maxLength = 0): int
    {
        try {
            $k = $this->prefixed($key);
            $len = self::number($this->executeCommand(['RPUSH', $k, $value]));
            if ($maxLength > 0 && $len > $maxLength) {
                $this->executeCommand(['LTRIM', $k, (string) (-$maxLength), '-1']);
                return $maxLength;
            }
            return $len;
        } catch (Throwable) {
            return 0;
        }
    }

    #[Override]
    public function lPop(string $key): ?string
    {
        try {
            $res = $this->executeCommand(['LPOP', $this->prefixed($key)]);
            return \is_string($res) ? $res : null;
        } catch (Throwable) {
            return null;
        }
    }

    #[Override]
    public function lRange(string $key, int $start = 0, int $stop = -1): array
    {
        try {
            $res = $this->executeCommand(['LRANGE', $this->prefixed($key), (string) $start, (string) $stop]);
            if (!\is_array($res)) {
                return [];
            }

            return Settings::texts($res);
        } catch (Throwable) {
            return [];
        }
    }

    #[Override]
    public function hSet(string $hashKey, string $field, string $value): bool
    {
        try {
            $res = $this->executeCommand(['HSET', $this->prefixed($hashKey), $field, $value]);
            return \is_int($res) || $res === true;
        } catch (Throwable) {
            return false;
        }
    }

    #[Override]
    public function hGet(string $hashKey, string $field): ?string
    {
        try {
            $res = $this->executeCommand(['HGET', $this->prefixed($hashKey), $field]);
            return \is_string($res) ? $res : null;
        } catch (Throwable) {
            return null;
        }
    }

    #[Override]
    public function hGetAll(string $hashKey): array
    {
        try {
            $res = $this->executeCommand(['HGETALL', $this->prefixed($hashKey)]);
            if (!\is_array($res)) {
                return [];
            }

            $texts = Settings::texts($res);
            if (!\array_is_list($res)) {
                return \array_combine(\array_map(\strval(...), \array_keys($res)), $texts);
            }

            $out = [];
            $total = \count($texts);
            for ($i = 0; $i + 1 < $total; $i += 2) {
                $out[$texts[$i]] = $texts[$i + 1];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    #[Override]
    public function hDel(string $hashKey, string ...$fields): int
    {
        if ($fields === []) {
            return 0;
        }

        try {
            $res = $this->executeCommand(['HDEL', $this->prefixed($hashKey), ...\array_values($fields)]);
            return \is_int($res) ? $res : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    #[Override]
    public function publish(string $channel, string $payload): int
    {
        try {
            $res = $this->executeCommand(['PUBLISH', $this->prefixed($channel), $payload]);
            return \is_int($res) ? $res : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    private function prefixed(string $key): string
    {
        return $this->prefix !== '' && !\str_starts_with($key, $this->prefix)
            ? $this->prefix . $key
            : $key;
    }

    private static function number(mixed $reply): int
    {
        return \is_int($reply) ? $reply : throw new \RuntimeException('Redis gave an answer that is not a number.');
    }

    /**
     * Executes a single RESP2 command over a TCP stream.
     *
     * @param list<string> $args
     */
    private function executeCommand(array $args): mixed
    {
        if (!$this->enabled) {
            throw new \RuntimeException('Redis adapter is disabled.');
        }

        if (!Async::isInSwooleCoroutine()) {
            return $this->sendCommand($args);
        }

        self::$turns ??= new Semaphore(self::MAX_CONNECTIONS);

        return self::$turns->run(fn(): mixed => $this->sendCommand($args), Duration::fromSeconds(self::WAIT_SECONDS));
    }

    /**
     * @param list<string> $args
     */
    private function sendCommand(array $args): mixed
    {
        $used = RespConnections::take($this->server);
        if ($used !== null) {
            try {
                return $this->sendOver($used, $args);
            } catch (\RuntimeException $e) {
                // Redis may have been restarted since the last command. An answer with an error is not a broken connection.
                if (\in_array($args[0], self::ONCE, true) || \in_array('NX', $args, true) || \str_starts_with($e->getMessage(), self::ERROR_REPLY)) {
                    throw $e;
                }
            }
        }

        return $this->sendOver($this->connect(), $args);
    }

    /**
     * @param resource $socket
     * @param list<string> $args
     */
    private function sendOver(mixed $socket, array $args): mixed
    {
        $isReusable = false;
        try {
            \stream_set_timeout($socket, $this->ioTimeout->seconds, \intdiv($this->ioTimeout->nanoseconds, 1000));
            $reply = $this->sendAndReadResp($socket, $args);
            $isReusable = true;

            return $reply;
        } finally {
            // After a failure an answer may still come and would be taken for the answer to the next command.
            $isReusable ? RespConnections::giveBack($this->server, $socket) : \fclose($socket);
        }
    }

    /**
     * @return resource
     */
    private function connect(): mixed
    {
        $timeoutFloat = $this->connectTimeout->seconds + ($this->connectTimeout->nanoseconds / 1_000_000_000);
        $errNo = 0;
        $errStr = '';

        \set_error_handler(static fn(): bool => true);
        try {
            $socket = \stream_socket_client(
                "tcp://{$this->host}:{$this->port}",
                $errNo,
                $errStr,
                $timeoutFloat,
                \STREAM_CLIENT_CONNECT,
            );
        } finally {
            \restore_error_handler();
        }

        if (!\is_resource($socket)) {
            throw new \RuntimeException("Redis connection failed ({$errNo}): {$errStr}");
        }

        try {
            \stream_set_blocking($socket, true);
            \stream_set_timeout($socket, $this->ioTimeout->seconds, \intdiv($this->ioTimeout->nanoseconds, 1000));

            if ($this->password !== null) {
                $authArgs = $this->username !== null
                    ? ['AUTH', $this->username, $this->password]
                    : ['AUTH', $this->password];
                $this->sendAndReadResp($socket, $authArgs);
            }

            if ($this->database > 0) {
                $this->sendAndReadResp($socket, ['SELECT', (string) $this->database]);
            }
        } catch (\RuntimeException $e) {
            \fclose($socket);

            throw $e;
        }

        return $socket;
    }

    /**
     * @param resource $socket
     * @param list<string> $args
     */
    private function sendAndReadResp(mixed $socket, array $args): mixed
    {
        $frame = '*' . \count($args) . "\r\n";
        foreach ($args as $arg) {
            $frame .= '$' . \strlen($arg) . "\r\n" . $arg . "\r\n";
        }

        $written = 0;
        $total = \strlen($frame);
        while ($written < $total) {
            $chunk = \fwrite($socket, \substr($frame, $written));
            if ($chunk === false || $chunk === 0) {
                throw new \RuntimeException('Redis socket write failed.');
            }
            $written += $chunk;
        }

        return $this->readRespValue($socket);
    }

    /**
     * @param resource $socket
     */
    private function readRespValue(mixed $socket): mixed
    {
        $line = $this->readLine($socket);
        if ($line === '') {
            throw new \RuntimeException('Empty RESP reply from Redis.');
        }

        $prefix = $line[0];
        $payload = \substr($line, 1);

        return match ($prefix) {
            '+' => $payload,
            '-' => throw new \RuntimeException(self::ERROR_REPLY . $payload),
            ':' => (int) $payload,
            '$' => $this->readBulkString($socket, (int) $payload),
            '*' => $this->readArrayReply($socket, (int) $payload),
            default => $line,
        };
    }

    /**
     * @param resource $socket
     */
    private function readBulkString(mixed $socket, int $length): ?string
    {
        if ($length < 0) {
            return null;
        }

        $remaining = $length + 2;
        $buffer = '';
        while (\strlen($buffer) < $remaining) {
            $chunk = \fread($socket, \max(1, $remaining - \strlen($buffer)));
            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('Redis closed the connection or timed out while sending a value.');
            }
            $buffer .= $chunk;
        }

        return \substr($buffer, 0, $length);
    }

    /**
     * @param resource $socket
     * @return list<mixed>|null
     */
    private function readArrayReply(mixed $socket, int $count): ?array
    {
        if ($count < 0) {
            return null;
        }

        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = $this->readRespValue($socket);
        }

        return $items;
    }

    /**
     * @param resource $socket
     */
    private function readLine(mixed $socket): string
    {
        $line = '';
        while (!\str_ends_with($line, "\r\n")) {
            $part = \fgets($socket, 4096);
            if ($part === false || $part === '') {
                throw new \RuntimeException('Redis closed the connection or timed out.');
            }
            $line .= $part;
        }

        return \substr($line, 0, -2);
    }
}
