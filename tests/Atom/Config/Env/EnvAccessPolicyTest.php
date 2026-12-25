<?php

declare(strict_types=1);

namespace Tests\Atom\Config\Env;

use Atom\Config\Env\EnvAccess;
use Atom\Config\Env\EnvAccessPolicy;
use Atom\Config\Env\EnvDefinition;
use Atom\Config\Env\EnvType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvAccessPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, EnvAccess, EnvType}>
     */
    public static function variables(): iterable
    {
        $refused = [
            'DB_PASSWORD', 'REDIS_PASSWORD', 'APP_KEY', 'MCP_API_KEY', 'UPDATER_SECRET_KEY', 'OAUTH_CLIENT_SECRET', 'MAIL_PASSWORD',
            'AUTH_TOKEN', 'LOG_AGENT_SALT', 'CLUSTER_REMOTE_DB_DSN', 'DBPASSWORD', 'stripeApiKey', 'SMTP_PASS', 'SLACK_WEBHOOK_URL',
            'DB_USERNAME', 'DB_USER', 'MAIL_USERNAME', 'REDIS_USERNAME',
            'DB_DATABASE', 'DB_DRIVER', 'DB_CONNECTION', 'DB_NAME', 'DB_SOCKET', 'CLUSTER_REMOTE_DB_NAME', 'MONGODB_URI',
            'MAIL_FROM_ADDRESS', 'ADMIN_EMAIL',
        ];
        $readOnly = [
            'DB_HOST', 'DB_PORT', 'REDIS_HOST', 'MAIL_HOST', 'APP_URL', 'APP_ENV', 'APP_DEBUG', 'APP_FORCE_HTTPS', 'SESSION_SECURE',
            'SECURITY_BLOCKER_ON', 'MCP_ENV_ON', 'MCP_ENV_READ_ONLY', 'MCP_ALLOW_WRITE_ACTIONS', 'MODULE_MCP_SERVER', 'APP_RATE_LIMITER',
            'APP_AUTO_MIGRATE', 'UPDATER_BACKUP_ENCRYPT', 'UID_DRIVER', 'FILESYSTEM_DRIVER',
        ];
        $writable = [
            'APP_NAME', 'APP_LOCALE', 'APP_FALLBACK_LOCALE', 'APP_TO_TIMEZONE', 'CACHE_DRIVER', 'CACHE_DEFAULT_TTL', 'PROFILER_ON', 'PROFILER_MODE',
            'APP_SHRINK', 'LOG_LEVEL', 'CRON_TICK_SECONDS', 'DB_POOL_ON', 'DB_POOL_MAX',
        ];

        foreach ([[$refused, EnvAccess::Denied], [$readOnly, EnvAccess::ReadOnly], [$writable, EnvAccess::Writable]] as [$names, $access]) {
            foreach ($names as $name) {
                yield $name => [$name, $access, EnvType::Text];
            }
        }

        yield 'switch about users is not a user name' => ['MODULE_SINGLE_USER', EnvAccess::Writable, EnvType::Boolean];
        yield 'numeric setting with PATH is not a path' => ['LOG_TRACE_PATH_LENGTH', EnvAccess::Writable, EnvType::Integer];
    }

    #[DataProvider('variables')]
    public function testNameDecidesAboutAccess(string $key, EnvAccess $expected, EnvType $type): void
    {
        $rule = new EnvAccessPolicy()->classify($key, new EnvDefinition($key, $type));

        self::assertSame($expected, $rule->access, $rule->reason);
        self::assertSame($expected === EnvAccess::Writable, $rule->reason === '');
    }

    public function testVariableUnknownToThePhpCodeIsRefused(): void
    {
        $rule = new EnvAccessPolicy()->classify('MY_NOTE', null);

        self::assertSame(EnvAccess::Denied, $rule->access);
        self::assertStringContainsString('no PHP file', $rule->reason);
    }

    public function testSettingsAboutSecretsAreNotTakenForTheSecretItself(): void
    {
        $policy = new EnvAccessPolicy();

        self::assertTrue($policy->holdsSecretValue('DB_PASSWORD'));
        self::assertTrue($policy->holdsSecretValue('MCP_API_KEY'));
        self::assertFalse($policy->holdsSecretValue('AUTH_TOKEN_HEADER'));
        self::assertFalse($policy->holdsSecretValue('AUTH_TOKEN_TTL'));
        self::assertFalse($policy->holdsSecretValue('APP_NAME'));
    }
}
