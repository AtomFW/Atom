<?php

declare(strict_types=1);

namespace Atom\Session\Store;

use Atom\DataBase\Database;
use Atom\DataBase\Row;
use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\TableDefinition;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Override;
use RuntimeException;

/**
 * Stores sessions in a table of the database, common for all servers that use it.
 *
 * Parallel requests of the same visitor do not undo each other: a change is saved only when nobody has changed the row since
 * it was read, otherwise it is read and changed again.
 */
final readonly class DatabaseSessionStore implements SessionStoreInterface
{
    private const array COLUMNS = ['session_key', 'payload', 'revision', 'expires_at'];
    private const int ATTEMPTS = 20;
    private const int PAUSE_MICROSECONDS = 3_000;

    private string $table;

    /**
     * @param int $cleanupDivisor Expired sessions are removed on average once per this many writes
     */
    public function __construct(private Database $database, string $table = 'sessions', private int $cleanupDivisor = 200)
    {
        $name = Database::sanitizePrefix($table);
        $this->table = $name !== '' ? $name : 'sessions';
    }

    /**
     * Creates the table when it is missing.
     *
     * @throws RuntimeException When a table with this name belongs to something else
     */
    public function prepare(): void
    {
        $schema = SchemaBuilder::forDatabase($this->database);
        if (!$schema->hasTable($this->table)) {
            $schema->createTable($this->table, self::describeTable(...));

            return;
        }

        if (!\array_all(self::COLUMNS, fn(string $column): bool => $schema->hasColumn($this->table, $column))) {
            throw new RuntimeException("The table {$this->table} has other columns than sessions need. Set another name in SESSION_DB_TABLE.");
        }
    }

    #[Override]
    public function read(string $key): ?StoredSessionData
    {
        $row = $this->database->fetchRow($this->table, ['session_key' => $key]);

        return $row !== null ? self::decode($row) : null;
    }

    #[Override]
    public function write(string $key, array $changed, array $removed, int $ttlSeconds): bool
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            if ($this->tryToWrite($key, $changed, $removed, $ttlSeconds)) {
                if (\random_int(1, \max(1, $this->cleanupDivisor)) === 1) {
                    $this->removeExpired();
                }

                return true;
            }
            \usleep(\random_int(1, self::PAUSE_MICROSECONDS));
        }

        return false;
    }

    #[Override]
    public function delete(string $key): void
    {
        $this->database->deleteRows($this->table, ['session_key' => $key]);
    }

    /**
     * Removes sessions that expired and returns how many were removed.
     */
    public function removeExpired(): int
    {
        $query = $this->database->deleteFrom($this->table);

        return (int) $query
            ->where($query->expr()->lte($this->database->quoteIdentifier('expires_at'), $query->createNamedParameter(\time())))
            ->executeStatement();
    }

    private static function describeTable(TableDefinition $table): void
    {
        $table->comment('Sessions of visitors (SESSION_DRIVER=database)');
        $table->id();
        $table->char('session_key', 64)->collation(Collation::Ascii)->comment('SHA-256 of the session identifier');
        $table->text('payload', 16_777_215)->collation(Collation::Ascii)->comment('values of the session in base64');
        $table->integer('revision')->unsigned()->default(1)->comment('changes with every save');
        $table->bigInteger('expires_at')->unsigned()->comment('Unix time');
        $table->unique(['session_key'], '{{prefix}}uniq_sessions_key');
        $table->index(['expires_at'], '{{prefix}}idx_sessions_expires');
    }

    /**
     * @param array<string, mixed> $changed
     * @param list<string> $removed
     * @return bool False when another request saved this session in the meantime
     */
    private function tryToWrite(string $key, array $changed, array $removed, int $ttlSeconds): bool
    {
        $row = $this->database->fetchRow($this->table, ['session_key' => $key]);
        $data = StoredSessionData::merge($row !== null ? self::decode($row) : null, $changed, $removed, $ttlSeconds);
        $values = ['payload' => \base64_encode($data->encode()), 'expires_at' => $data->expiresAt];

        if ($row !== null) {
            $revision = Row::toInt($row['revision']);

            return $this->database->updateRows(
                $this->table,
                [...$values, 'revision' => $revision % 2_000_000_000 + 1],
                ['session_key' => $key, 'revision' => $revision],
            ) > 0;
        }

        try {
            $this->database->insertRow($this->table, ['session_key' => $key, 'revision' => 1, ...$values]);

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function decode(array $row): ?StoredSessionData
    {
        return Row::toInt($row['expires_at']) > \time()
            ? StoredSessionData::decode((string) \base64_decode(Row::toString($row['payload']), true))
            : null;
    }
}
