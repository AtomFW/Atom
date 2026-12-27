<?php

declare(strict_types=1);

namespace Tests\Atom\Cache;

use Atom\Cache\RespRedisAdapter;
use PHPUnit\Framework\TestCase;

/**
 * The server is a small script in another process: it keeps values of SET and GET, and does not answer to `silent`. PUBLISH gives the number
 * of connections made so far, HSET closes the connection after the answer.
 */
final class RespRedisAdapterTest extends TestCase
{
    private const string SERVER = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $values = [];
        $connections = 0;
        while ($client = @stream_socket_accept($server, 20)) {
            $connections++;
            while (($head = fgets($client)) !== false) {
                $arguments = [];
                for ($i = (int) substr($head, 1); $i > 0; $i--) {
                    $length = (int) substr((string) fgets($client), 1);
                    $arguments[] = substr((string) stream_get_contents($client, $length + 2), 0, $length);
                }
                if (($arguments[1] ?? '') === 't:silent') {
                    usleep(600000);
                    break;
                }
                if ($arguments[0] === 'SET') {
                    $values[$arguments[1]] = $arguments[2];
                }
                $value = $values[$arguments[1] ?? ''] ?? null;
                fwrite($client, match ($arguments[0]) {
                    'PING' => "+PONG\r\n",
                    'SET' => "+OK\r\n",
                    'GET' => $value === null ? "$-1\r\n" : '$' . strlen($value) . "\r\n{$value}\r\n",
                    'PUBLISH' => ':' . $connections . "\r\n",
                    'HSET' => ":1\r\n",
                    'LRANGE' => "*2\r\n$1\r\na\r\n$2\r\nbc\r\n",
                    default => "-ERR unknown\r\n",
                });
                if ($arguments[0] === 'HSET') {
                    break;
                }
            }
            fclose($client);
        }
        PHP;

    /** @var resource|null */
    private $process = null;
    private int $port = 0;

    protected function setUp(): void
    {
        $process = \proc_open([\PHP_BINARY, '-r', self::SERVER], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->process = $process;
        $this->port = (int) \substr((string) \strrchr(\trim((string) \fgets($pipes[1])), ':'), 1);
    }

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            \proc_terminate($this->process);
            \proc_close($this->process);
        }
    }

    public function testConnectionIsUsedAgainAndReplacedWhenRedisClosesIt(): void
    {
        $redis = $this->redis();
        for ($i = 0; $i < 20; $i++) {
            self::assertTrue($redis->set("key{$i}", (string) $i));
        }
        self::assertSame(1, $redis->publish('connections', ''));

        self::assertTrue($redis->hSet('hash', 'field', 'closes the connection'));
        self::assertSame('7', $redis->get('key7'));
        self::assertSame(2, $redis->publish('connections', ''));
        self::assertSame('7', $this->redis()->get('key7'));
        self::assertSame(2, $redis->publish('connections', ''), 'Another object uses the same connection.');
    }

    public function testValuesOfAnySizeAreStoredAndRead(): void
    {
        $redis = $this->redis();
        self::assertTrue($redis->isAvailable());

        $long = \random_bytes(300_000) . "\r\n";
        self::assertTrue($redis->set('long', $long));
        self::assertSame($long, $redis->get('long'));
        self::assertTrue($redis->set('empty', ''));
        self::assertSame('', $redis->get('empty'));
        self::assertNull($redis->get('missing'));
        self::assertSame(['a', 'bc'], $redis->lRange('list'));
        self::assertSame(0, $redis->del('refused'));
    }

    public function testServerThatDoesNotAnswerIsNotWaitedForLong(): void
    {
        $start = \hrtime(true);
        self::assertNull($this->redis()->get('silent'));
        self::assertLessThan(550, (\hrtime(true) - $start) / 1_000_000);
    }

    private function redis(): RespRedisAdapter
    {
        return new RespRedisAdapter(['host' => '127.0.0.1', 'port' => $this->port, 'prefix' => 't:', 'timeoutMs' => 2000, 'readTimeoutMs' => 200]);
    }
}
