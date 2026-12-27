<?php

declare(strict_types=1);

namespace Tests\Atom\DataBase;

use PHPUnit\Framework\TestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver\PDOConnection;
use Atom\DataBase\Database;

/**
 * Test suite for the Database component.
 */
class DatabaseTest extends TestCase
{
    private $pdo;
    private $connection;
    private $database;

    protected function setUp(): void
    {
        // Create a mock PDO connection for testing
        $this->pdo = $this->createMock(\PDO::class);
        $this->connection = $this->createMock(Connection::class);
        $this->database = $this->getMockBuilder(Database::class)
            ->disableOriginalConstructor()->onlyMethods(['getDatabasePlatform', 'transactional', 'quoteSingleIdentifier'])
            ->getMock();
    }

    /**
     * Test switch database returns new instance with merged config.
     */
    public function test_switchDatabase_returns_new_instance_with_merged_config()
    {
        $config = [
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ];
        
        $db = Database::fromAppConfig($config);
        $result = $db->switchDatabase(['driver' => 'pdo_sqlite', 'memory' => false, 'path' => ':memory:']);
        
        $this->assertInstanceOf(Database::class, $result);
    }

    /**
     * Test table with empty prefix returns original name.
     */
    public function test_table_with_empty_prefix_returns_original_name()
    {
        $this->database->boot([]);
        
        $result = $this->database->table('users');
        $this->assertEquals('users', $result);
    }

    /**
     * Test table with existing prefix returns qualified name.
     */
    public function test_table_with_existing_prefix_returns_qualified_name()
    {
        $this->database->boot(['prefix' => 'prefix_']);
        
        $result = $this->database->table('users');
        $this->assertEquals('prefix_users', $result);
    }

    /**
     * Test table with override prefix uses custom prefix.
     */
    public function test_table_with_override_prefix_uses_custom_prefix()
    {
        $this->database->boot(['prefix' => 'default_']);
        
        $result = $this->database->table('users', 'custom_');
        $this->assertEquals('custom_users', $result);
    }

    /**
     * Test table already prefixed returns original when explicitly flagged.
     */
    public function test_table_with_existing_prefix_already_prefixed_returns_original()
    {
        $this->database->boot(['prefix' => 'prefix_']);
        
        $result = $this->database->table('prefix_users', alreadyPrefixed: true);
        $this->assertEquals('prefix_users', $result);
    }

    /**
     * Test table never guesses: a name merely starting with the prefix is still prefixed by default.
     */
    public function test_table_does_not_guess_already_prefixed_names()
    {
        $this->database->boot(['prefix' => 'prefix_']);

        $this->assertEquals('prefix_prefix_users', $this->database->table('prefix_users'));
    }

    /**
     * The prefix can be read from outside, but not changed.
     */
    public function test_prefix_is_read_only()
    {
        $database = Database::fromExistingPdo(new \PDO('sqlite::memory:'), 'at_;x');

        $this->assertSame(['at_x', 'at_x', 'at_x', 'at_x'], [$database->prefix, $database->tablePrefix, $database->getPrefix(), $database->prefix()]);
        $this->assertSame('at_xusers', $database->prefix('users'));
        $this->assertFalse(method_exists($database, 'setTablePrefix'));

        $other = $database->withPrefix('shop_');
        $this->assertSame(['shop_', 'at_x'], [$other->prefix, $database->prefix]);

        foreach (['prefix', 'tablePrefix'] as $name) {
            try {
                $database->{$name} = 'x_';
                $this->fail("{$name} was changed.");
            } catch (\Error $e) {
                $this->assertSame('at_x', $database->{$name});
            }
        }
    }

    /**
     * Test table alias returns correct array.
     */
    public function test_tableAlias_returns_correct_array()
    {
        $result = $this->database->tableAlias('users', 'u');
        
        $expected = [
            'table' => 'users',
            'alias' => 'u'
        ];
        
        $this->assertEquals($expected, $result);
    }

    /**
     * Test table alias with prefix override.
     */
    public function test_tableAlias_with_prefix_override()
    {
        $result = $this->database->tableAlias('users', 'u', 'test_');
        $this->assertSame(['table' => 'test_users', 'alias' => 'u'], $result);
    }

    /**
     * Test transactional fast calls transactional.
     */
    public function test_transactionalFast_calls_transactional()
    {
        $callback = function() { return 'success'; };
        $this->database->expects($this->once())->method('transactional')->with($callback)->willReturn('success');
        $this->assertSame('success', $this->database->transactionalFast($callback));
    }

    /**
     * Test convert to database value with valid type.
     */
    public function test_convertToDatabaseValue_with_valid_type()
    {
        $platform = $this->createMock(\Doctrine\DBAL\Platforms\AbstractPlatform::class);
        $this->database->method('getDatabasePlatform')->willReturn($platform);
            
        $result = $this->database->convertToDatabaseValue('test', 'string');
        $this->assertEquals('test', $result);
    }

    /**
     * Test convert to php value with valid type.
     */
    public function test_convertToPhpValue_with_valid_type()
    {
        $platform = $this->createMock(\Doctrine\DBAL\Platforms\AbstractPlatform::class);
        $this->database->method('getDatabasePlatform')->willReturn($platform);
            
        $result = $this->database->convertToPhpValue('test', 'string');
        $this->assertEquals('test', $result);
    }

