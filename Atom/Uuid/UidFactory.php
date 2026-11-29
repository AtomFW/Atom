<?php

declare(strict_types=1);

namespace Atom\Uuid;

use Atom\Uuid\Contract\UidInterface;
use Atom\Uuid\Enum\UuidNamespace;
use Atom\Uuid\Enum\UuidVersion;
use Atom\Uuid\Exception\InvalidUidException;
use Atom\Uuid\Generator\MonotonicUlidGenerator;
use Atom\Uuid\Generator\MonotonicUuidV7Generator;
use Atom\Uuid\Generator\SnowflakeGenerator;
use DateTimeInterface;

/**
 * Central Atom identifier factory configured from `config/uid.php` (`Atom::$app->uid`, `atom_uid()`).
 *
 * Owns only worker-local, bounded generator state (monotonic UUIDv7 / ULID counters and the Snowflake sequence),
 * created lazily on first use. All produced identifiers are immutable `final readonly` value objects.
 */
final class UidFactory
{
    public const array DRIVERS = ['uuid1', 'uuid4', 'uuid6', 'uuid7', 'uuid8', 'ulid', 'typeid', 'nanoid', 'ksuid', 'snowflake'];

    private ?MonotonicUuidV7Generator $uuidV7Generator = null;
    private ?MonotonicUlidGenerator $ulidGenerator = null;
    private ?SnowflakeGenerator $snowflakeGenerator = null;

    public function __construct(
        public readonly string $defaultDriver = 'uuid7',
        public readonly bool $monotonic = true,
        public readonly string $defaultTypeIdPrefix = '',
        public readonly int $nanoIdSize = NanoId::DEFAULT_SIZE,
        public readonly string $nanoIdAlphabet = NanoId::ALPHABET_URL_SAFE,
        public readonly int $snowflakeEpochMs = SnowflakeId::DEFAULT_EPOCH_MS,
        public readonly int $snowflakeNodeId = 0,
        public readonly int $snowflakeMaxClockDriftMs = 10,
        public readonly int $defaultShardId = 0,
        public readonly UuidNamespace|string $defaultNamespace = UuidNamespace::Url,
        #[\SensitiveParameter]
        private readonly string $hmacSecret = '',
    ) {
        if (!\in_array($defaultDriver, self::DRIVERS, true)) {
            throw new InvalidUidException("Unknown UID driver '{$defaultDriver}'. Supported: " . \implode(', ', self::DRIVERS) . '.');
        }
    }

    /**
     * Builds the factory from `config/uid.php` (as returned by `Atom\Config\Config::get('uid')`).
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config = []): self
    {
        $driverBlock = \is_array($config['driver'] ?? null) ? $config['driver'] : [];
        $driver = (string) ($driverBlock['driver'] ?? $config['default'] ?? 'uuid7');

        $typeId = \is_array($config['typeId'] ?? null) ? $config['typeId'] : [];
        $nanoId = \is_array($config['nanoId'] ?? null) ? $config['nanoId'] : [];
        $snowflake = \is_array($config['snowflake'] ?? null) ? $config['snowflake'] : [];
        $v8 = \is_array($config['v8'] ?? null) ? $config['v8'] : [];

        $nodeId = isset($snowflake['nodeId'])
            ? (int) $snowflake['nodeId']
            : ((\clamp((int) ($snowflake['datacenterId'] ?? 0), 0, 31) << 5) | \clamp((int) ($snowflake['workerId'] ?? 0), 0, 31));

        $namespace = (string) ($config['namespace'] ?? UuidNamespace::Url->value);

        return new self(
            defaultDriver: $driver,
            monotonic: (bool) ($driverBlock['monotonic'] ?? $config['monotonic'] ?? true),
            defaultTypeIdPrefix: (string) ($typeId['defaultPrefix'] ?? ''),
            nanoIdSize: (int) ($nanoId['size'] ?? NanoId::DEFAULT_SIZE),
            nanoIdAlphabet: (string) ($nanoId['alphabet'] ?? NanoId::ALPHABET_URL_SAFE),
            snowflakeEpochMs: (int) ($snowflake['epochMs'] ?? SnowflakeId::DEFAULT_EPOCH_MS),
            snowflakeNodeId: $nodeId,
            snowflakeMaxClockDriftMs: (int) ($snowflake['maxClockDriftMs'] ?? 10),
            defaultShardId: (int) ($v8['shardId'] ?? 0),
            defaultNamespace: UuidNamespace::tryFrom($namespace) ?? $namespace,
            hmacSecret: (string) ($v8['hmacSecret'] ?? ''),
        );
    }

    /**
     * Generates an identifier using the configured default driver (or an explicit `$driver`).
     */
    public function generate(?string $driver = null): UidInterface
    {
        return match ($driver ?? $this->defaultDriver) {
            'uuid1' => Uuid::v1(),
            'uuid4' => Uuid::v4(),
            'uuid6' => Uuid::v6(),
            'uuid7' => $this->v7(),
            'uuid8' => $this->v8Sharded(),
            'ulid' => $this->ulid(),
            'typeid' => $this->typeId(),
            'nanoid' => $this->nanoId(),
            'ksuid' => Ksuid::generate(),
            'snowflake' => $this->snowflake(),
            default => throw new InvalidUidException('Unknown UID driver: ' . ($driver ?? $this->defaultDriver)),
        };
    }

