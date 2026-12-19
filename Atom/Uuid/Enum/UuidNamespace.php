<?php

declare(strict_types=1);

namespace Atom\Uuid\Enum;

use Atom\Uuid\Uuid;

/**
 * Standard RFC 9562 Appendix A.9 well-known namespace UUIDs for deterministic v3, v5, and v8 generation.
 */
enum UuidNamespace: string
{
    case Dns = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';
    case Url = '6ba7b811-9dad-11d1-80b4-00c04fd430c8';
    case Oid = '6ba7b812-9dad-11d1-80b4-00c04fd430c8';
    case X500 = '6ba7b814-9dad-11d1-80b4-00c04fd430c8';

    /**
     * Returns the immutable `Uuid` value object for this namespace.
     */
    public function toUuid(): Uuid
    {
        return new Uuid($this->value);
    }

    /**
     * Returns the 16-byte binary representation of this namespace.
     */
    public function toBinary(): string
    {
        $hex = \str_replace('-', '', $this->value);
        /** @var string $bin */
        $bin = \hex2bin($hex);

        return $bin;
    }
}
