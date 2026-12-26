<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\Modules\UserAuth\UserModel;
use InvalidArgumentException;

/**
 * Who changes permissions. A person may do only what their own permissions let them; the terminal and the code of
 * the application (for example an installer) are trusted.
 */
final readonly class PermissionActor
{
    private function __construct(
        public ?int $userId,
        public string $name,
    ) {
    }

    public static function person(UserModel $user): self
    {
        $id = self::idOf($user);

        $name = \trim($user->getDisplayName());

        return new self($id, $name === '' ? "person {$id}" : \mb_substr($name, 0, 120));
    }

    /**
     * The person who asked for a change that is being made now, after a second person agreed.
     */
    public static function requester(int $id, string $name): self
    {
        return new self($id, $name);
    }

    /**
     * Without limits. Never use it for something a visitor asked for.
     */
    public static function trusted(string $name): self
    {
        return new self(null, \mb_substr($name, 0, 120));
    }

    public function isTrusted(): bool
    {
        return $this->userId === null;
    }

    public static function idOf(UserModel $user): int
    {
        $id = $user->{$user::primaryKey()} ?? null;
        if (!\is_numeric($id) || (int) $id <= 0 || (string) (int) $id !== (string) $id) {
            throw new InvalidArgumentException('The permission manager needs people with a positive whole number as the primary key.');
        }

        return (int) $id;
    }
}
