<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

/**
 * What the commands `permission:*` work with.
 */
final readonly class TerminalTools
{
    private function __construct(
        public PermissionAdmin $admin,
        public ApiKeyAdmin $keys,
        public AccessStore $store,
        public DatabasePermissionSource $source,
    ) {
    }

    /**
     * @param array{admin: PermissionAdmin, keys: ApiKeyAdmin, store: AccessStore, source: DatabasePermissionSource, ...} $tools
     */
    public static function of(array $tools): self
    {
        return new self($tools['admin'], $tools['keys'], $tools['store'], $tools['source']);
    }
}
