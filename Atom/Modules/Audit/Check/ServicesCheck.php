<?php

declare(strict_types=1);

namespace Atom\Modules\Audit\Check;

use Atom\Atom;
use Atom\DataBase\Database;
use Atom\DataBase\Migrations;
use Atom\DateTime\DateTime;
use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Finding;
use Atom\Modules\ModuleMigrationRunner;
use Override;
use Throwable;

/**
 * The database with its migrations, and Redis. It only reads; `migrate:status` makes the table of migrations when there is none.
 */
final readonly class ServicesCheck implements AuditCheckInterface
{
    /** Files whose choice may be Redis, with the module that uses them */
    private const array REDIS = ['cache' => null, 'session' => null, 'cluster' => 'AtomCluster', 'exchange' => 'AtomExchange', 'oauth' => 'OAuth', 'cron' => 'Cron'];

    private const float SECONDS_FOR_REDIS = 1.0;

    #[Override]
    public function area(): string
    {
        return 'services';
    }

    #[Override]
    public function check(AuditContext $context): iterable
    {
        yield from $this->redis($context);
        try {
            $database = $context->database();
            if ($database !== null) {
                yield from $this->migrations($context, $database);
            }
        } catch (Throwable $e) {
            // The text of the error contains the name of the user and sometimes the address.
            yield Finding::error(
                'The database does not answer or refuses the query (' . $e::class . ', code ' . $e->getCode() . ').',
                'Check the variables DB_* in .env and whether the database server works.',
                'config/database.php',
            );
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function migrations(AuditContext $context, Database $database): iterable
    {
        $pending = \array_column(new Migrations($database, new DateTime())->pending($context->path('migrations')), 'migration');
        if ($pending !== []) {
            yield Finding::warning(
                'Migrations not applied: ' . self::shorten($pending) . '.',
                'Make a copy of the database, then run: php atom.php migrate',
                'migrations',
            );
        }

        $byModule = [];
        foreach (new ModuleMigrationRunner($database, $database->getPrefix(), $context->path('Atom/Modules'))->pending() as $row) {
            if ($context->isModuleOn($row['module'])) {
                $byModule[] = "{$row['module']}:{$row['migration']}";
            }
        }
        if ($byModule !== []) {
            yield Finding::warning(
                'Migrations of modules not applied: ' . self::shorten($byModule) . '.',
                'Make a copy of the database, then run: php atom.php module:migrate',
                'migrations',
            );
        }
    }

    /**
     * @param list<string> $names
     */
    private static function shorten(array $names): string
    {
        return \implode(', ', \array_slice($names, 0, 6)) . (\count($names) > 6 ? ' and ' . (\count($names) - 6) . ' more' : '');
    }

    /**
     * @return iterable<Finding>
     */
    private function redis(AuditContext $context): iterable
    {
        $users = [];
        foreach (self::REDIS as $name => $module) {
            $config = $context->config($name);
            $isOn = Atom::resolveFlag($config->all()['on'] ?? true) && ($module === null || $context->isModuleOn($module));
            $redis = $context->chosen($name);
            if ($isOn && $redis->string('driver') === 'redis') {
                $users[$redis->string('host', '127.0.0.1') . ':' . $redis->int('port', 6379)][] = $name;
            }
        }
        foreach ($users as $address => $names) {
            if (!self::answers($address)) {
                yield Finding::error(
                    "Redis at {$address} does not answer. It is chosen in: " . \implode(', ', $names) . '.',
                    'Start Redis, correct its address in .env, or choose another driver.',
                    'config/' . $names[0] . '.php',
                );
            }
        }
    }

    private static function answers(string $address): bool
    {
        $connection = @\stream_socket_client("tcp://{$address}", timeout: self::SECONDS_FOR_REDIS);
        if (!\is_resource($connection)) {
            return false;
        }
        \fclose($connection);

        return true;
    }
}
