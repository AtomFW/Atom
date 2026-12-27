<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\DataBase\Database;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\AccessGuard\AccessGuard;
use Atom\Modules\AccessGuard\ClientFingerprint;
use Atom\Modules\ModuleMigrationRunner;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use Time\Duration;

final class AccessGuardBlockerTest extends TestCase
{
    public function testIpCidrWhitelistFingerprintCountryAsnUserAgentAndPathBlocking(): void
    {
        $guard = new AccessGuard([
            'on' => true,
            'enforceInCli' => true,
            'allowedIps' => '10.99.0.0/16, 203.0.113.1',
            'blockedIps' => '192.0.2.0/24, 2001:db8:bad::/48, 203.0.113.99',
            'blockedCountries' => 'KP, IR',
            'blockedAsns' => 'AS64496, 64500',
            'blockedFingerprints' => 'deadbeefcafebabe0011223344556677',
            'blockedUserAgents' => 'sqlmap, nikto',
            'blockedPaths' => '/.env, /.git',
            'blockedMethods' => 'TRACE, TRACK',
            'blockTorExit' => true,
        ]);

        // 1. Clean request from PL -> ALLOWED
        $okReq = Request::fromRequest(
            'GET',
            '/products',
            headers: ['User-Agent' => 'Mozilla/5.0', 'CF-IPCountry' => 'PL'],
            serverParams: ['REMOTE_ADDR' => '198.51.100.25'],
        );
        self::assertFalse($guard->inspect($okReq)->blocked);

        // 2. IPv4 CIDR block (`192.0.2.0/24`)
        $cidrReq = Request::fromRequest('GET', '/', serverParams: ['REMOTE_ADDR' => '192.0.2.188']);
        $cidrVerdict = $guard->inspect($cidrReq);
        self::assertTrue($cidrVerdict->blocked);
        self::assertSame('blocked_ip', $cidrVerdict->reason);

        // 3. IPv6 CIDR block (`2001:db8:bad::/48`)
        $v6Req = Request::fromRequest('GET', '/', serverParams: ['REMOTE_ADDR' => '2001:db8:bad:0:0:0:0:1']);
        self::assertTrue($guard->inspect($v6Req)->blocked);

        // 4. Whitelisted CIDR (`10.99.0.0/16`) bypasses even blocked country!
        $whitelistedReq = Request::fromRequest(
            'GET',
            '/',
            headers: ['CF-IPCountry' => 'KP'],
            serverParams: ['REMOTE_ADDR' => '10.99.5.12'],
        );
        self::assertFalse($guard->inspect($whitelistedReq)->blocked);

        // 5. Blocked Country (`KP`)
        $countryReq = Request::fromRequest(
            'GET',
            '/',
            headers: ['CF-IPCountry' => 'KP'],
            serverParams: ['REMOTE_ADDR' => '198.51.100.77'],
        );
        $countryVerdict = $guard->inspect($countryReq);
        self::assertTrue($countryVerdict->blocked);
        self::assertSame('blocked_country', $countryVerdict->reason);

        // 6. Explicit & Computed Client Fingerprint block
        $fpReq = Request::fromRequest(
            'GET',
            '/',
            headers: ['X-Client-Fingerprint' => 'deadbeefcafebabe0011223344556677'],
            serverParams: ['REMOTE_ADDR' => '198.51.100.80'],
        );
        self::assertSame('blocked_fingerprint', $guard->inspect($fpReq)->reason);

        $suspectClientReq = Request::fromRequest(
            'GET',
            '/login',
            headers: ['User-Agent' => 'CustomScraper/2.1', 'Accept-Language' => 'ru-RU'],
            serverParams: ['REMOTE_ADDR' => '198.51.100.91'],
        );
        $computedFp = $guard->fingerprintForRequest($suspectClientReq);
        $guard->banFingerprint($computedFp, 'bot_fingerprint', Duration::fromSeconds(300));
        self::assertTrue($guard->inspect($suspectClientReq)->blocked);
        $guard->unbanFingerprint($computedFp);
        self::assertFalse($guard->inspect($suspectClientReq)->blocked);

        // 7. Blocked ASN (`AS64500`)
        $asnReq = Request::fromRequest(
            'GET',
            '/',
            headers: ['X-ASN' => '64500'],
            serverParams: ['REMOTE_ADDR' => '198.51.100.92'],
        );
        self::assertSame('blocked_asn', $guard->inspect($asnReq)->reason);

        // 8. Blocked Scanner User-Agent (`sqlmap`) & Exploit Path (`/.env`)
        $uaReq = Request::fromRequest(
            'GET',
            '/',
            headers: ['User-Agent' => 'sqlmap/1.8.2#stable'],
            serverParams: ['REMOTE_ADDR' => '198.51.100.93'],
        );
        self::assertSame('blocked_user_agent', $guard->inspect($uaReq)->reason);

        $envProbeReq = Request::fromRequest('GET', '/.env', serverParams: ['REMOTE_ADDR' => '198.51.100.94']);
        $res = Response::createIsolated();
        try {
            $guard->enforceRequest($envProbeReq, $res);
            self::fail('Expected /.env probe to throw ForbiddenException.');
        } catch (ForbiddenException $e) {
            self::assertSame(403, $e->getCode());
            self::assertSame('blocked_path_probe', $res->getHeader('X-Access-Guard-Reason'));
        }
    }

