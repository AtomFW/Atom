<?php

declare(strict_types=1);

namespace Atom\Modules\NameGenerator;

use InvalidArgumentException;
use Random\Engine\Secure;
use Random\Randomizer;

/**
 * Cryptographically secure random identifier / token / name generator for PHP 8.6+.
 */
final readonly class Name
{
    public const string VERSION = '1.0.0';

    private const string ALPHANUMERIC = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    /**
     * Generates a cryptographically secure random alphanumeric name of clamped length.
     *
     * @throws InvalidArgumentException When the prefix could lead to another folder, because the name may be used for a file
     */
    public function generate(int $length = 16, string $prefix = ''): string
    {
        if (\str_contains($prefix, '..') || \preg_match('/[\/\\\\\x00-\x1F\x7F]/', $prefix) === 1) {
            throw new InvalidArgumentException('The prefix of a name must not contain "/", "\\", ".." or control characters.');
        }
        $safeLength = \clamp($length, 1, 256);
        $randomizer = new Randomizer(new Secure());

        return $prefix . $randomizer->getBytesFromString(self::ALPHANUMERIC, $safeLength);
    }
}