    /**
     * Returns the recommended database primary key UUID (`v7`, monotonic when enabled).
     */
    public function uuid(?UuidVersion $version = null): Uuid
    {
        return match ($version ?? UuidVersion::V7) {
            UuidVersion::V1 => Uuid::v1(),
            UuidVersion::V4 => Uuid::v4(),
            UuidVersion::V6 => Uuid::v6(),
            UuidVersion::V7 => $this->v7(),
            UuidVersion::V8 => $this->v8Sharded(),
            UuidVersion::V3, UuidVersion::V5, UuidVersion::V2 => throw new InvalidUidException(
                "UUID version {$version?->value} requires a namespace/name or is not supported for random generation.",
            ),
        };
    }

    public function v4(): Uuid
    {
        return Uuid::v4();
    }

    public function v7(?DateTimeInterface $time = null): Uuid
    {
        if ($time !== null || !$this->monotonic) {
            return Uuid::v7($time);
        }

        return ($this->uuidV7Generator ??= new MonotonicUuidV7Generator())->next();
    }

    /**
     * Deterministic name-based UUIDv5 under `$namespace` (defaults to the configured namespace).
     */
    public function v5(string $name, Uuid|UuidNamespace|string|null $namespace = null): Uuid
    {
        return Uuid::v5($namespace ?? $this->defaultNamespace, $name);
    }

    /**
     * Deterministic name-based SHA-256 UUIDv8 under `$namespace` (defaults to the configured namespace).
     */
    public function v8Sha256(string $name, Uuid|UuidNamespace|string|null $namespace = null): Uuid
    {
        return Uuid::v8Sha256($namespace ?? $this->defaultNamespace, $name);
    }

    /**
     * Keyed, unforgeable UUIDv8 using the configured `UID_HMAC_SECRET`.
     */
    public function v8Hmac(string $data): Uuid
    {
        if ($this->hmacSecret === '') {
            throw new InvalidUidException('UID HMAC secret is not configured (set UID_HMAC_SECRET in .env).');
        }

        return Uuid::v8Hmac($this->hmacSecret, $data);
    }

    public function v8Sharded(?int $shardId = null, ?DateTimeInterface $time = null): Uuid
    {
        return Uuid::v8Sharded($shardId ?? $this->defaultShardId, $time);
    }

    public function ulid(?DateTimeInterface $time = null): Ulid
    {
        if ($time !== null || !$this->monotonic) {
            return Ulid::generate($time);
        }

        return ($this->ulidGenerator ??= new MonotonicUlidGenerator())->next();
    }

    public function typeId(?string $prefix = null): TypeId
    {
        return TypeId::fromUuid($prefix ?? $this->defaultTypeIdPrefix, $this->v7());
    }

    public function nanoId(?int $size = null, ?string $alphabet = null): NanoId
    {
        return NanoId::generate($size ?? $this->nanoIdSize, $alphabet ?? $this->nanoIdAlphabet);
    }

    public function ksuid(?DateTimeInterface $time = null): Ksuid
    {
        return Ksuid::generate($time);
    }

    public function snowflake(): SnowflakeId
    {
        return ($this->snowflakeGenerator ??= new SnowflakeGenerator(
            nodeId: $this->snowflakeNodeId,
            epochMs: $this->snowflakeEpochMs,
            maxClockDriftMs: $this->snowflakeMaxClockDriftMs,
        ))->next();
    }

    /**
     * Auto-detects and parses any supported identifier string, returning `null` when unrecognized.
     *
     * Detection order: UUID (canonical / braced / URN / 32-hex) -> TypeID (`prefix_...`) -> ULID (26 Crockford)
     * -> KSUID (27 Base62) -> Snowflake (decimal digits).
     */
    public function detect(string $value): ?UidInterface
    {
        $trimmed = \trim($value);
        $len = \strlen($trimmed);
        if ($len === 0) {
            return null;
        }

        if ($len === 36 || $len === 38 || $len === 45 || ($len === 32 && \ctype_xdigit($trimmed))) {
            $uuid = Uuid::tryFrom($trimmed);
            if ($uuid !== null) {
                return $uuid;
            }
        }

        if (\str_contains($trimmed, '_')) {
            return TypeId::tryFrom($trimmed);
        }

        if ($len === 26) {
            return Ulid::tryFrom($trimmed) ?? TypeId::tryFrom($trimmed);
        }

        if ($len === Ksuid::STRING_LENGTH && Ksuid::isValid($trimmed)) {
            return Ksuid::fromString($trimmed);
        }

        if (\ctype_digit($trimmed)) {
            return SnowflakeId::tryFrom($trimmed, $this->snowflakeEpochMs);
        }

        return null;
    }

    /**
     * Lists configured generator metadata (secrets are never exposed).
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'defaultDriver' => $this->defaultDriver,
            'monotonic' => $this->monotonic,
            'drivers' => self::DRIVERS,
            'typeIdDefaultPrefix' => $this->defaultTypeIdPrefix,
            'nanoId' => [
                'size' => $this->nanoIdSize,
                'entropyBits' => \round(NanoId::entropyBits($this->nanoIdSize, $this->nanoIdAlphabet), 2),
            ],
            'snowflake' => [
                'epochMs' => $this->snowflakeEpochMs,
                'nodeId' => $this->snowflakeNodeId,
                'maxClockDriftMs' => $this->snowflakeMaxClockDriftMs,
            ],
            'v8' => [
                'defaultShardId' => $this->defaultShardId,
                'hmacConfigured' => $this->hmacSecret !== '',
            ],
        ];
    }
}
