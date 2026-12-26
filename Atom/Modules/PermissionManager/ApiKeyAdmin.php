<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\Log\T4LOG;
use Atom\Permission\PermissionPattern;
use InvalidArgumentException;

/**
 * Making and removing keys for programs. A person with the permission `permissions.keys` makes them only for themselves.
 *
 * A key never gives more than its owner may do at the moment of use, because the permissions written in it only narrow
 * the ones of the owner. It cannot change permissions, nor make further keys.
 */
final readonly class ApiKeyAdmin
{
    private const int MAX_KEYS = 50;
    private const int MAX_PERMISSIONS = 100;

    public function __construct(
        private AccessStore $store,
        private ApiKeys $keys,
        private DatabasePermissionSource $source,
        private PermissionParts $parts,
        private ActorRights $rights,
        private ?T4LOG $log = null,
    ) {
    }

    /**
     * @param string $name What uses the key, such as `Warehouse scanner`
     * @param list<string> $permissions Names or groups such as `articles.*`; `*` means everything the owner may do
     * @param int|null $until Unix time when the key stops working
     * @return array{id: int, key: string} The key is shown only here
     */
    public function create(int $userId, string $name, array $permissions, ?int $until = null): array
    {
        $this->parts->assertOn('apiKeys');
        $name = \trim($name);
        if ($name === '' || !\mb_check_encoding($name, 'UTF-8') || \mb_strlen($name) > 80 || \preg_match('/\p{Cc}/u', $name) === 1) {
            throw PermissionChangeException::invalid('A key needs a name of up to 80 characters.');
        }
        $permissions = \array_values(\array_unique($permissions));
        if ($permissions === [] || \count($permissions) > self::MAX_PERMISSIONS) {
            throw PermissionChangeException::invalid('A key needs from 1 to ' . self::MAX_PERMISSIONS . ' permissions, for example articles.view.');
        }
        foreach ($permissions as $permission) {
            try {
                $this->source->configuredBook()->assertPermissionKnown(PermissionPattern::assertPattern($permission));
            } catch (InvalidArgumentException $e) {
                throw PermissionChangeException::invalid($e->getMessage());
            }
        }
        if ($until !== null && $until <= \time()) {
            throw PermissionChangeException::invalid('The end must be in the future.');
        }

        return $this->store->change(function () use ($userId, $name, $permissions, $until): array {
            if (!$this->rights->actor->isTrusted() && $this->rights->actor->userId !== $userId) {
                throw PermissionChangeException::forbidden('A key can be made only for oneself.');
            }
            $this->rights->assertMay('permissions.keys');
            $this->rights->assertUserExists($userId);
            if (\count($this->keys->of($userId)) >= self::MAX_KEYS) {
                throw PermissionChangeException::invalid('One person may have up to ' . self::MAX_KEYS . ' keys.');
            }
            $made = $this->keys->add($userId, $name, $permissions, $until);
            $this->record('key.create', $userId, ['key' => $made['id'], 'name' => $name, 'permissions' => $permissions, 'until' => $until]);

            return $made;
        });
    }

    /**
     * @return list<array{id: int, name: string, permissions: list<string>, created_at: int, expires_at: int|null, last_used_at: int|null}>
     */
    public function of(int $userId): array
    {
        $this->parts->assertOn('apiKeys');
        if ($this->rights->actor->userId !== $userId) {
            $this->rights->assertMay('permissions.view');
        }

        return $this->keys->of($userId);
    }

    /**
     * Removes a key at once. Everybody may remove their own keys; keys of others need the permission `permissions.users`.
     */
    public function remove(int $userId, int $id): void
    {
        $this->parts->assertOn('apiKeys');
        $this->store->change(function () use ($userId, $id): void {
            if ($this->rights->actor->userId !== $userId) {
                $actor = $this->rights->assertMay('permissions.users');
                if ($actor !== null && !$actor->grants()->covers($this->rights->sheetOf($userId)->grants())) {
                    throw PermissionChangeException::forbidden('Nobody can change a person or a role that may do more than they may.');
                }
            }
            if (!$this->keys->remove($userId, $id)) {
                throw PermissionChangeException::notFound('This person has no such key.');
            }
            $this->record('key.remove', $userId, ['key' => $id]);
        });
    }

    /**
     * @param array<string, mixed> $details
     */
    private function record(string $action, int $userId, array $details): void
    {
        $actor = $this->rights->actor;
        if ($this->parts->history) {
            $this->store->addHistory($actor, $action, $userId, '', '', '', $details);
        }
        $this->log?->notice('API keys changed: {action}', [
            'action' => $action,
            'actor_id' => $actor->userId,
            'actor' => $actor->name,
            'user_id' => $userId,
            'key' => $details['key'],
        ]);
    }
}
