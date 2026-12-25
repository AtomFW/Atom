<?php

declare(strict_types=1);

namespace Atom\Config\Env;

/**
 * Value type an environment variable is read as by the PHP code (cast or default of its `env()` call).
 */
enum EnvType: string
{
    case Boolean = 'bool';
    case Integer = 'int';
    case Decimal = 'float';
    case Text = 'string';

    /**
     * Tells whether the raw `.env` text means what its author intended once PHP casts it.
     *
     * `(bool) 'off'` is true and `(int) 'ten'` is 0, so such values are reported instead of being silently misread.
     */
    public function accepts(string $raw): bool
    {
        $value = \strtolower(\trim($raw));

        return match ($this) {
            self::Boolean => \in_array(
                $value,
                ['true', '(true)', 'false', '(false)', '1', '0', '', 'null', '(null)', 'empty', '(empty)'],
                true,
            ),
            self::Integer => \preg_match('/^[+-]?\d{1,18}$/', $value) === 1,
            self::Decimal => \is_numeric($value),
            self::Text => true,
        };
    }

    /**
     * Converts an accepted value to the form written to `.env`.
     */
    public function canonical(string $raw): string
    {
        if ($this !== self::Boolean) {
            return $this === self::Text ? $raw : \trim($raw);
        }

        return \in_array(\strtolower(\trim($raw)), ['true', '(true)', '1'], true) ? 'true' : 'false';
    }
}
