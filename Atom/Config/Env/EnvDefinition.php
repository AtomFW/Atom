<?php

declare(strict_types=1);

namespace Atom\Config\Env;

/**
 * One environment variable known to the PHP code: how it is read and where.
 */
final readonly class EnvDefinition
{
    /**
     * @param list<string> $choices Driver names allowed by the `choices` array next to the setting (empty when unrestricted)
     * @param list<string> $configPaths Dot-notation configuration keys fed by this variable (`cache.default`)
     * @param list<string> $locations Relative `file:line` places that read the variable
     */
    public function __construct(
        public string $key,
        public EnvType $type,
        public bool $hasLiteralDefault = false,
        public string|int|float|bool|null $default = null,
        public array $choices = [],
        public array $configPaths = [],
        public array $locations = [],
    ) {
    }
}
