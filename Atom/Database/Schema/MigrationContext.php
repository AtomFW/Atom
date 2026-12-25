<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

/**
 * Facts about this installation that seed rows may need.
 */
final readonly class MigrationContext
{
    public string $hostname;

    public string $serverAddress;

    /** UTC time of this run with milliseconds, in the format accepted by every database. */
    public string $now;

    public function __construct(
        public string $domain = 'http://localhost',
        string $serverAddress = '127.0.0.1',
        ?string $hostname = null,
        ?\DateTimeInterface $now = null,
        public string $osName = \PHP_OS_FAMILY,
        public string $osVersion = '',
    ) {
        $address = \trim($serverAddress);
        $this->serverAddress = \filter_var($address, \FILTER_VALIDATE_IP) !== false ? $address : '127.0.0.1';
        $this->hostname = $hostname ?? (string) (\gethostname() ?: 'localhost');
        $utc = \DateTimeImmutable::createFromInterface($now ?? new \DateTimeImmutable())
            ->setTimezone(new \DateTimeZone('UTC'));
        $this->now = $utc->format('Y-m-d H:i:s.v');
    }

    public static function forThisServer(
        string $domain,
        string $serverAddress,
        ?\DateTimeInterface $now = null,
    ): self {
        return new self($domain, $serverAddress, null, $now, \php_uname('s'), \php_uname('r'));
    }
}
