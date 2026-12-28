<?php

declare(strict_types=1);

namespace Atom\Modules\AtomCluster;

use Atom\Config\Settings;
use Atom\DataBase\AutoMapped;
use Atom\DataBase\Database;
use Atom\DataBase\Row;
use Atom\DateTime\DateTime;
use Atom\Server\ServerIdentity;
use Atom\Uuid\Uuid;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;

/**
 * The table `servers`. This server finds its own row by its constant UUID (`Atom::$app->server`), so a new address or name
 * of the machine does not make a second row. Other servers can be found by their address.
 */
final class ServerRegistry
{
    private const int CACHE_TTL_SECONDS = 86400;

    /** A server is marked as active not more often than this, so that a page view does not have to write to the database. */
    private const int ACTIVITY_SECONDS = 30;

    /**
     * @param list<string> $mutableColumns
     */
    public function __construct(
        private readonly Database $connection,
        private readonly CacheInterface $cache,
        private readonly DateTime $datetime,
        private readonly string $tableName = 'servers',
        private readonly string $ipBinaryColumn = 'ip_address',
        private readonly string $ipOutputKey = 'ip',
        private readonly string $lastActiveAtColumn = 'last_online_at',
        private readonly string $lastUpdateAtColumn = 'updated_at',
        private readonly array $mutableColumns = [
            'hostname',
            'os_name',
            'os_version',
            'ip_address',
            'is_active',
            'cpu_cores',
            'total_ram_mb',
            'total_disk_gb',
            'cpu_load',
            'used_ram_mb',
            'used_disk_gb',
            'last_online_at',
            'metadata',
        ],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $ip, bool $forceRefresh = false): array
    {
        $cacheKey = $this->getCacheKey($ip);

        if (!$forceRefresh) {
            $cached = $this->cache->get($cacheKey);
            if (\is_array($cached)) {
                return Settings::of($cached)->all();
            }
        }

        $row = $this->fetchByIp($ip);
        if ($row !== []) {
            $this->cache->set($cacheKey, $row, self::CACHE_TTL_SECONDS);
        }

        return $row;
    }

    /**
     * Gives the row of the server with this UUID.
     *
     * @return array<string, mixed> Empty when the table does not have it
     */
    public function ofServer(string $uuid, bool $forceRefresh = false): array
    {
        $cached = $forceRefresh ? null : $this->cache->get(self::uuidKey($uuid));
        if (\is_array($cached)) {
            return Settings::of($cached)->all();
        }

        $row = $this->connection->fetchRow(
            $this->tableName,
            ['server_uuid' => Uuid::fromString($uuid)->toBinary()],
            types: ['server_uuid' => 'binary'],
        );
        if ($row === null) {
            $this->cache->delete(self::uuidKey($uuid));

            return [];
        }

        $row = $this->normalizeFetchedRow($this->mapDataValues($row), Row::toString($row[$this->ipBinaryColumn]));
        $this->cache->set(self::uuidKey($uuid), $row, self::CACHE_TTL_SECONDS);

        return $row;
    }

    /**
     * Marks this server as active and corrects its name, system and address when they have changed.
     *
     * @param string $ip Address on which the server was asked; the loopback address never replaces another one
     * @return array<string, mixed> Row of the server, empty when the table does not have it
     */
    public function checkIn(ServerIdentity $server, string $ip): array
    {
        $row = $this->ofServer($server->uuid);
        if ($row === []) {
            return [];
        }

        $changes = $this->changesOfMachine($server, $ip, $row);
        if ($changes === [] && $this->wasActiveRecently($row)) {
            return $row;
        }

        $this->connection->updateRows(
            $this->tableName,
            [...$changes, $this->lastActiveAtColumn => $this->now()],
            ['server_uuid' => $server->toBinary()],
            $this->ownTypes(),
        );

        return $this->ofServer($server->uuid, true);
    }

    /**
     * Adds this server to the table and returns its row. Many processes may do it at the same time: the unique index on the
     * UUID lets only one of them add the row.
     *
     * @return array<string, mixed>
     */
    public function register(ServerIdentity $server, string $ip): array
    {
        $now = $this->now();
        try {
            $this->connection->insertRow($this->tableName, [
                'server_uuid' => $server->toBinary(),
                ...self::describeMachine($server),
                $this->ipBinaryColumn => $this->ipToBinary($ip),
                'location_id' => 0,
                'is_active' => 1,
                'user_id' => 0,
                $this->lastActiveAtColumn => $now,
                $this->lastUpdateAtColumn => $now,
                'added_at' => $now,
            ], $this->ownTypes());
        } catch (UniqueConstraintViolationException) {
            // Another process has just added this server; its row is read below.
        }

        return $this->ofServer($server->uuid, true);
    }

