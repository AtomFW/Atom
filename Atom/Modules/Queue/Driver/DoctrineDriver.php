<?php

declare(strict_types=1);

namespace Atom\Modules\Queue\Driver;

use Atom\Config\Settings;
use Atom\DataBase\Database;
use Atom\DataBase\Row;
use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\TableDefinition;
use Doctrine\DBAL\Exception\TableNotFoundException;
use InvalidArgumentException;
use PDO;

/**
 * Queue kept in a database table. Works on every database supported by Doctrine DBAL.
 *
 * The table is created on first use when it does not exist.
 */
final readonly class DoctrineDriver implements MessageDriverInterface
{
    private Database $database;

    public function __construct(
        PDO|Database $pdo,
        private string $table = 'queue_messages',
    ) {
        if (\preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException("Invalid queue table identifier: {$table}");
        }

        $this->database = $pdo instanceof PDO ? Database::fromExistingPdo($pdo) : $pdo;
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function listKeys(): iterable
    {
        $keys = $this->withTable(
            fn(): array => $this->database->pluck($this->table, 'id', orderBy: 'created_at', limit: 0),
        );

        return \array_values(\array_map(Row::toString(...), $keys));
    }

    #[\Override]
    public function getMessage(string $key): ?array
    {
        $row = $this->withTable(fn(): ?array => $this->database->fetchRow($this->table, ['id' => $key]));
        if ($row === null) {
            return null;
        }

        $decodedBody = \is_string($row['body'] ?? null) ? \json_decode($row['body'], true) : null;
        $decodedMeta = \is_string($row['meta'] ?? null) && $row['meta'] !== ''
            ? \json_decode($row['meta'], true)
            : [];

        $saved = new Row($row);

        return [
            'id' => $saved->string('id'),
            'class' => $saved->string('class'),
            'body' => $decodedBody,
            'attempts' => $saved->int('attempts'),
            'available_at' => $saved->int('available_at'),
            'created_at' => $saved->int('created_at'),
            'meta' => \is_array($decodedMeta) ? $decodedMeta : [],
        ];
    }

    #[\Override]
    public function saveMessage(array $envelope, string $position = 'append'): string
    {
        $message = Settings::of($envelope);
        $id = $message->string('id') ?: \bin2hex(\random_bytes(8));
        $nowMs = (int) (\microtime(true) * 1000);
        $flags = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE;

        $row = [
            'id' => $id,
            'class' => $message->string('class'),
            'body' => \json_encode($envelope['body'] ?? [], $flags),
            'attempts' => $message->int('attempts'),
            'available_at' => $message->int('available_at', $nowMs),
            'created_at' => $message->int('created_at', $nowMs),
            'meta' => isset($envelope['meta']) ? \json_encode($envelope['meta'], $flags) : null,
        ];

        $this->withTable(
            fn(): int => $this->database->upsertRow(
                $this->table,
                $row,
                ['id'],
                ['body', 'attempts', 'available_at', ...(isset($envelope['meta']) ? ['meta'] : [])],
            ),
        );

        return $id;
    }

    #[\Override]
    public function remove(string $key): bool
    {
        $this->withTable(fn(): int => $this->database->deleteRows($this->table, ['id' => $key]));

        return true;
    }

    /**
     * The time from which the message is available also works as the end of the reservation. Only one worker can move it,
     * because the old value is a part of the condition.
     */
    #[\Override]
    public function reserve(string $key, int $leaseMs): ?array
    {
        $envelope = $this->getMessage($key);
        $nowMs = (int) (\microtime(true) * 1000);
        if ($envelope === null || $envelope['available_at'] > $nowMs) {
            return null;
        }

        $changed = $this->database->updateRows(
            $this->table,
            ['available_at' => $nowMs + \max(1, $leaseMs)],
            ['id' => $key, 'available_at' => $envelope['available_at']],
        );

        return $changed === 1 ? $envelope : null;
    }

    #[\Override]
    public function release(array $envelope): void
    {
        $this->saveMessage($envelope);
    }

    #[\Override]
    public function isOnline(): bool
    {
        try {
            $this->database->fetchOne($this->database->getDatabasePlatform()->getDummySelectSQL());

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Creates the queue table when it does not exist.
     */
    public function createTable(): void
    {
        SchemaBuilder::forDatabase($this->database)->createTable($this->table, function (TableDefinition $table): void {
            $table->comment('Messages waiting for queue workers');
            $table->string('id', 64)->collation(Collation::Ascii)->primary();
            $table->string('class')->collation(Collation::Binary);
            $table->text('body', 16_777_215);
            $table->integer('attempts')->unsigned()->default(0);
            $table->bigInteger('available_at')->unsigned()->comment('Unix time in milliseconds');
            $table->bigInteger('created_at')->unsigned()->comment('Unix time in milliseconds');
            $table->text('meta')->nullable();
            $table->index(['created_at'], "{{prefix}}idx_{$this->table}_created_at");
        });
    }

    /**
     * @template T
     * @param callable(): T $query
     * @return T
     */
    private function withTable(callable $query): mixed
    {
        try {
            return $query();
        } catch (TableNotFoundException) {
            $this->createTable();

            return $query();
        }
    }
}
