<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\VisitorStats;

use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\HttpFoundation\Request;
use Atom\Log\T4LOG;
use Atom\Modules\VisitorStats\ConnectionSaving;
use Atom\Server\ServerIdentity;
use Atom\Types\Point;
use PHPUnit\Framework\TestCase;

/**
 * The row of a visitor in the table `connections`. Writing to real databases is checked in `CoreStorageTest`.
 */
final class ConnectionSavingTest extends TestCase
{
    private ServerIdentity $server;

    protected function setUp(): void
    {
        DateTime::setMacro();
        $this->server = ServerIdentity::ofProject(\sys_get_temp_dir(), '01a0b0c0-d0e0-7f00-8a10-203040506070');
    }

    public function testConnectionIsOneRowWithTheServerAndThePlace(): void
    {
        $database = $this->createMock(Database::class);
        $database->expects($this->once())
            ->method('insertRow')
            ->with(
                'connections',
                self::callback(fn(array $row): bool => $row['ip'] === \inet_pton('192.0.2.4')
                    && $row['coordinates'] instanceof Point
                    && $row['server_uuid'] === $this->server->toBinary()
                    && \json_decode($row['raw_details'], true)['bot'] === ['isBot' => false]
                    && !isset($row['x'], $row['y'])),
                ['ip' => 'binary', 'server_uuid' => 'binary'],
            )
            ->willReturn(15);
        $saving = new ConnectionSaving($database, new DateTime(), $this->createStub(T4LOG::class), $this->server);

        self::assertSame(15, $saving->add(self::visit(), ['userAgent' => 'test-agent'], [], ['isBot' => false]));
    }

    public function testTooLongOrDamagedTextsOfABrowserAreCut(): void
    {
        $row = [];
        $database = $this->createStub(Database::class);
        $database->method('insertRow')->willReturnCallback(static function (string $table, array $data) use (&$row): int {
            $row = $data;

            return 1;
        });
        $saving = new ConnectionSaving($database, new DateTime(), $this->createStub(T4LOG::class), $this->server);
        $saving->add(self::visit(["User-Agent" => \str_repeat('ż', 400) . "\xFF"], ['GEOIP_REGION' => 'MZ']), [], [], []);

        self::assertSame(\str_repeat('ż', 300), $row['user_agent']);
        self::assertSame(0, $row['region'], 'a letter code does not fit in a column of numbers');
    }

    public function testWithoutADatabaseTheConnectionGoesToTheLog(): void
    {
        $log = $this->createMock(T4LOG::class);
        $log->expects($this->once())->method('info')->with(
            self::stringContains('Client connection recorded'),
            self::callback(static fn(array $context): bool => $context['ip'] === '192.0.2.4'),
        );

        self::assertSame(0, new ConnectionSaving(null, new DateTime(), $log, $this->server)->add(self::visit(), [], [], []));
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $server
     */
    private static function visit(array $headers = [], array $server = []): Request
    {
        return Request::fromRequest('GET', '/', headers: $headers, serverParams: ['REMOTE_ADDR' => '192.0.2.4', ...$server]);
    }
}