    public function testClientCannotChooseItsCountryOrFingerprint(): void
    {
        $guard = new AccessGuard(['on' => true, 'enforceInCli' => true, 'allowedCountries' => 'PL', 'blockedCountries' => 'KP']);
        $visit = static fn(array $headers): Request => Request::fromRequest('GET', '/', headers: $headers, serverParams: ['REMOTE_ADDR' => '198.51.100.10']);
        $polish = $visit(['CF-IPCountry' => 'PL', 'X-Client-Fingerprint' => 'someone-else']);

        try {
            self::assertSame('country_unknown_under_allowlist', $guard->inspect($polish)->reason);
            self::assertNotSame('someone-else', $guard->fingerprintForRequest($polish));

            Request::setTrustedProxies('198.51.100.0/24');
            self::assertFalse($guard->inspect($polish)->blocked);
            self::assertSame('someone-else', $guard->fingerprintForRequest($polish));
        } finally {
            Request::setTrustedProxies('');
        }

        $local = Request::fromRequest('GET', '/', serverParams: ['REMOTE_ADDR' => '127.0.0.1']);
        $proxied = Request::fromRequest('GET', '/', headers: ['X-Forwarded-For' => '203.0.113.5'], serverParams: ['REMOTE_ADDR' => '127.0.0.1']);
        self::assertFalse($guard->inspect($local)->blocked);
        self::assertSame('country_unknown_under_allowlist', $guard->inspect($proxied)->reason);

        $withoutAllowlist = new AccessGuard(['on' => true, 'enforceInCli' => true, 'blockedCountries' => 'KP']);
        self::assertSame('blocked_country', $withoutAllowlist->inspect($visit(['CF-IPCountry' => 'KP']))->reason);
        self::assertFalse($withoutAllowlist->inspect($polish)->blocked);
    }

    public function testStrictCountryAllowlistAndSqlDatabaseMigrationsAndBans(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $runner = new ModuleMigrationRunner($pdo, 'at_');
        $applied = $runner->migrateUp('AccessGuard');
        self::assertSame([
            'AccessGuard:ag0001_create_access_guard_rules',
            'AccessGuard:ag0002_create_connections_banned',
            'AccessGuard:ag0003_add_server_to_access_guard_rules',
        ], $applied);

        $db = Database::fromExistingPdo($pdo, 'at_');

        $guard = new AccessGuard([
            'on' => true,
            'enforceInCli' => true,
            'allowedCountries' => 'PL, DE',
            'checkDatabaseBans' => true,
        ], db: $db);

        // Country outside strict allowlist (`US`) -> blocked
        $usReq = Request::fromRequest('GET', '/', serverParams: ['REMOTE_ADDR' => '198.51.100.10', 'GEOIP_COUNTRY_CODE' => 'US']);
        self::assertSame('country_not_in_allowlist', $guard->inspect($usReq)->reason);

        // Country in allowlist (`PL`), then banned persistently via SQL
        $plReq = Request::fromRequest('GET', '/', serverParams: ['REMOTE_ADDR' => '198.51.100.55', 'GEOIP_COUNTRY_CODE' => 'PL']);
        self::assertFalse($guard->inspect($plReq)->blocked);

        // Insert SQL rule directly and verify fresh guard catches it from DB
        $db->insertRow('access_guard_rules', [
            'rule_type' => 'ip',
            'rule_value' => '198.51.100.55',
            'action' => 'block',
            'reason' => 'fraud_abuse',
            'is_active' => 1,
            'expires_at' => null,
            'created_at' => \gmdate('Y-m-d H:i:s'),
        ]);

        $freshGuard = new AccessGuard([
            'on' => true,
            'enforceInCli' => true,
            'checkDatabaseBans' => true,
        ], db: $db);

        $dbVerdict = $freshGuard->inspect($plReq);
        self::assertTrue($dbVerdict->blocked);
        self::assertSame('db_ip', $dbVerdict->reason);

        $rolledBack = $runner->migrateDown('AccessGuard', 1);
        self::assertSame(['AccessGuard:ag0003_add_server_to_access_guard_rules'], $rolledBack);
    }

    public function testListWithAWrongEntryIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AccessGuard(['on' => true, 'blockedIps' => ['192.0.2.1', ['192.0.2.2']]]);
    }
}
