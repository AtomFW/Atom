<?php

declare(strict_types=1);

namespace Atom\Modules\Audit;

/**
 * One finding of the audit. It names variables, files and lines, never a value that could be secret.
 */
final readonly class Finding
{
    public function __construct(
        public Severity $severity,
        public string $message,
        public string $advice = '',
        /** File, line, variable or setting */
        public string $place = '',
    ) {
    }

    public static function error(string $message, string $advice = '', string $place = ''): self
    {
        return new self(Severity::Error, $message, $advice, $place);
    }

    public static function warning(string $message, string $advice = '', string $place = ''): self
    {
        return new self(Severity::Warning, $message, $advice, $place);
    }

    public static function info(string $message, string $advice = '', string $place = ''): self
    {
        return new self(Severity::Info, $message, $advice, $place);
    }

    /**
     * @return array{severity: string, place: string, message: string, advice: string}
     */
    public function toArray(): array
    {
        return ['severity' => $this->severity->value, 'place' => $this->place, 'message' => $this->message, 'advice' => $this->advice];
    }
}
