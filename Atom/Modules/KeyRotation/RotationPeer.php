<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use InvalidArgumentException;
use Uri\Rfc3986\Uri;

/**
 * Another application allowed to change keys together with this one: its name, address and public keys.
 */
final readonly class RotationPeer
{
    /**
     * @param string $alternateKey Next public key before the change and the previous one just after it
     */
    public function __construct(
        public string $name,
        public string $url,
        public string $publicKey,
        public string $alternateKey = '',
    ) {
        self::assertName($name);
        $address = Uri::parse($url);
        if (
            $address === null
            || !\in_array(\strtolower((string) $address->getScheme()), ['http', 'https'], true)
            || (string) $address->getHost() === ''
            || \preg_match('/[|,\s\'"]/', $url) === 1
        ) {
            throw new InvalidArgumentException("The address of {$name} must begin with https:// or http://, for example https://shop.example.com.");
        }
        foreach ([$publicKey, ...($alternateKey !== '' ? [$alternateKey] : [])] as $key) {
            if (\preg_match('/^[0-9a-f]{64}$/D', $key) !== 1) {
                throw new InvalidArgumentException("The public key of {$name} must have 64 characters. Copy it from keys:setup of that application.");
            }
        }
    }

    public static function assertName(string $name): void
    {
        if (\preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $name) !== 1) {
            throw new InvalidArgumentException('The name of an application may have only letters, digits, dots, hyphens and underscores.');
        }
    }

    /**
     * Reads `KEY_ROTATION_PEERS`: `name|address|public key`, separated by commas.
     *
     * @return array<string, self>
     */
    public static function parseList(string $text): array
    {
        $peers = [];
        foreach (\array_filter(\array_map(\trim(...), \explode(',', $text))) as $entry) {
            $parts = \array_map(\trim(...), \explode('|', $entry));
            if (\count($parts) !== 3) {
                throw new InvalidArgumentException('KEY_ROTATION_PEERS must have entries "name|address|public key" separated by commas.');
            }
            $peers[$parts[0]] = new self($parts[0], $parts[1], ...\explode('+', $parts[2], 2));
        }

        return $peers;
    }

    /**
     * @param array<string, self> $peers
     */
    public static function writeList(array $peers): string
    {
        return \implode(',', \array_map(
            static fn(self $peer): string => "{$peer->name}|{$peer->url}|{$peer->publicKey}" . ($peer->alternateKey !== '' ? '+' . $peer->alternateKey : ''),
            $peers,
        ));
    }

    public function withAlternate(string $key): self
    {
        return new self($this->name, $this->url, $this->publicKey, $key);
    }

    public function swapped(): self
    {
        return $this->alternateKey !== '' ? new self($this->name, $this->url, $this->alternateKey, $this->publicKey) : $this;
    }

    public function host(): string
    {
        return \trim((string) Uri::parse($this->url)?->getHost(), '[]');
    }
}
