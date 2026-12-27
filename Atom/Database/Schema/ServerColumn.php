<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

use Atom\DataBase\Row;
use Atom\Uuid\Uuid;

/**
 * Column `server_uuid`: which server wrote the row, as given by `Atom\Server\ServerIdentity`.
 *
 * Until December 2026 it was `server_id`, a number from the table `servers`. That table belongs now to the module
 * AtomCluster and may not exist, so the number is changed into the UUID while the table is still there.
 */
final class ServerColumn
{
    public static function add(TableDefinition $table): ColumnDefinition
    {
        return $table->binary('server_uuid', 16)->nullable()->comment('server that added the row, NULL = unknown');
    }

    /**
     * Changes the value of a column with the UUID of a server into its text form.
     */
    public static function read(mixed $stored): ?string
    {
        return \is_string($stored) && \strlen($stored) === 16 ? Uuid::fromBinary($stored)->toString() : null;
    }

    /**
     * Changes `server_id` of an older database into `server_uuid`. Does nothing when it is already done.
     *
     * @param string ...$indexes Indexes that contain `server_id`
     */
    public static function replaceServerId(SchemaBuilder $schema, string $table, string ...$indexes): void
    {
        if (!$schema->hasTable($table)) {
            return;
        }

        $schema->addColumns($table, self::add(...));
        if (!$schema->hasColumn($table, 'server_id')) {
            return;
        }

        if ($schema->hasTable('servers')) {
            self::claimOwnRow($schema);
            $database = $schema->database();
            $target = $database->quoteIdentifier($database->getTablePrefix() . $table);
            $servers = $database->quoteIdentifier($database->getTablePrefix() . 'servers');
            $id = $database->quoteIdentifier('id');
            $uuid = $database->quoteIdentifier('server_uuid');
            $database->rawExecute(
                "UPDATE {$target} SET {$uuid} = (SELECT s.{$uuid} FROM {$servers} s WHERE s.{$id}"
                . " = {$target}.{$database->quoteIdentifier('server_id')}) WHERE {$uuid} IS NULL",
            );
        }

        $schema->dropForeignKeysOfColumn($table, 'server_id');
        $schema->dropIndexes($table, ...$indexes);
        $schema->dropColumns($table, 'server_id');
    }

    /**
     * The row of this server gets its UUID, so older rows of other tables point to it as well. Without a certain match
     * nothing is changed and they keep the UUID from the table.
     */
    private static function claimOwnRow(SchemaBuilder $schema): void
    {
        $database = $schema->database();
        $uuid = $schema->context->serverUuid();
        $types = ['server_uuid' => 'binary'];
        if ($database->exists('servers', ['server_uuid' => $uuid], $types)) {
            return;
        }

        $own = \array_filter(
            $database->fetchRows('servers', [], ['id', 'hostname', 'ip_address'], limit: 0),
            static fn(array $row): bool => self::isOwnRow($row, $schema->context),
        );
        if (\count($own) === 1) {
            $database->updateRows('servers', ['server_uuid' => $uuid], ['id' => \array_first($own)['id']], $types);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function isOwnRow(array $row, MigrationContext $context): bool
    {
        if (\strcasecmp(Row::toString($row['hostname']), $context->hostname) === 0) {
            return true;
        }

        // Every machine has the loopback address, so it says nothing.
        $isLoopback = \str_starts_with($context->serverAddress, '127.') || $context->serverAddress === '::1';

        return !$isLoopback && Row::toString($row['ip_address']) === \inet_pton($context->serverAddress);
    }
}
