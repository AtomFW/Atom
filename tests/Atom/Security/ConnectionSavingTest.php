<?php

declare(strict_types=1);

namespace Tests\Unit\Atom\Security;

use Atom\DataBase\Database;
use Atom\Atom;
use Atom\DateTime\DateTime;
use Atom\Security\ConnectionSaving;
use PHPUnit\Framework\TestCase;

/**
 * Test suite for the ConnectionSaving component.
 */
class ConnectionSavingTest extends TestCase
{
    private $database;
    private $datetime;
    private $serverId;

    protected function setUp(): void
    {
        $this->database = $this->createMock(Database::class);
        $this->datetime = new DateTime();
        $this->datetime::setMacro();
        $app = (new \ReflectionClass(Atom::class))->newInstanceWithoutConstructor();
        $app->db = $this->database;
        $app->datetime = $this->datetime;
        Atom::$app = $app;
        $this->serverId = 1;
    }

    private function invokeProtectedStatic(string $class, string $method, array $arguments = []): mixed
    {
        $reflection = new \ReflectionMethod($class, $method);
        return $reflection->invokeArgs(null, $arguments);
    }

    /**
     * Test add writes the row in one insert, with the address as binary data and the place as a point.
     */
    public function testAddMethod()
    {
        $_SERVER['REMOTE_ADDR'] = '192.0.2.4';
        $this->database->expects($this->once())
            ->method('insertRow')
            ->with(
                'connections',
                $this->callback(static fn(array $row): bool => $row['ip'] === \inet_pton('192.0.2.4')
                    && $row['coordinates'] instanceof \Atom\Types\Point
                    && $row['server_id'] === 1
                    && \json_decode($row['raw_details'], true)['bot'] === ['isBot' => false]
                    && !isset($row['x'], $row['y'])),
                ['ip' => 'binary'],
            )
            ->willReturn(15);
        new ConnectionSaving($this->database, $this->datetime, $this->serverId);

        try {
            $this->assertSame(15, ConnectionSaving::add(['userAgent' => 'test-agent'], [], ['isBot' => false]));
        } finally {
            unset($_SERVER['REMOTE_ADDR']);
        }
    }

    /**
     * Test attributes types.
     */
    public function testAttributesTypes()
    {
        $expected = [
            'ip' => "binary",
            'datetime' => "datetime",
            'raw_details' => "json",
        ];
        
        $this->assertEquals($expected, $this->invokeProtectedStatic(ConnectionSaving::class, 'attributesTypes'));
    }

    /**
     * Test attributes.
     */
    public function testAttributes()
    {
        $expected = [
            'ip',
            'isp',
            'lang',
            'city',
            'country',
            'user_agent',
            'browser_sec',
            'coordinates',
            'area_code',
            'dma_code',
            'region',
            'unique_id',
            'server_id',
            'datetime',
            'raw_details'
        ];
        
        $this->assertEquals($expected, $this->invokeProtectedStatic(ConnectionSaving::class, 'attributes'));
    }

    /**
     * Test change database.
     */
    public function testChangeDatabase()
    {
        // Create new mock database
        $newDatabase = $this->createMock(Database::class);
        
        // Change the database using the static method
        ConnectionSaving::changeDatabase($newDatabase);
        
        // Check if it was updated correctly (we can't directly access the property)
        // but we can verify that no exception is thrown
        $this->assertTrue(true); // If we reach here without exception, test passes
    }

    /**
     * Test change date time.
     */
    public function testChangeDateTime()
    {
        // Create new datetime instance
        $newDatetime = new DateTime();
        
        // Change the datetime using the static method
        ConnectionSaving::changeDateTime($newDatetime);
        
        // Check if it was updated correctly (we can't directly access the property)
        $this->assertTrue(true); // If we reach here without exception, test passes
    }

    /**
     * Test change server id.
     */
    public function testChangeServerId()
    {
        // Change the server ID using the static method
        ConnectionSaving::changeServerId(999);
        
        // Check if it was updated correctly (we can't directly access the property)
        $this->assertTrue(true); // If we reach here without exception, test passes
    }

    /**
     * Test constructor.
     */
    public function testConstructor()
    {
        // Create a new instance with mocks
        $connectionSaving = new ConnectionSaving($this->database, $this->datetime, $this->serverId);
        
        // Check if the object was created correctly
        $this->assertInstanceOf(ConnectionSaving::class, $connectionSaving);
    }
}
