<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use SensitiveParameter;

/**
 * One variable found in the `.env` file; its value never shows up in dumps.
 */
final readonly class EnvEntry
{
    /**
     * @param string $value Text exactly as written, before `${OTHER}` references are resolved
     * @param int $line Number of the first line of the variable
     */
    public function __construct(
        public string $key,
        #[SensitiveParameter]
        public string $value,
        public int $line,
        public bool $interpolated = false,
        public bool $multiline = false,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['key' => $this->key, 'value' => '[hidden]', 'line' => $this->line];
    }
}