    public function getValue(string $ip, string $key, mixed $default = null): mixed
    {
        return $this->arrayGetByDotPath($this->get($ip), $key, $default);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function set(string $ip, array $data, bool $touchLastActive = true): array
    {
        $binaryIp = $this->ipToBinary($ip);
        $current = $this->fetchByBinaryIp($binaryIp);
        $payload = $this->normalizePayload($data);

        unset(
            $payload[$this->ipBinaryColumn],
            $payload[$this->lastActiveAtColumn],
            $payload[$this->lastUpdateAtColumn],
        );

        $changed = $current === [] || $this->hasChanges($current, $payload);

        if ($current === []) {
            $now = $this->now();
            $insertData = [
                $this->ipBinaryColumn => $binaryIp,
                ...$payload,
                $this->lastUpdateAtColumn => $now,
            ];

            if ($touchLastActive) {
                $insertData[$this->lastActiveAtColumn] = $now;
            }

            $this->insertRow($insertData);
            $this->clearCache($ip);

            return $this->get($ip, true);
        }

        if (!$changed) {
            return $this->cacheServerRow($ip, $current);
        }

        $now = $this->now();
        $updateData = $payload;
        $updateData[$this->lastUpdateAtColumn] = $now;

        if ($touchLastActive) {
            $updateData[$this->lastActiveAtColumn] = $now;
        }

        $this->updateRowByBinaryIp($binaryIp, $updateData);
        $this->clearCache($ip);

        return $this->get($ip, true);
    }

    /**
     * @param array<string, mixed> $metrics
     * @return array<string, mixed>
     */
    public function updateLiveStats(string $ip, array $metrics, bool $touchLastActive = true): array
    {
        return $this->set($ip, $metrics, $touchLastActive);
    }

    public function touchLastActiveAt(string $ip): bool
    {
        $binaryIp = $this->ipToBinary($ip);
        $affected = $this->updateRowByBinaryIp($binaryIp, [
            $this->lastActiveAtColumn => $this->now(),
        ]);
        $this->clearCache($ip);

        return $affected > 0;
    }

    public function touchLastUpdateAt(string $ip): bool
    {
        $binaryIp = $this->ipToBinary($ip);
        $affected = $this->updateRowByBinaryIp($binaryIp, [
            $this->lastUpdateAtColumn => $this->now(),
        ]);
        $this->clearCache($ip);

        return $affected > 0;
    }

    public function exists(string $ip): bool
    {
        return $this->connection->exists($this->tableName, [$this->ipBinaryColumn => $this->ipToBinary($ip)], $this->binaryTypes());
    }

    /**
     * @return array<string, mixed>
     */
    public function refresh(string $ip): array
    {
        $this->clearCache($ip);
        return $this->get($ip, true);
    }

    public function clearCache(string $ip): void
    {
        $this->cache->delete($this->getCacheKey($ip));
    }

    public function ipToBinary(string $ip): string
    {
        if (\filter_var($ip, \FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException(\sprintf('Invalid IP address: "%s".', $ip));
        }

        $binary = \inet_pton($ip);
        if ($binary === false) {
            throw new InvalidArgumentException(\sprintf('Invalid IP address: "%s".', $ip));
        }

        return $binary;
    }

    public function binaryToIp(string $binaryIp): string
    {
        $len = \strlen($binaryIp);
        if ($len !== 4 && $len !== 16) {
            throw new InvalidArgumentException('Invalid binary IP value.');
        }

        $ip = \inet_ntop($binaryIp);
        if ($ip === false) {
            throw new InvalidArgumentException('Invalid binary IP value.');
        }

        return $ip;
    }

    /**
     * @return array<string, string>
     */
    private static function describeMachine(ServerIdentity $server): array
    {
        return [
            'hostname' => \mb_substr($server->hostname, 0, 255),
            'os_name' => \mb_substr(\php_uname('s'), 0, 100),
            'os_version' => \mb_substr(\php_uname('r'), 0, 25),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string> Columns with values other than in the row
     */
    private function changesOfMachine(ServerIdentity $server, string $ip, array $row): array
    {
        $changes = \array_filter(
            self::describeMachine($server),
            static fn(string $value, string $column): bool => Row::toString($row[$column] ?? '') !== $value,
            \ARRAY_FILTER_USE_BOTH,
        );

        $isLoopback = \str_starts_with($ip, '127.') || $ip === '::1';
        $address = $this->ipToBinary($ip);
        if (!$isLoopback && $address !== $this->ipToBinary(Row::toString($row[$this->ipOutputKey]))) {
            $changes[$this->ipBinaryColumn] = $address;
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function wasActiveRecently(array $row): bool
    {
        $utc = new DateTimeZone('UTC');
        $seen = new DateTimeImmutable(Row::toString($row[$this->lastActiveAtColumn]), $utc)->getTimestamp();

        return \abs(new DateTimeImmutable($this->now(), $utc)->getTimestamp() - $seen) < self::ACTIVITY_SECONDS;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchByIp(string $ip): array
    {
        return $this->fetchByBinaryIp($this->ipToBinary($ip));
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchByBinaryIp(string $binaryIp): array
    {
        $row = $this->connection->fetchRow($this->tableName, [$this->ipBinaryColumn => $binaryIp], types: $this->binaryTypes());
        if ($row === null) {
            return [];
        }

        $row = $this->mapDataValues($row);
        return $this->normalizeFetchedRow($row, $binaryIp);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function insertRow(array $data): void
    {
        $this->connection->insertRow($this->tableName, self::withSafeColumns($data), $this->binaryTypes());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function updateRowByBinaryIp(string $binaryIp, array $data): int
    {
        if ($data === []) {
            return 0;
        }

        return $this->connection->updateRows(
            $this->tableName,
            self::withSafeColumns($data),
            [$this->ipBinaryColumn => $binaryIp],
            $this->binaryTypes(),
        );
    }

    /**
     * @return array<string, string>
     */
    private function binaryTypes(): array
    {
        return [$this->ipBinaryColumn => 'binary'];
    }

    /**
     * @return array<string, string>
     */
    private function ownTypes(): array
    {
        return [...$this->binaryTypes(), 'server_uuid' => 'binary'];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function withSafeColumns(array $data): array
    {
        $safe = [];
        foreach ($data as $column => $value) {
            $name = \preg_replace('/[^a-zA-Z0-9_]/', '', $column) ?? '';
            if ($name !== '') {
                $safe[$name] = $value;
            }
        }

        return $safe;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeFetchedRow(array $row, string $binaryIp): array
    {
        $row[$this->ipOutputKey] = $this->binaryToIp($binaryIp);
        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function mapDataValues(array $row): array
    {
        if (isset($row['server_uuid']) && (\is_string($row['server_uuid']) || \is_int($row['server_uuid']))) {
            $row['server_uuid'] = AutoMapped::mapValueFromDB($row['server_uuid'], 'uuid');
        }

        return $row;
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalizePayload(array $data): array
    {
        $normalized = [];
        foreach ($data as $key => $value) {
            if (\is_string($key) && $this->isMutableColumn($key)) {
                $normalized[$key] = $this->normalizeValue($value);
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $payload
     */
    private function hasChanges(array $current, array $payload): bool
    {
        foreach ($payload as $column => $newValue) {
            if (!\array_key_exists($column, $current)) {
                return true;
            }
            if ($this->normalizeValue($current[$column]) !== $newValue) {
                return true;
            }
        }

        return false;
    }

    private function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (\is_array($value) || \is_object($value)) {
            return \json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function arrayGetByDotPath(array $data, string $path, mixed $default = null): mixed
    {
        if ($path === '') {
            return $default;
        }

        $current = $data;
        foreach (\explode('.', $path) as $segment) {
            if (!\is_array($current) || !\array_key_exists($segment, $current)) {
                return $default;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    private function isMutableColumn(string $column): bool
    {
        return \in_array($column, $this->mutableColumns, true);
    }

    private function now(): string
    {
        return $this->datetime->now()->toSQL();
    }

    private static function uuidKey(string $uuid): string
    {
        return 'server_uuid_' . \str_replace('-', '', $uuid);
    }

    private function getCacheKey(string $ip): string
    {
        return 'server_' . \bin2hex($this->ipToBinary($ip));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function cacheServerRow(string $ip, array $row): array
    {
        $this->cache->set($this->getCacheKey($ip), $row, self::CACHE_TTL_SECONDS);
        return $row;
    }
}
