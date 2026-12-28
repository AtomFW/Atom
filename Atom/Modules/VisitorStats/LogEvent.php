<?php

declare(strict_types=1);

namespace Atom\Modules\VisitorStats;

use Atom\AllowedValue\AllowedValues;
use Atom\Config\Settings;
use Atom\DataBase\AutoMapped;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\Log\T4LOG;
use Atom\Security\SafetyDataStructureVariable;
use Atom\Server\ServerIdentity;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

use function array_any;
use function is_array;
use function json_encode;
use function str_contains;
use function strtolower;
use function trim;

/**
 * Audit & system event logger persisting structured events into `system_events` when DB is active,
 * or writing redacted structured entries directly to `T4LOG` in `noDB` / `microservice` mode.
 */
final readonly class LogEvent
{
    private const array SENSITIVE_KEYS = [
        'password',
        'secret',
        'token',
        'api_key',
        'apikey',
        'authorization',
        'cookie',
    ];

    /**
     * @return array<string, string>
     */
    protected static function attributesTypes(): array
    {
        return [
            'ip' => 'binary',
            'event_time' => 'datetime',
            'metadata' => 'json',
            'event_type' => 'string',
            'user_id' => 'integer',
            'entity_id' => 'integer',
            'new_values' => 'json',
            'old_values' => 'json',
        ];
    }

    public function __construct(
        private ?Database $database,
        private T4LOG $log,
        private DateTime $datetime,
        protected ?SafetyDataStructureVariable $cache = null,
        private bool $account = true,
        private int $idUser = 1,
        private int $connectionIpId = 0,
        private ?ServerIdentity $server = null,
        private string $tableName = 'system_events',
        private bool $noDb = false,
    ) {
    }

    /**
     * Returns the logger for another visitor. An empty identifier means a guest.
     */
    public function forUser(int|string|null $userId): self
    {
        $isGuest = $userId === null || $userId === '' || (int) $userId <= 0;

        return new self(
            database: $this->database,
            log: $this->log,
            datetime: $this->datetime,
            cache: $this->cache,
            account: $isGuest,
            idUser: $isGuest ? ($this->isNoDb() ? 0 : 1) : (int) $userId,
            connectionIpId: $this->connectionIpId,
            server: $this->server,
            tableName: $this->tableName,
            noDb: $this->noDb,
        );
    }

    public function isNoDb(): bool
    {
        return $this->noDb || $this->database === null;
    }

    /**
     * The event type, severity and actor are names from the table `allowed_values` (lists `system_events.*`), for example
     * `add('server', 'server_reload', 'info', 'admin', 'Reloaded by hand')`, or their numbers.
     *
     * @param array<string, mixed>|null $newValues
     * @param array<string, mixed>|null $oldValues
     * @param array<string, mixed>|null $metadata
     */
    public function add(
        string $entityType,
        int|string $eventTypeId,
        int|string $severityId,
        int|string $actorTypeId,
        string $description,
        ?string $actorName = null,
        ?int $entityId = null,
        ?array $newValues = null,
        ?array $oldValues = null,
        ?array $metadata = null,
    ): int {
        $this->verifyData(
            $entityType,
            $eventTypeId,
            $severityId,
            $actorTypeId,
            $description,
            $actorName,
            $entityId,
            $newValues,
            $oldValues,
            $metadata,
        );

        if ($this->noDb || $this->database === null) {
            $this->writeEventToLogger(
                $entityType,
                $eventTypeId,
                $severityId,
                $actorTypeId,
                $description,
                $actorName,
                $entityId,
                $newValues,
                $oldValues,
                $metadata,
            );

            return 0;
        }

        try {
            $normalizeData = $this->dataStructure(
                $entityType,
                $this->idOf('event_type_id', $eventTypeId),
                $this->idOf('severity_id', $severityId),
                $this->idOf('actor_type_id', $actorTypeId),
                $description,
                $actorName,
                $entityId,
                $newValues,
                $oldValues,
                $metadata,
            );

            $types = self::attributesTypes();
            foreach ($normalizeData as $key => $value) {
                if (isset($types[$key])) {
                    $normalizeData[$key] = AutoMapped::mapValueFromPHP($value, $types[$key]);
                }
            }

            return (int) $this->database->insertRow($this->tableName, $normalizeData, ['server_uuid' => 'binary']);
        } catch (Throwable $e) {
            $this->log->error('Failed to store event.', [
                'event_type_id' => $eventTypeId,
                'severity_id' => $severityId,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'actor_type_id' => $actorTypeId,
                'actor_name' => $actorName,
                'description' => $description,
                'old_values' => self::redactArray($oldValues),
                'new_values' => self::redactArray($newValues),
                'metadata' => self::redactArray($metadata),
                'exception' => $e,
            ]);

            throw $e;
        }
    }

    /**
     * Writes the event directly into standard `T4LOG` files without any database interaction.
     *
     * @param array<string, mixed>|null $newValues
     * @param array<string, mixed>|null $oldValues
     * @param array<string, mixed>|null $metadata
     */
    private function writeEventToLogger(
        string $entityType,
        int|string $eventTypeId,
        int|string $severityId,
        int|string $actorTypeId,
        string $description,
        ?string $actorName,
        ?int $entityId,
        ?array $newValues,
        ?array $oldValues,
        ?array $metadata,
    ): void {
        $context = [
            'mode' => 'noDB',
            'event_time' => $this->datetime->now()->toSQL(),
            'event_type_id' => $eventTypeId,
            'severity_id' => $severityId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'actor_type_id' => $actorTypeId,
            'actor_id' => $this->account ? 1 : $this->idUser,
            'actor_name' => $actorName,
            'description' => $description,
            'old_values' => self::redactArray($oldValues),
            'new_values' => self::redactArray($newValues),
            'metadata' => self::redactArray($metadata),
        ];

        // Without a database the names cannot be read, so the numbers of `at0012_insert_allowed_values` are written here.
        match ($severityId) {
            'warning', 'security', 35, 38 => $this->log->warning($description, $context),
            'error', 36 => $this->log->error($description, $context),
            'critical', 37 => $this->log->critical($description, $context),
            default => $this->log->info($description, $context),
        };
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>|null
     */
    private static function redactArray(?array $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        $clean = [];
        foreach ($payload as $key => $val) {
            $lowKey = strtolower((string) $key);
            $isSensitive = array_any(
                self::SENSITIVE_KEYS,
                static fn(string $token): bool => str_contains($lowKey, $token)
            );
            $clean[$key] = $isSensitive ? '[REDACTED]' : (is_array($val) ? self::redactArray(Settings::of($val)->all()) : $val);
        }

        return $clean;
    }

    protected function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->datetime->getTimezone());
    }

    private function assertName(?string $name, string $eventType): void
    {
        if ($name !== null && trim($name) === '') {
            throw new InvalidArgumentException("Name of event ({$eventType}) must not be empty.");
        }
    }

    protected function assertUserId(int $userId): void
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('User ID must be greater than zero.');
        }
    }

    /**
     * @param string $column List `system_events.<column>`
     */
    private function idOf(string $column, int|string $value): int
    {
        if (\is_int($value)) {
            return $value;
        }
        if ($this->cache === null) {
            throw new InvalidArgumentException("The name \"{$value}\" cannot be used, because this log does not know the table allowed_values.");
        }

        return new AllowedValues($this->cache)->list("system_events.{$column}")->id($value);
    }

    private function assertId(int|string|null $number, string $eventName): void
    {
        if ($number !== null && ($number === '' || (\is_int($number) && $number <= 0))) {
            throw new InvalidArgumentException("Event ({$eventName}) ID must be greater than zero.");
        }
    }

    /**
     * @param array<string, mixed>|null $array
     */
    private function assertArray(?array $array, string $eventName): void
    {
        // Typed nullable array already guaranteed by PHP 8.6 strict_types; kept for reflection/API compatibility.
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function encodeContext(array $context): ?string
    {
        if ($context === []) {
            return null;
        }

        return json_encode($context, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, mixed>|null $newValues
     * @param array<string, mixed>|null $oldValues
     * @param array<string, mixed>|null $metadata
     * @return array<string, mixed>
     */
    private function dataStructure(
        string $entityType,
        int $eventTypeId,
        int $severityId,
        int $actorTypeId,
        string $description,
        ?string $actorName = null,
        ?int $entityId = null,
        ?array $newValues = null,
        ?array $oldValues = null,
        ?array $metadata = null,
    ): array {
        return [
            'event_time' => $this->datetime->now()->toSQL(),
            'event_type_id' => $eventTypeId,
            'severity_id' => $severityId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'actor_type_id' => $actorTypeId,
            'actor_id' => $this->account ? 1 : $this->idUser,
            'actor_name' => $actorName,
            'ip_address_id' => $this->connectionIpId,
            'description' => $description,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'server_uuid' => ($this->server ?? ServerIdentity::current())->toBinary(),
            'is_add_from_server' => $this->account ? 1 : 0,
            'metadata' => $metadata,
        ];
    }

    /**
     * @param array<string, mixed>|null $newValues
     * @param array<string, mixed>|null $oldValues
     * @param array<string, mixed>|null $metadata
     */
    private function verifyData(
        string $entityType,
        int|string $eventTypeId,
        int|string $severityId,
        int|string $actorTypeId,
        string $description,
        ?string $actorName = null,
        ?int $entityId = null,
        ?array $newValues = null,
        ?array $oldValues = null,
        ?array $metadata = null,
    ): void {
        $this->assertName($entityType, 'entityType');
        $this->assertId($eventTypeId, 'eventTypeId');
        $this->assertId($severityId, 'severityId');
        $this->assertId($actorTypeId, 'actorTypeId');
        $this->assertName($description, 'description');
        $this->assertName($actorName, 'actorName');
        $this->assertId($entityId, 'entityId');
        $this->assertArray($newValues, 'newValues');
        $this->assertArray($oldValues, 'oldValues');
        $this->assertArray($metadata, 'metadata');
    }
}
