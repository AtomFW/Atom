<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

/**
 * What a change would do, shown before it is made.
 */
final readonly class PermissionEffect
{
    /**
     * @param list<string> $gained Permissions gained by the person or by the changed role
     * @param list<string> $lost
     * @param list<string> $rolesGained Also inherited ones
     * @param list<string> $rolesLost
     * @param bool $needsApproval Whether the change would wait for a second person
     * @param int $people Number of people who have the changed role
     * @param list<array{user_id: int, in: string, gained: list<string>, lost: list<string>}> $changes Differences of these people
     * @param bool $isComplete False when only the first people were checked
     */
    public function __construct(
        public array $gained,
        public array $lost,
        public array $rolesGained = [],
        public array $rolesLost = [],
        public bool $needsApproval = false,
        public int $people = 1,
        public array $changes = [],
        public bool $isComplete = true,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'gained' => $this->gained,
            'lost' => $this->lost,
            'roles_gained' => $this->rolesGained,
            'roles_lost' => $this->rolesLost,
            'needs_approval' => $this->needsApproval,
            'people' => $this->people,
            'changes' => $this->changes,
            'is_complete' => $this->isComplete,
        ];
    }
}
