<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\DataBase\AutoMapped;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\Uuid\Enum\UuidNamespace;
use Atom\Uuid\Uuid;
use DateTimeInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;

/**
 * Stateless repository for server metadata indexed by binary IPv4/IPv6 address with PSR-16 caching.
 *
 * With `$localAddress` it never asks the table: it knows only the server it runs on, describes it itself and keeps the
 * description in the cache with the same keys as a row of the table.
 */
final class ServerDataVariable
{
    private const int CACHE_TTL_SECONDS = 86400;

    /** Dictionary ids that are the defaults of the columns in `at0001_create_servers`. */
    private const array DEFAULT_COLUMNS = [
        'provider_id' => 123,
        'environment_id' => 16,
        'main_service_type_id' => 114,
        'server_role_id' => 19,
        'type_id' => 94,
        'cpu_cores' => null,
        'total_ram_mb' => null,
        'total_disk_gb' => null,
        'cpu_load' => null,
        'used_ram_mb' => null,
        'used_disk_gb' => null,
        'description' => null,
        'metadata' => null,
    ];

    /**
     * @param list<string> $mutableColumns
     * @param string|null $localAddress Address of this server when the table must not be asked, null to use the table
     * @param int $localServerId Id given to this server when the table is not asked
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
        private readonly ?string $localAddress = null,
        private readonly int $localServerId = 1,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function get(string $ip, bool $forceRefresh = false): array
    {
        $cacheKey = $this->getCacheKey($ip);

        if (!$forceRefresh) {
            $cached = $this->cache->get($cacheKey);
            if (\is_array($cached)) {
                return $cached;
            }
        }

        $row = $this->localAddress === null ? $this->fetchByIp($ip) : $this->describeLocal($ip);
        if ($row !== []) {
            $this->cache->set($cacheKey, $row, self::CACHE_TTL_SECONDS);
        }

        return $row;
    }

    /**
     * Adds this server to the table and returns its row. Many processes may do it at the same time: the UUID made from
     * the owner and the address lets only one of them add the row.
     *
     * @param string $owner Name that tells apart servers with the same address, for example the node of a cluster
     * @return array<string, mixed> Empty when the table refused the server
     */
    public function register(string $ip, string $owner): array
    {
        if ($this->localAddress !== null) {
            return $this->get($ip);
        }

        $row = $this->describeMachine($ip, $owner);
        try {
            $this->connection->insertRow($this->tableName, $row, [...$this->binaryTypes(), 'server_uuid' => 'binary']);
        } catch (UniqueConstraintViolationException) {
            // Another process has just added this server; its row is read below.
        }

        return $this->get($ip, true);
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
        if ($this->localAddress !== null) {
            $local = $this->get($ip);

            return $local === [] ? [] : $this->cacheServerRow($ip, [...$local, ...$this->normalizePayload($data)]);
        }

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
        if ($this->localAddress !== null) {
            return $this->set($ip, [$this->lastActiveAtColumn => $this->now()]) !== [];
        }

        $binaryIp = $this->ipToBinary($ip);
        $affected = $this->updateRowByBinaryIp($binaryIp, [
            $this->lastActiveAtColumn => $this->now(),
        ]);
        $this->clearCache($ip);

        return $affected > 0;
    }

    public function touchLastUpdateAt(string $ip): bool
    {
        if ($this->localAddress !== null) {
            return $this->get($ip) !== [];
        }

        $binaryIp = $this->ipToBinary($ip);
        $affected = $this->updateRowByBinaryIp($binaryIp, [
            $this->lastUpdateAtColumn => $this->now(),
        ]);
        $this->clearCache($ip);

        return $affected > 0;
    }

    public function exists(string $ip): bool
    {
        if ($this->localAddress !== null) {
            return $this->get($ip) !== [];
        }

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
     * @return array<string, mixed> Empty for every address other than the address of this server
     */
    private function describeLocal(string $ip): array
    {
        if ($this->localAddress === null || $this->ipToBinary($ip) !== $this->ipToBinary($this->localAddress)) {
            return [];
        }

        $row = [
            'id' => $this->localServerId,
            ...$this->describeMachine($ip, (string) \gethostname()),
            ...self::DEFAULT_COLUMNS,
        ];

        return $this->normalizeFetchedRow($this->mapDataValues($row), $this->ipToBinary($ip));
    }

    /**
     * Columns that have no default value in the table, read from the machine PHP runs on.
     *
     * @return array<string, mixed>
     */
    private function describeMachine(string $ip, string $owner): array
    {
        $now = $this->now();

        return [
            'server_uuid' => Uuid::v5(UuidNamespace::Oid, 'atom-server|' . $owner . '|' . \bin2hex($this->ipToBinary($ip)))->toBinary(),
            'hostname' => \mb_substr((string) \gethostname() ?: 'localhost', 0, 255),
            'os_name' => \mb_substr(\php_uname('s'), 0, 100),
            'os_version' => \mb_substr(\php_uname('r'), 0, 25),
            $this->ipBinaryColumn => $this->ipToBinary($ip),
            'location_id' => 0,
            'is_active' => 1,
            'user_id' => 0,
            $this->lastActiveAtColumn => $now,
            $this->lastUpdateAtColumn => $now,
            'added_at' => $now,
        ];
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

    private function getCacheKey(string $ip): string
    {
        // Own prefix, so data made without the table is not taken for a checked row after the table is turned on again.
        $prefix = $this->localAddress === null ? 'server_' : 'server_local_' . $this->localServerId . '_';

        return $prefix . \bin2hex($this->ipToBinary($ip));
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
