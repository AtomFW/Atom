<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

use Atom\DataBase\Row;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;

/**
 * Keeps two processes from running migrations at the same time.
 *
 * MySQL, MariaDB, PostgreSQL and SQL Server have locks that belong to a connection and end with it.
 * SQLite locks its file by itself and Oracle has no such lock without extra rights, so there the callback just runs.
 */
final readonly class MigrationLock
{
    private const int RETRY_MICROSECONDS = 200_000;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * Runs the callback while holding the lock. After `$timeoutSeconds` without the lock it runs anyway,
     * because every migration step checks what already exists.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function run(string $namespace, callable $callback, int $timeoutSeconds = 15): mixed
    {
        $name = 'atom_mig_' . \substr(\hash('sha256', $namespace), 0, 40);
        $acquired = $this->acquire($name, \clamp($timeoutSeconds, 1, 300));

        try {
            return $callback();
        } finally {
            if ($acquired) {
                $this->release($name);
            }
        }
    }

    private function acquire(string $name, int $timeoutSeconds): bool
    {
        try {
            $platform = $this->connection->getDatabasePlatform();

            return match (true) {
                $platform instanceof AbstractMySQLPlatform => Row::toInt($this->connection->fetchOne(
                    'SELECT GET_LOCK(?, ?)',
                    [$name, $timeoutSeconds],
                )) === 1,
                $platform instanceof PostgreSQLPlatform => $this->acquirePostgreSql($name, $timeoutSeconds),
                $platform instanceof SQLServerPlatform => Row::toInt($this->connection->fetchOne(
                    "DECLARE @result INT; EXEC @result = sp_getapplock @Resource = ?, @LockMode = 'Exclusive',"
                    . " @LockOwner = 'Session', @LockTimeout = ?; SELECT @result",
                    [$name, $timeoutSeconds * 1000],
                )) >= 0,
                default => false,
            };
        } catch (\Throwable) {
            // A proxy or missing rights may refuse locks; migrations worked without them before.
            return false;
        }
    }

    private function acquirePostgreSql(string $name, int $timeoutSeconds): bool
    {
        $deadline = \hrtime(true) + $timeoutSeconds * 1_000_000_000;
        do {
            if (Row::toInt($this->connection->fetchOne('SELECT CAST(pg_try_advisory_lock(?) AS INT)', [self::number($name)])) === 1) {
                return true;
            }
            \usleep(self::RETRY_MICROSECONDS);
        } while (\hrtime(true) < $deadline);

        return false;
    }

    private function release(string $name): void
    {
        try {
            $platform = $this->connection->getDatabasePlatform();
            if ($platform instanceof AbstractMySQLPlatform) {
                $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
            } elseif ($platform instanceof PostgreSQLPlatform) {
                $this->connection->fetchOne('SELECT pg_advisory_unlock(?)', [self::number($name)]);
            } elseif ($platform instanceof SQLServerPlatform) {
                $this->connection->executeStatement("EXEC sp_releaseapplock @Resource = ?, @LockOwner = 'Session'", [$name]);
            }
        } catch (\Throwable) {
            // The end of the connection releases the lock too.
        }
    }

    /**
     * PostgreSQL names its locks with numbers.
     */
    private static function number(string $name): int
    {
        /** @var array{1: int} $parts */
        $parts = \unpack('q', \hash('sha256', $name, true));

        return $parts[1];
    }
}
