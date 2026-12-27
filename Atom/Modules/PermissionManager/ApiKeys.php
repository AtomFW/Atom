<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\DataBase\Database;
use Atom\DataBase\Row;
use SensitiveParameter;

/**
 * Keys with which programs act for a person (header `X-API-Key: atk_<number>_<secret>`). The database holds only a hash
 * of the secret, so a key is shown once, when it is made.
 */
final readonly class ApiKeys
{
    /** Keys with another beginning belong to the application, for example the ones from `config/atpi.php`. */
    public const string PREFIX = 'atk_';
    public const string TABLE = 'permission_api_keys';

    /** The time of the last use is written at most this often. */
    private const int USE_NOTED_EVERY = 300;

    public function __construct(private Database $database)
    {
    }

    /**
     * @param list<string> $permissions
     * @return array{id: int, key: string}
     */
    public function add(int $userId, string $name, array $permissions, ?int $until): array
    {
        $secret = \bin2hex(\random_bytes(32));
        $id = (int) $this->database->insertRow(self::TABLE, [
            'user_id' => $userId,
            'name' => $name,
            'key_hash' => \hash('sha256', $secret),
            'permissions' => \implode(',', $permissions),
            'created_at' => \time(),
            'expires_at' => $until,
        ]);

        return ['id' => $id, 'key' => self::PREFIX . "{$id}_{$secret}"];
    }

    /**
     * @return list<array{id: int, name: string, permissions: list<string>, created_at: int, expires_at: int|null, last_used_at: int|null}>
     */
    public function of(int $userId): array
    {
        return \array_map(static function (array $row): array {
            $saved = new Row($row);

            return [
                'id' => $saved->int('id'),
                'name' => $saved->string('name'),
                'permissions' => \explode(',', $saved->string('permissions')),
                'created_at' => $saved->int('created_at'),
                'expires_at' => $saved->intOrNull('expires_at'),
                'last_used_at' => $saved->intOrNull('last_used_at'),
            ];
        }, $this->database->fetchRows(self::TABLE, ['user_id' => $userId], orderBy: 'id', limit: 0));
    }

    public function remove(int $userId, int $id): bool
    {
        return $this->database->deleteRows(self::TABLE, ['id' => $id, 'user_id' => $userId]) > 0;
    }

    /**
     * Finds whose key it is and what it may be used for.
     *
     * @return array{user_id: int, permissions: list<string>}|null Null when the key is wrong, ended or was removed
     */
    public function read(#[SensitiveParameter] string $key): ?array
    {
        if (\preg_match('/^' . self::PREFIX . '([1-9]\d{0,17})_([0-9a-f]{64})$/D', $key, $parts) !== 1) {
            return null;
        }
        $row = $this->database->fetchRow(self::TABLE, ['id' => (int) $parts[1]]);
        if ($row === null) {
            return null;
        }
        $saved = new Row($row);
        if (!\hash_equals($saved->string('key_hash'), \hash('sha256', $parts[2]))) {
            return null;
        }
        $now = \time();
        $expiresAt = $saved->intOrNull('expires_at');
        if ($expiresAt !== null && $expiresAt <= $now) {
            return null;
        }
        if ($saved->int('last_used_at') <= $now - self::USE_NOTED_EVERY) {
            $this->database->updateRows(self::TABLE, ['last_used_at' => $now], ['id' => $saved->int('id')]);
        }

        return ['user_id' => $saved->int('user_id'), 'permissions' => \explode(',', $saved->string('permissions'))];
    }
}
