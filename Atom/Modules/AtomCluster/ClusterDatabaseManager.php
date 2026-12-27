<?php

declare(strict_types=1);

namespace Atom\Modules\AtomCluster;

use Atom\Config\Settings;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use PDO;
use RuntimeException;
use SensitiveParameter;

/**
 * Provides a unified `Atom\DataBase\Database` interface over a remote shared cluster database
 * (or injected PDO/Database connection) so every Atom node in the cluster interacts with SQL
 * through the exact same `Database` contract.
 */
final class ClusterDatabaseManager
{
    private ?Database $database = null;

    /** @var array<string, mixed> */
    private array $remoteConfig;

    /**
     * @param array<string, mixed> $remoteConfig
     */
    public function __construct(
        #[SensitiveParameter]
        array $remoteConfig = [],
        ?Database $prebuiltDatabase = null,
    ) {
        $this->remoteConfig = $remoteConfig;
        $this->database = $prebuiltDatabase;
    }

    public function isEnabled(): bool
    {
        return $this->database !== null || !empty($this->remoteConfig['on']);
    }

    public function shouldBindAsPrimary(): bool
    {
        return !empty($this->remoteConfig['bindAsPrimary']);
    }

    /**
     * Attaches an existing `PDO` connection wrapped inside the unified `Atom\DataBase\Database` facade.
     */
    public function bindPdo(PDO $pdo, string $prefix = ''): Database
    {
        $db = Database::fromExistingPdo($pdo, $prefix !== '' ? $prefix : Settings::of($this->remoteConfig)->string('prefix'));
        $this->database = $db;

        return $db;
    }

    /**
     * Lazily resolves and returns the unified remote cluster `Database` instance.
     */
    public function connection(?DateTime $datetime = null, string $uri = 'http://localhost'): Database
    {
        if ($this->database !== null) {
            return $this->database;
        }

        if (!$this->isEnabled()) {
            throw new RuntimeException('Remote cluster database is disabled in config/cluster.php.');
        }

        $dt = $datetime ?? new DateTime();
        $remote = Settings::of($this->remoteConfig);
        $dsn = $remote->string('dsn');
        if ($dsn === '') {
            $host = $remote->string('host', '127.0.0.1');
            $port = $remote->int('port', 3306);
            $dbname = $remote->string('dbname', 'AtomCluster');
            $charset = $remote->string('charset', 'utf8mb4');
            $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";
        }

        $timeout = \clamp($remote->int('timeoutSeconds', 5), 1, 60);
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_TIMEOUT => $timeout,
        ];

        $this->database = new Database($dt, [
            'dsn' => $dsn,
            'driver' => $remote->string('driver', 'mysql'),
            'user' => $remote->string('user', 'root'),
            'password' => $remote->string('password'),
            'prefix' => $remote->string('prefix'),
            'options' => $options,
            'uri' => $uri,
            'pool' => $remote->section('pool')->all(),
        ]);

        return $this->database;
    }
}
