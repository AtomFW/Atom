<?php

declare(strict_types=1);

namespace Atom\Modules\Audit\Check;

use Atom\Config\Settings;
use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Finding;
use Atom\Modules\Audit\Severity;
use Atom\Modules\Updater\Package\PackageSettings;
use Atom\Security\LocalSalt;
use Override;
use SensitiveParameter;

/**
 * Settings that open the application to attacks. A finding names the setting, never the value of a password or a key.
 */
final readonly class SecurityCheck implements AuditCheckInterface
{
    private const int SHORTEST_KEY = 32;

    #[Override]
    public function area(): string
    {
        return 'security';
    }

    #[Override]
    public function check(AuditContext $context): iterable
    {
        yield from $this->application($context);
        yield from $this->session($context);
        yield from $this->agents($context);
        yield from $this->dashboards($context);
        yield from $this->connections($context);
        yield from $this->database($context);
        yield from $this->salts($context);
    }

    /**
     * @return iterable<Finding>
     */
    private function application(AuditContext $context): iterable
    {
        $app = $context->config('app');
        $security = $app->section('security');
        // What is a mistake on a website may be convenient on the computer of a programmer.
        $serious = $context->isProduction() ? Severity::Error : Severity::Info;

        if ($context->isProduction()) {
            if ($app->bool('debug')) {
                yield Finding::error('Visitors see details of errors, with code and paths.', 'Set APP_DEBUG=false.', 'APP_DEBUG');
            }
            $host = self::host($app->string('uri'));
            if (\in_array($host, ['', 'localhost', '127.0.0.1'], true)) {
                yield Finding::warning('The address of the website is not set, so links in e-mails and canonical addresses are wrong.', 'Set APP_URL, or APP_ENV=local on your computer.', 'APP_URL');
            } elseif (!$app->bool('forceHttps') || !\str_starts_with($app->string('uri'), 'https://')) {
                yield Finding::warning('The website works also without encryption.', 'Set APP_URL with https:// and APP_FORCE_HTTPS=true.', 'APP_FORCE_HTTPS');
            }
        }
        if (!$security->bool('on', true)) {
            yield new Finding($serious, 'Security headers are off.', 'Set APP_SECURITY_HEADERS=true.', 'APP_SECURITY_HEADERS');
        }
        if (!$security->section('csrf')->bool('on', true)) {
            yield new Finding($serious, 'Another website can send forms in the name of a signed-in person.', 'Set APP_SECURITY_CSRF=true.', 'APP_SECURITY_CSRF');
        }
        if (!$security->section('rateLimiter')->bool('on', true)) {
            yield new Finding($serious, 'The number of requests from one address is not limited.', 'Set APP_RATE_LIMITER=true.', 'APP_RATE_LIMITER');
        }
        if (self::isForEverybody($security->all()['trustedProxies'] ?? '')) {
            yield Finding::error('Every visitor can give a false address of the computer, and so avoid limits and bans.', 'Write only the addresses of your proxy servers.', 'APP_TRUSTED_PROXIES');
        }
        $authorization = $context->config('auth');
        if (!$authorization->section('lockout')->bool('on', true)) {
            yield new Finding($serious, 'Passwords can be guessed without a limit.', 'Set AUTH_LOCKOUT_ON=true.', 'AUTH_LOCKOUT_ON');
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function session(AuditContext $context): iterable
    {
        $session = $context->config('session');
        $address = $context->config('app')->string('uri');
        $isLocal = \in_array(self::host($address), ['', 'localhost', '127.0.0.1'], true);
        $sameSite = \strtolower($session->string('sameSite', 'lax'));

        if (!$session->bool('secure', true)) {
            if ($sameSite === 'none') {
                yield Finding::error('Browsers refuse a cookie with SameSite=none that is not secure, so nobody can sign in.', 'Set SESSION_SECURE=true.', 'SESSION_SECURE');
            } elseif (\str_starts_with($address, 'https://') && !$isLocal) {
                yield Finding::warning('The session cookie is sent also without encryption.', 'Set SESSION_SECURE=true.', 'SESSION_SECURE');
            }
        } elseif (\str_starts_with($address, 'http://') && !$isLocal) {
            yield Finding::warning('The browser does not send a secure cookie to an address with http://, so nobody can sign in.', 'Use https:// in APP_URL.', 'SESSION_SECURE');
        }
        if (!$session->bool('httpOnly', true)) {
            yield Finding::warning('Scripts on the page can read the session cookie.', 'Set SESSION_HTTP_ONLY=true.', 'SESSION_HTTP_ONLY');
        }
        if (!$session->bool('newSessionWhenLogin', true) || !$session->bool('useStrictMode', true)) {
            yield Finding::warning('An attacker can prepare a session in which a person then signs in.', 'Set SESSION_NEW_SESSION_WHEN_LOGIN=true and SESSION_USE_STRICT_MODE=true.', 'config/session.php');
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function agents(AuditContext $context): iterable
    {
        $mcp = $context->config('mcp');
        if (!$mcp->bool('on') || !$context->isModuleOn('McpServer')) {
            return;
        }
        $login = $mcp->section('auth');
        $allowed = $mcp->section('permissions');
        $key = $login->string('apiKey');
        if (!$login->bool('on', true)) {
            yield Finding::error('Agents do not have to give a key.', 'Set MCP_AUTH_ON=true and MCP_API_KEY.', 'MCP_AUTH_ON');
        } elseif ($key === '' && !$login->bool('allowOAuthBearer', true)) {
            yield Finding::warning('No agent can connect over HTTP, because there is no key.', 'Set MCP_API_KEY.', 'MCP_API_KEY');
        }
        yield from self::shortKey('MCP_API_KEY', $key);
        if (self::isForEverybody($login->all()['allowedIps'] ?? '')) {
            yield Finding::warning('Agents may connect from every address.', 'Write their addresses in MCP_ALLOWED_IPS.', 'MCP_ALLOWED_IPS');
        }
        $token = $context->config('updater')->section('package')->string('token');
        if ($token !== '' && $context->isModuleOn('Updater') && $allowed->bool('allowWriteActions')) {
            yield \strlen($token) < PackageSettings::SHORTEST_TOKEN
                ? Finding::warning('The token for updates is too short, so agents cannot send updates.', 'Draw a new one with: php atom.php updater:token-generate', 'UPDATER_PACKAGE_TOKEN')
                : Finding::info('Agents that know the token may replace files of the application.', 'Leave UPDATER_PACKAGE_TOKEN empty when updates are not sent this way.', 'UPDATER_PACKAGE_TOKEN');
        }
        $switches = [
            'allowClassInvocation' => ['MCP_ALLOW_CLASS_INVOCATION', 'Agents may run methods of PHP classes, so they can do everything the application can.'],
            'allowTerminalCommands' => ['MCP_ALLOW_TERMINAL', 'Agents may run commands of the terminal.'],
            'allowBuild' => ['MCP_ALLOW_BUILD', 'Agents may create templates, routes and classes in the project.'],
        ];
        foreach ($switches as $name => [$variable, $message]) {
            if ($allowed->bool($name)) {
                yield new Finding(
                    $context->isProduction() ? Severity::Warning : Severity::Info,
                    $message,
                    "Set {$variable}=false when it is not needed" . ($context->isProduction() ? ', always on a public website.' : '.'),
                    $variable,
                );
            }
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function dashboards(AuditContext $context): iterable
    {
        $profiler = $context->config('profiler');
        $inspector = $context->config('inspector');
        $dashboards = [
            ['PROFILER', 'PerformanceProfiler', $profiler->bool('on'), $profiler->section('choices')->section('visual')],
            ['TRAFFIC_INSPECTOR', 'TrafficInspector', $inspector->bool('on'), $inspector->section('capture')],
        ];
        foreach ($dashboards as [$variable, $module, $isOn, $settings]) {
            if (!$isOn || !$context->isModuleOn($module)) {
                continue;
            }
            if ($settings->bool('exposeHttpDashboard', true) && self::isForEverybody($settings->all()['allowedIps'] ?? '')) {
                yield Finding::error("Everybody can open the page of the module {$module}.", "Write your address in {$variable}_ALLOWED_IPS.", "{$variable}_ALLOWED_IPS");
            }
            if ($context->isProduction()) {
                yield Finding::warning("The module {$module} works on a public website. It slows every request and keeps its details.", "Set {$variable}_ON=false after the work is done.", "{$variable}_ON");
            }
        }
    }

    /**
     * Keys and addresses used between applications.
     *
     * @return iterable<Finding>
     */
    private function connections(AuditContext $context): iterable
    {
        $atpi = $context->config('atpi');
        $cors = $atpi->section('cors');
        $isOpen = $cors->bool('on', true) && $cors->string('allowOrigin') === '*';
        if ($isOpen && !$cors->bool('allowCredentials')) {
            yield Finding::info('Pages of every website may call the ATPI.', 'When it needs keys or tokens, write one address in ATPI_CORS_ORIGIN or leave it empty.', 'ATPI_CORS_ORIGIN');
        }
        if ($isOpen && $cors->bool('allowCredentials')) {
            yield Finding::error('Every website may use the ATPI together with cookies of the visitor.', 'Write one address in ATPI_CORS_ORIGIN, or set ATPI_CORS_CREDENTIALS=false.', 'ATPI_CORS_ORIGIN');
        }
        if ($atpi->section('auth')->bool('acceptLegacySignature')) {
            yield Finding::warning('Older, weaker signatures are accepted.', 'Set ATPI_ACCEPT_LEGACY_SIGNATURE=false after updating all applications.', 'ATPI_ACCEPT_LEGACY_SIGNATURE');
        }
        yield from self::shortKey('ATPI_HMAC_SECRET', $atpi->section('auth')->string('hmacSecret'));

        $exchange = $context->config('exchange');
        $encryption = $exchange->section('encryption');
        yield from self::shortKey('EXCHANGE_SHARED_SECRET', $encryption->string('sharedSecret'));
        if (
            $exchange->bool('on') && $exchange->section('endpoint')->bool('on') && $context->isModuleOn('AtomExchange')
            && (!$encryption->bool('on', true) || $encryption->string('sharedSecret') === '')
        ) {
            yield Finding::error('Messages from other applications are received without a common key.', 'Set EXCHANGE_ENCRYPTION_ON=true and EXCHANGE_SHARED_SECRET.', 'EXCHANGE_SHARED_SECRET');
        }

        $updater = $context->config('updater')->section('endpoint');
        if ($context->isModuleOn('Updater') && $updater->bool('on')) {
            yield $updater->string('secretKey') === ''
                ? Finding::error('Updates over HTTP are on, but there is no key.', 'Set UPDATER_ENDPOINT_SECRET_KEY, or UPDATER_ENDPOINT_ON=false.', 'UPDATER_ENDPOINT_SECRET_KEY')
                : Finding::info('The application can be updated over HTTP.', 'Set UPDATER_ENDPOINT_ON=false when it is not used.', 'UPDATER_ENDPOINT_ON');
            yield from self::shortKey('UPDATER_ENDPOINT_SECRET_KEY', $updater->string('secretKey'));
        }

        $unsafe = [
            ['EXCHANGE_SOCKET_TLS_VERIFY', $exchange->section('choices')->section('socket')->bool('tlsVerifyPeer', true)],
            ['KEY_ROTATION_VERIFY_TLS', $context->config('rotation')->bool('verifyTls', true)],
            ['MAIL_VERIFY_PEER', $context->config('mail')->section('choices')->section('smtp')->bool('verifyPeer', true)],
        ];
        foreach ($unsafe as [$variable, $isVerified]) {
            if (!$isVerified) {
                yield Finding::warning('The certificate of the other server is not checked, so somebody may read the connection.', "Set {$variable}=true.", $variable);
            }
        }
        if (!$context->config('http')->section('security')->bool('blockPrivateNetworks', true)) {
            yield Finding::warning('An address given by a visitor may lead to servers of the internal network.', 'Set HTTPCLIENT_BLOCK_PRIVATE_NETWORKS=true.', 'HTTPCLIENT_BLOCK_PRIVATE_NETWORKS');
        }
        $pkce = $context->config('oauth')->section('pkce');
        if ($context->isModuleOn('OAuth') && (!$pkce->bool('required', true) || $pkce->bool('allowPlainMethod') || !$pkce->bool('bindStateToSession', true))) {
            yield Finding::warning('Signing in with another service is weaker than it can be.', 'Set OAUTH_PKCE_REQUIRED=true, OAUTH_PKCE_ALLOW_PLAIN=false and OAUTH_BIND_STATE_TO_SESSION=true.', 'config/oauth.php');
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function database(AuditContext $context): iterable
    {
        $database = $context->chosen('database');
        if (!$context->usesDatabase() || !$context->isProduction() || !\in_array($database->string('driver'), ['mysql', 'pgsql', 'sqlsrv'], true)) {
            return;
        }
        if ($database->string('password') === '') {
            yield Finding::error('The database has no password.', 'Set a password of the user of the database and DB_PASSWORD.', 'DB_PASSWORD');
        }
        if (\in_array(\strtolower($database->string('user')), ['root', 'postgres', 'sa'], true)) {
            yield Finding::warning('The application uses the account of the administrator of the database.', 'Make a user with rights only to this database.', 'DB_USERNAME');
        }
    }

    /**
     * Values that hide addresses in logs and make fingerprints of browsers.
     *
     * @return iterable<Finding>
     */
    private function salts(AuditContext $context): iterable
    {
        $logger = $context->config('logger');
        $agentLog = $logger->section('agentLog');
        $isLogRead = $agentLog->bool('on') || ($logger->section('logStream')->bool('on') && $context->isModuleOn('LogStream'));
        if ($isLogRead && $agentLog->bool('anonymizeSensitive', true)) {
            $salt = $agentLog->string('salt');
            if (\in_array($salt, LocalSalt::KNOWN, true)) {
                yield Finding::warning(
                    'Addresses hidden in logs for agents can be guessed, because the salt is known from the code of Atom.',
                    'Leave LOG_AGENT_SALT empty in .env, and copy the entry "salt" of config/logger.php from this version of Atom.',
                    'LOG_AGENT_SALT',
                );
            } else {
                yield from self::shortKey('LOG_AGENT_SALT', $salt);
            }
        }

        $blocker = $context->config('app')->section('security')->section('blocker');
        if (!$context->isModuleOn('AccessGuard') || !$blocker->bool('on', true)) {
            return;
        }
        $salt = $blocker->string('fingerprintSalt');
        if (\in_array($salt, LocalSalt::KNOWN, true)) {
            yield Finding::warning(
                'Fingerprints of browsers can be computed by everybody, because the salt is known from the code of Atom.',
                'Leave SECURITY_FINGERPRINT_SALT empty in .env, and copy the entry "fingerprintSalt" of config/app.php from this version '
                    . 'of Atom. Earlier bans of fingerprints must then be added again.',
                'SECURITY_FINGERPRINT_SALT',
            );
        } elseif ($salt === '' && $context->config('cluster')->bool('on')) {
            yield Finding::info(
                'Every server of the cluster has its own salt, so a ban of a fingerprint works only on the server where it was made.',
                'Run `php atom.php salt:save` on one server and copy SECURITY_FINGERPRINT_SALT from its .env to the others.',
                'SECURITY_FINGERPRINT_SALT',
            );
        }
    }

    /**
     * @return iterable<Finding>
     */
    private static function shortKey(string $variable, #[SensitiveParameter] string $key): iterable
    {
        if ($key !== '' && \strlen($key) < self::SHORTEST_KEY) {
            yield Finding::warning('The key is short enough to be guessed.', 'Use at least ' . self::SHORTEST_KEY . ' random characters.', $variable);
        }
    }

    private static function isForEverybody(mixed $addresses): bool
    {
        $rules = \is_array($addresses) ? Settings::texts($addresses) : \explode(',', Settings::text($addresses));

        return \array_any($rules, static fn(string $rule): bool => \trim($rule) === '*' || \str_ends_with(\trim($rule), '/0'));
    }

    private static function host(string $address): string
    {
        return \strtolower(Settings::text(\parse_url($address, \PHP_URL_HOST) ?: ''));
    }
}
