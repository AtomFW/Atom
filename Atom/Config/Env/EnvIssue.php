<?php

declare(strict_types=1);

namespace Atom\Config\Env;

/**
 * One finding of the `.env` check. Messages name the variable and the line, never the value.
 */
final readonly class EnvIssue
{
    public const string ERROR = 'error';
    public const string WARNING = 'warning';
    public const string INFO = 'info';

    public function __construct(
        public string $severity,
        public string $message,
        public string $key = '',
        public ?int $line = null,
    ) {
    }

    /**
     * @return array{severity: string, key: string, line: int|null, message: string}
     */
    public function toArray(): array
    {
        return ['severity' => $this->severity, 'key' => $this->key, 'line' => $this->line, 'message' => $this->message];
    }
}
