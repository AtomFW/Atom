<?php

declare(strict_types=1);

namespace Atom\Server;

use Atom\Atom;
use Atom\Config\Settings;
use Atom\Uuid\Enum\UuidNamespace;
use Atom\Uuid\Uuid;
use InvalidArgumentException;
use RuntimeException;

/**
 * Who this server is. Every installation of Atom has its own UUID, also without a cluster, so it is known where a task,
 * an event or an entry in the log comes from.
 *
 *     Atom::$app->server->uuid;
 *
 * The UUID is drawn once, kept in `runtime/state/server.json` and never changed by Atom itself, not even when the name or
 * the address of the machine changes. `APP_SERVER_UUID` in `.env` replaces it, for example in a container without a volume.
 * The file must not be copied to another server; a copy gets its own UUID from `php atom.php server:id --renew`.
 */
final readonly class ServerIdentity
{
    private const string FILE = '/runtime/state/server.json';
    private const int REMEMBERED_HOSTS = 20;

    /**
     * @param list<string> $hosts Names of the machines on which the file was used
     */
    private function __construct(
        public string $uuid,
        public string $hostname,
        /** False when the UUID could not be saved and was made from the name of the machine and the directory. */
        public bool $isStored,
        private string $root,
        private array $hosts = [],
    ) {
    }

    /**
     * Identity of the running application, also in a command that works without the kernel.
     *
     * @param string|null $root Directory of the project when the kernel does not work; null means the one of Atom
     */
    public static function current(?string $root = null): self
    {
        if (isset(Atom::$app) && isset(Atom::$app->server)) {
            return Atom::$app->server;
        }

        $configured = \function_exists('env') ? env('APP_SERVER_UUID') : null;

        return self::ofProject(
            $root ?? (Atom::$ROOT_DIR !== '' ? Atom::$ROOT_DIR : \dirname(__DIR__, 2)),
            \is_string($configured) ? $configured : '',
        );
    }

    /**
     * @param string $configured Value of `APP_SERVER_UUID`; empty means the UUID from the file
     */
    public static function ofProject(string $root, string $configured = ''): self
    {
        $root = \rtrim($root, '/\\');
        $hostname = (string) (\gethostname() ?: 'localhost');
        if (\trim($configured) !== '') {
            $uuid = Uuid::tryFrom(\trim($configured)) ?? throw new InvalidArgumentException('APP_SERVER_UUID is not a UUID.');

            return new self($uuid->toString(), $hostname, true, $root);
        }

        $data = self::data($root . self::FILE);
        $uuid = self::uuidIn($data);
        if ($uuid === null) {
            $data = self::create($root, $hostname);
            $uuid = self::uuidIn($data);
        }

        $hosts = \is_array($data['hosts'] ?? null) ? $data['hosts'] : [];

        return new self(
            $uuid ?? Uuid::v5(UuidNamespace::Oid, "atom-server|{$hostname}|{$root}")->toString(),
            $hostname,
            $uuid !== null,
            $root,
            \array_values(\array_filter($hosts, \is_string(...))),
        );
    }

    /**
     * Gives this server a new UUID, for an installation copied from another server.
     */
    public static function renew(string $root): self
    {
        $root = \rtrim($root, '/\\');
        $hostname = (string) (\gethostname() ?: 'localhost');
        $uuid = Uuid::v7()->toString();
        if (!self::update($root, static fn(): array => self::describe($uuid, $hostname))) {
            throw new RuntimeException('The file ' . $root . self::FILE . ' cannot be written.');
        }

        return new self($uuid, $hostname, true, $root);
    }

    public function toBinary(): string
    {
        return Uuid::fromString($this->uuid)->toBinary();
    }

    /**
     * Notices that the file was made on a machine with another name: the machine was renamed or the project was copied.
     *
     * @return string|null Name of the previous machine, given only once for every new name
     */
    public function noticeNewHost(): ?string
    {
        if ($this->hosts === [] || \in_array($this->hostname, $this->hosts, true)) {
            return null;
        }

        $hosts = \array_slice([...$this->hosts, $this->hostname], -self::REMEMBERED_HOSTS);
        self::update($this->root, static fn(array $data): array => [...$data, 'hosts' => $hosts]);

        return \array_last($this->hosts);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function uuidIn(array $data): ?string
    {
        $uuid = $data['uuid'] ?? null;

        return \is_string($uuid) ? Uuid::tryFrom($uuid)?->toString() : null;
    }

    /**
     * Many processes may start at the same time, so the first one that gets the lock draws the UUID and the others read it.
     *
     * @return array<string, mixed>
     */
    private static function create(string $root, string $hostname): array
    {
        self::update($root, static fn(array $data, bool $isEmpty): ?array => $isEmpty
            ? self::describe(Uuid::v7()->toString(), $hostname)
            : null);

        return self::data($root . self::FILE);
    }

    /**
     * @return array<string, mixed>
     */
    private static function describe(string $uuid, string $hostname): array
    {
        return ['uuid' => $uuid, 'created_at' => \gmdate('Y-m-d\TH:i:s\Z'), 'hosts' => [$hostname]];
    }

    /**
     * @param callable(array<string, mixed>, bool): ?array<string, mixed> $change Null leaves the file as it is, so a damaged
     *     file is never replaced without a decision of the administrator
     */
    private static function update(string $root, callable $change): bool
    {
        $path = $root . self::FILE;
        $directory = \dirname($path);
        if (!\is_dir($directory) && !@\mkdir($directory, 0775, true) && !\is_dir($directory)) {
            return false;
        }

        $file = @\fopen($path, 'c+b');
        if ($file === false) {
            return false;
        }

        try {
            if (!\flock($file, \LOCK_EX)) {
                return false;
            }

            $contents = (string) \stream_get_contents($file);
            $data = $change(self::decode($contents), \trim($contents) === '');
            if ($data === null) {
                return true;
            }

            $json = \json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n";
            \rewind($file);

            return \fwrite($file, $json) === \strlen($json) && \ftruncate($file, \strlen($json)) && \fflush($file);
        } finally {
            \fclose($file);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(string $path): array
    {
        return \is_file($path) ? self::decode((string) @\file_get_contents($path)) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        $data = \json_decode($json, true);

        return Settings::of($data)->all();
    }
}