    /**
     * Test translate row to php processes all columns.
     */
    public function test_translateRowToPhp_processes_all_columns()
    {
        $platform = $this->createMock(\Doctrine\DBAL\Platforms\AbstractPlatform::class);
        $this->database->method('getDatabasePlatform')->willReturn($platform);
        
        $row = [
            'id' => '1',
            'name' => 'John'
        ];
        
        $resultTypes = [
            'id' => 'integer',
            'name' => 'string'
        ];
        
        $result = $this->database->translateRowToPhp($row, $resultTypes);
        $this->assertSame(1, $result['id']);
        $this->assertSame('John', $result['name']);
    }

    /**
     * Test quote identifier uses quote single identifier.
     */
    public function test_quoteIdentifier_uses_quoteSingleIdentifier()
    {
        $this->database->expects($this->once())
            ->method('quoteSingleIdentifier')
            ->with('test_identifier')
            ->willReturn('`test_identifier`'); // MySQL style quoting
            
        $result = $this->database->quoteIdentifier('test_identifier');
        $this->assertEquals('`test_identifier`', $result);
    }

    /**
     * Test property to column name with underscore separated.
     */
    public function test_propertyToColumnName_with_underscore_separated()
    {
        $properties = ['userName' => 'John', 'emailAddress' => 'john@example.com'];
        $result = $this->database->propertyToColumnName($properties);
        
        // Should convert to underscore format
        $expected = ['userName' => 'john', 'emailAddress' => 'john@example.com'];
        $this->assertEquals($expected, $result);
    }

    /**
     * Test column name to property with underscored column.
     */
    public function test_columnNameToProperty_with_underscored_column()
    {
        $columns = [
            'user_name' => 'John',
            'email_address' => 'john@example.com'
        ];
        
        $result = $this->database->columnNameToProperty($columns);
        
        // Should convert to camelCase
        $expected = [
            'userName' => 'John',
            'emailAddress' => 'john@example.com'
        ];
        
        $this->assertEquals($expected, $result);
    }

    /**
     * Test resolve keys with string keys.
     */
    public function test_resolveKeys_with_string_keys()
    {
        $input = ['cosMod' => 'table', 'obdS'];
        $result = $this->database->resolveKeys($input);
        
        // Should return the key as identifier
        $this->assertEquals(['cosMod' => 'table', 'obdS' => 'obdS'], $result);
    }

    /**
     * Test attributes to binds property creates correct array.
     */
    public function test_attributesToBindsProperty_creates_correct_array()
    {
        $attributes = ['name', 'email', 'age'];
        $result = $this->database->attributesToBindsProperty($attributes, '');
        
        $expected = [
            'name' => ':0',
            'email' => ':1',
            'age' => ':2'
        ];
        
        $this->assertEquals($expected, $result);
    }

    /**
     * Test bind values to property creates correct array.
     */
    public function test_bindValuesToProperty_creates_correct_array()
    {
        $bindProperty = ['name' => null, 'email' => null];
        $values = ['John', 'john@example.com'];
        
        $result = $this->database->bindValuesToProperty($bindProperty, $values);
        
        $expected = [
            'name' => 'John',
            'email' => 'john@example.com'
        ];
        
        $this->assertEquals($expected, $result);
    }

    /**
     * Test prioritize the mopping array of types returns first elements.
     */
    public function test_prioritizeTheMappingArrayOfTypes_returns_first_elements()
    {
        $attributesTypes = [
            ['string', 'VARCHAR(255)'],
            ['integer', 1],
            'boolean'
        ];
        
        $result = Database::prioritizeTheMappingArrayOfTypes($attributesTypes, false);
        $this->assertEquals(['string', 'integer', 'boolean'], $result);
    }

    /**
     * Test filter ignored types filters out ignored types.
     */
    public function test_filterIgnoredTypes_filters_out_ignored_types()
    {
        $attributes = [
            'name' => 'John',
            'email' => 'john@example.com',
            'ignore_me' => 'should_be_filtered'
        ];
        
        $attributeTypes = [
            'name' => 'string',
            'email' => 'string',
            'ignore_me' => 'ignore:all' // This should be filtered out
        ];
        
        $result = Database::filterIgnoredTypes($attributes, $attributeTypes);
        
        // Should filter out ignored type and return only valid attributes
        $this->assertArrayNotHasKey('ignore_me', $result);
        $this->assertArrayHasKey('name', $result);
        $this->assertArrayHasKey('email', $result);
    }

    /**
     * Test from existing pdo creates instance.
     */
    public function test_fromExistingPdo_creates_instance()
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')
            ->willReturn('mysql'); // Mock MySQL driver
            
        $instance = Database::fromExistingPdo($pdo);
        $this->assertInstanceOf(Database::class, $instance);
    }

    public function testConnectionParametersFromEnvAreConvertedForDoctrine(): void
    {
        $database = Database::fromAppConfig(['driver' => 'pdo_sqlite', 'memory' => '1', 'port' => '3306', 'host' => null]);

        $this->assertSame(true, $database->getParams()['memory']);
        $this->assertSame(3306, $database->getParams()['port']);
        $this->assertArrayNotHasKey('host', $database->getParams());
    }

    public function testConnectionParameterOfWrongTypeIsNamedInTheError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('`port`');

        Database::fromAppConfig(['driver' => 'pdo_sqlite', 'memory' => true, 'port' => 'abc']);
    }
}
