<?php

declare(strict_types=1);

namespace Atom\Modules\AccessGuard;

use Atom\Atom;
use Atom\Cache\Contract\RedisAdapterInterface;
use Atom\Cache\MemoryCacheManager;
use Atom\Cache\RespRedisAdapter;
use Atom\Config\Config;
use Atom\Config\Settings;
use Atom\DataBase\Database;
use Atom\DataBase\Row;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\Contract\AtomModuleInterface;
use Atom\Security\AddressRule;
use Atom\Security\LocalSalt;
use Atom\Security\RequestGuardInterface;
use Atom\Server\ServerIdentity;
use Atom\Terminal\Terminal;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Override;
use SensitiveParameter;
use Throwable;
use Time\Duration;

/**
 * Early-stage connection & threat blocking module (`Atom\Modules\AccessGuard`).
 *
 * Blocks or allowlists traffic at the earliest stage of `Atom::handle()` by:
 * - Exact IPv4/IPv6 addresses & CIDR subnets (`SECURITY_BLOCKED_IPS`, `SECURITY_ALLOWED_IPS`)
 * - Client / TLS / HTTP signature fingerprints (`SECURITY_BLOCKED_FINGERPRINTS`)
 * - Country ISO-3166-1 alpha-2 codes (`SECURITY_BLOCKED_COUNTRIES`, `SECURITY_ALLOWED_COUNTRIES`)
 * - Autonomous System Numbers (`SECURITY_BLOCKED_ASNS`)
 * - Malicious User-Agents, empty User-Agent, Tor exit nodes, anonymous proxies, HTTP methods, and exploit probe paths
 * - Dynamic runtime bans in Redis / `MemoryCacheManager` + optional SQL tables (`connections_banned` & `access_guard_rules`)
 */
final class AccessGuard implements AtomModuleInterface, RequestGuardInterface
{
    public const string VERSION = '1.0.0';

    private const int MAX_DATABASE_RANGES = 10_000;
    private const string RULES_CHANGED_KEY = 'ag_db_changed';

    private bool $enabled = true;
    private bool $enforceInCli = false;
    private bool $blockEmptyUserAgent = false;
    private bool $blockTorExit = false;
    private bool $blockAnonymousProxy = false;
    private bool $checkDatabaseBans = false;
    private int $dbCacheTtlSeconds = 60;
    private int $responseStatusCode = 403;
    /** Empty means the one drawn by this installation. */
    private string $fingerprintSalt = '';

    /** @var list<string> */
    private array $allowedIps = [];

    /** @var list<string> */
    private array $blockedIps = [];

    /** @var array<string, bool> */
    private array $blockedFingerprints = [];

    /** @var array<string, bool> */
    private array $blockedCountries = [];

    /** @var array<string, bool> */
    private array $allowedCountries = [];

    /** @var array<string, bool> */
    private array $blockedAsns = [];

    /** @var list<string> */
    private array $blockedUserAgents = [];

    /** @var list<string> */
    private array $blockedPaths = [];

    /** @var array<string, bool> */
    private array $blockedMethods = [];

    private MemoryCacheManager $memoryCache;
    private ?RedisAdapterInterface $redis = null;
    private ?Database $db = null;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        #[SensitiveParameter]
        array $options = [],
        ?MemoryCacheManager $memoryCache = null,
        ?RedisAdapterInterface $redis = null,
        ?Database $db = null,
    ) {
        $this->memoryCache = $memoryCache ?? new MemoryCacheManager();
        $this->redis = $redis;
        $this->db = $db;
        $this->configure($options);
    }

    /**
     * Factory creating an `AccessGuard` directly from `config/app.php` (`security.blocker`) and `config/cache.php`.
     *
     * @param array<string, mixed> $appConfig
     * @param array<string, mixed> $cacheConfig
     */
    public static function fromConfig(
        array $appConfig,
        array $cacheConfig = [],
        ?MemoryCacheManager $memoryCache = null,
        ?Database $db = null,
    ): self {
        $blockerCfg = Settings::of($appConfig)->section('security')->section('blocker')->all();

        return new self($blockerCfg, $memoryCache, self::connectRedis($blockerCfg, $cacheConfig), $db);
    }

    /**
     * Shared storage of bans given while the application works, or null when they stay on this server.
     *
     * @param array<string, mixed> $blockerCfg
     * @param array<string, mixed> $cacheConfig
     */
    private static function connectRedis(array $blockerCfg, array $cacheConfig): ?RedisAdapterInterface
    {
        if (\strtolower(\trim(Settings::of($blockerCfg)->string('driver', 'memory'))) !== 'redis') {
            return null;
        }

        $cache = Settings::of($cacheConfig);
        $choices = $cache->section('choices')->all();
        $driver = $cache->section('driver')->all();
        $redisCfg = \is_array($choices['redis'] ?? null)
            ? Settings::of($choices['redis'])->all()
            : (($driver['driver'] ?? '') === 'redis' ? $driver : []);
        if ($redisCfg === []) {
            return null;
        }

        // Applications sharing one Redis server must not share their bans.
        $redis = new RespRedisAdapter([...$redisCfg, 'prefix' => $cache->string('prefix', 'atom_')]);
        if ($redis->isAvailable()) {
            return $redis;
        }
        self::warn('Redis does not answer, so bans given now work only on this server.');

        return null;
    }

    #[Override]
    public function getName(): string
    {
        return 'AccessGuard';
    }

    #[Override]
    public function getVersion(): string
    {
        return self::VERSION;
    }

    #[Override]
    public function dependencies(): array
    {
        return [];
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setDatabase(?Database $db): self
    {
        $this->db = $db;
        return $this;
    }

    public function setRedisAdapter(?RedisAdapterInterface $redis): self
    {
        $this->redis = $redis;
        return $this;
    }

    /**
     * @param array<string, mixed> $cfg
     */
    public function configure(#[SensitiveParameter] array $cfg): self
    {
        if (\array_key_exists('on', $cfg)) {
            $this->enabled = (bool) $cfg['on'];
        }
        if (\array_key_exists('enforceInCli', $cfg)) {
            $this->enforceInCli = (bool) $cfg['enforceInCli'];
        }
        if (\array_key_exists('blockEmptyUserAgent', $cfg)) {
            $this->blockEmptyUserAgent = (bool) $cfg['blockEmptyUserAgent'];
        }
        if (\array_key_exists('blockTorExit', $cfg)) {
            $this->blockTorExit = (bool) $cfg['blockTorExit'];
        }
        if (\array_key_exists('blockAnonymousProxy', $cfg)) {
            $this->blockAnonymousProxy = (bool) $cfg['blockAnonymousProxy'];
        }
        if (\array_key_exists('checkDatabaseBans', $cfg)) {
            $this->checkDatabaseBans = (bool) $cfg['checkDatabaseBans'];
        }
        if (\array_key_exists('dbCacheTtlSeconds', $cfg)) {
            $this->dbCacheTtlSeconds = \clamp(Settings::of($cfg)->int('dbCacheTtlSeconds'), 5, 3600);
        }
        if (\array_key_exists('statusCode', $cfg)) {
            $this->responseStatusCode = \clamp(Settings::of($cfg)->int('statusCode'), 400, 499);
        }
        if (isset($cfg['fingerprintSalt']) && \is_string($cfg['fingerprintSalt']) && $cfg['fingerprintSalt'] !== '') {
            $this->fingerprintSalt = $cfg['fingerprintSalt'];
        }

        if (\array_key_exists('allowedIps', $cfg)) {
            $this->allowedIps = self::parseList($cfg['allowedIps']);
        }
        if (\array_key_exists('blockedIps', $cfg)) {
            $this->blockedIps = self::parseList($cfg['blockedIps']);
        }
        if (\array_key_exists('blockedFingerprints', $cfg)) {
            $this->blockedFingerprints = self::parseSet($cfg['blockedFingerprints'], lower: true);
        }
        if (\array_key_exists('blockedCountries', $cfg)) {
            $this->blockedCountries = self::parseSet($cfg['blockedCountries'], lower: false);
        }
        if (\array_key_exists('allowedCountries', $cfg)) {
            $this->allowedCountries = self::parseSet($cfg['allowedCountries'], lower: false);
        }
        if (\array_key_exists('blockedAsns', $cfg)) {
            $normalizedAsns = [];
            foreach (self::parseList($cfg['blockedAsns']) as $asn) {
                $up = \strtoupper($asn);
                $normalizedAsns[\ctype_digit($up) ? 'AS' . $up : $up] = true;
            }
            $this->blockedAsns = $normalizedAsns;
        }
        if (\array_key_exists('blockedUserAgents', $cfg)) {
            $this->blockedUserAgents = \array_map(\strtolower(...), self::parseList($cfg['blockedUserAgents']));
        }
        if (\array_key_exists('blockedPaths', $cfg)) {
            $this->blockedPaths = \array_map(\strtolower(...), self::parseList($cfg['blockedPaths']));
        }
        if (\array_key_exists('blockedMethods', $cfg)) {
            $this->blockedMethods = self::parseSet($cfg['blockedMethods'], lower: false);
        }

        return $this;
    }

    #[Override]
    public function boot(Atom $app): void
    {
        $appCfg = $app->config->get('app');
        $blockerCfg = Settings::of($appCfg)->section('security')->section('blocker')->all();

        if ($blockerCfg !== []) {
            $this->configure($blockerCfg);
        }

        if ($app->db !== null && !$app->isNoDbMode()) {
            $this->db = $app->db;
        }

        if (isset($app->ramCache)) {
            $this->memoryCache = $app->ramCache;
        }
        $cacheConfig = Config::isLoaded('cache') ? $app->config->get('cache') : [];
        $this->redis ??= self::connectRedis($blockerCfg, $cacheConfig);

        $app->accessGuard = $this;
    }

    /**
     * Dynamically bans an IP or CIDR at runtime across Redis & shared RAM cache (and optionally persists to SQL).
     */
    public function banIp(string $ipOrCidr, string $reason = 'runtime_ban', ?Duration $ttl = null, bool $persistToDb = false): self
    {
        $clean = \trim($ipOrCidr);
        if ($clean === '') {
            return $this;
        }

        if (\str_contains($clean, '/')) {
            if (!\in_array($clean, $this->blockedIps, true)) {
                $this->blockedIps[] = $clean;
            }
        } else {
            $this->storeDynamicBan('ip', \strtolower($clean), $reason, $ttl);
        }

        if ($persistToDb && $this->db !== null) {
            $this->persistRuleToDb(\str_contains($clean, '/') ? 'cidr' : 'ip', $clean, $reason, $ttl);
        }

        return $this;
    }

    public function unbanIp(string $ipOrCidr): self
    {
        $clean = \trim($ipOrCidr);
        $this->blockedIps = \array_values(\array_filter(
            $this->blockedIps,
            static fn(string $rule): bool => $rule !== $clean,
        ));
        $this->removeDynamicBan('ip', \strtolower($clean));
        $this->withdrawRulesFromDb(['ip', 'cidr'], $clean);

        return $this;
    }

    /**
     * Dynamically bans a client fingerprint hash across Redis & shared RAM cache.
     */
    public function banFingerprint(string $fingerprint, string $reason = 'fingerprint_ban', ?Duration $ttl = null, bool $persistToDb = false): self
    {
        $clean = \strtolower(\trim($fingerprint));
        if ($clean === '') {
            return $this;
        }

        $this->storeDynamicBan('fp', $clean, $reason, $ttl);
        if ($persistToDb && $this->db !== null) {
            $this->persistRuleToDb('fingerprint', $clean, $reason, $ttl);
        }

        return $this;
    }

    public function unbanFingerprint(string $fingerprint): self
    {
        $clean = \strtolower(\trim($fingerprint));
        unset($this->blockedFingerprints[$clean]);
        $this->removeDynamicBan('fp', $clean);
        $this->withdrawRulesFromDb(['fingerprint'], $clean);

        return $this;
    }

    /**
     * Dynamically blocks a 2-letter ISO-3166-1 country code (`'RU'`, `'KP'`, etc.).
     */
    public function banCountry(string $isoCountryCode, string $reason = 'country_ban', ?Duration $ttl = null): self
    {
        $code = \strtoupper(\trim($isoCountryCode));
        if (\preg_match('/^[A-Z0-9]{2}$/', $code) === 1) {
            $this->storeDynamicBan('country', $code, $reason, $ttl);
        }

        return $this;
    }

    public function unbanCountry(string $isoCountryCode): self
    {
        $code = \strtoupper(\trim($isoCountryCode));
        unset($this->blockedCountries[$code]);
        $this->removeDynamicBan('country', $code);

        return $this;
    }

    /**
     * Computes the client fingerprint for `$request` using this guard's configured salt.
     */
    public function fingerprintForRequest(Request $request): string
    {
        return ClientFingerprint::resolve($request, $this->salt())['effective'];
    }

    /**
     * When nothing can be saved, fingerprints must still be the same in every request, or bans would never match.
     */
    private function salt(): string
    {
        return $this->fingerprintSalt !== '' ? $this->fingerprintSalt : LocalSalt::saved(LocalSalt::FINGERPRINT) ?? '';
    }

    /**
     * Evaluates all configured & dynamic block rules in fastest-first order (`O(1)` hash lookups before CIDR/DB).
     */
    public function inspect(Request $request, bool $bypassCliCheck = false): BlockVerdict
    {
        if (!$this->enabled) {
            return BlockVerdict::allow();
        }

        if (!$bypassCliCheck && !$this->enforceInCli && \PHP_SAPI === 'cli' && $request->getServerParams() === []) {
            return BlockVerdict::allow();
        }

        $ip = \trim($request->getClientIp(trustProxy: true));
        $fpInfo = ClientFingerprint::resolve($request, $this->salt());
        $country = ClientFingerprint::resolveCountryCode($request);

        // 1. Explicit IP / CIDR Allowlist overrides all blocks immediately
        if ($ip !== '' && $this->matchesAnyIpRule($ip, $this->allowedIps)) {
            return BlockVerdict::allow($ip, $country, $fpInfo['effective']);
        }

        // 2. HTTP Method Blocklist (`TRACE`, `TRACK`, `CONNECT`)
        $method = \strtoupper($request->getMethod());
        if (isset($this->blockedMethods[$method])) {
            return BlockVerdict::deny('blocked_http_method', $method, $ip, $country, $fpInfo['effective'], 405);
        }

        // 3. Static & Dynamic IP / CIDR Blocklist
        if ($ip !== '') {
            $dynIpReason = $this->lookupDynamicBan('ip', \strtolower($ip));
            if ($dynIpReason !== null) {
                return BlockVerdict::deny('blocked_ip', $dynIpReason, $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
            }

            foreach ($this->blockedIps as $ipRule) {
                if (AddressRule::matches($ip, $ipRule)) {
                    return BlockVerdict::deny('blocked_ip', $ipRule, $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
                }
            }
        }

        // 4. Client / TLS Fingerprint Blocklist (checks both explicit header fingerprint AND computed HTTP fingerprint)
        foreach ([$fpInfo['explicit'], $fpInfo['computed']] as $fpCandidate) {
            if ($fpCandidate === '') {
                continue;
            }
            if (isset($this->blockedFingerprints[$fpCandidate])) {
                return BlockVerdict::deny('blocked_fingerprint', $fpCandidate, $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
            }
            $dynFpReason = $this->lookupDynamicBan('fp', $fpCandidate);
            if ($dynFpReason !== null) {
                return BlockVerdict::deny('blocked_fingerprint', $dynFpReason, $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
            }
        }

        // 5. Tor Exit Node & Anonymous Proxy Detection
        if ($this->blockTorExit && ($country === 'T1' || (string) ($request->getHeader('X-Tor-Exit') ?? '') === '1')) {
            return BlockVerdict::deny('blocked_tor_exit', 'tor_exit', $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
        }

        if ($this->blockAnonymousProxy && (string) ($request->getHeader('X-Anonymous-Proxy') ?? '') === '1') {
            return BlockVerdict::deny('blocked_anonymous_proxy', 'anonymous_proxy', $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
        }

        // 6. Country allowlist (only a reliable country counts) and blocklist (a country given by the client counts too)
        if ($this->allowedCountries !== []) {
            if ($country !== '' && !isset($this->allowedCountries[$country])) {
                return BlockVerdict::deny('country_not_in_allowlist', $country, $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
            }

            $isLocal = \in_array($ip, ['', '127.0.0.1', '::1'], true) && !$request->isForwardedByUnknownProxy();
            if ($country === '' && !$isLocal) {
                return BlockVerdict::deny('country_unknown_under_allowlist', 'UNKNOWN', $ip, '', $fpInfo['effective'], $this->responseStatusCode);
            }
        }

        foreach (\array_unique([$country, ClientFingerprint::claimedCountryCode($request)]) as $code) {
            if ($code === '') {
                continue;
            }
            if (isset($this->blockedCountries[$code])) {
                return BlockVerdict::deny('blocked_country', $code, $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
            }

            $dynCountry = $this->lookupDynamicBan('country', $code);
            if ($dynCountry !== null) {
                return BlockVerdict::deny('blocked_country', $dynCountry, $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
            }
        }

        // 7. ASN Blocklist
        if ($this->blockedAsns !== []) {
            foreach ([ClientFingerprint::resolveAsn($request), ClientFingerprint::claimedAsn($request)] as $asn) {
                if ($asn !== '' && isset($this->blockedAsns[$asn])) {
                    return BlockVerdict::deny('blocked_asn', $asn, $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
                }
            }
        }

        // 8. Empty User-Agent & Malicious Scanner User-Agent Substrings
        $uaRaw = \trim($request->getUserAgent());
        if ($this->blockEmptyUserAgent && $uaRaw === '') {
            return BlockVerdict::deny('blocked_empty_user_agent', 'empty_ua', $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
        }

        if ($uaRaw !== '' && $this->blockedUserAgents !== []) {
            $uaLower = \strtolower($uaRaw);
            foreach ($this->blockedUserAgents as $badUa) {
                if ($badUa !== '' && \str_contains($uaLower, $badUa)) {
                    return BlockVerdict::deny('blocked_user_agent', $badUa, $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
                }
            }
        }

        // 9. Suspicious Exploit / Sensitive Dotfile Path Probes (`/.env`, `/.git`, `/wp-admin`, etc.)
        if ($this->blockedPaths !== []) {
            $pathLower = \strtolower($request->getUrl());
            foreach ($this->blockedPaths as $badPath) {
                if ($badPath !== '' && \str_starts_with($pathLower, $badPath)) {
                    return BlockVerdict::deny('blocked_path_probe', $badPath, $ip, $country, $fpInfo['effective'], $this->responseStatusCode);
                }
            }
        }

        // 10. Optional SQL Database Ban Lookup (`connections_banned` & `access_guard_rules`), cached in RAM!
        if ($this->checkDatabaseBans && $this->db !== null) {
            $dbVerdict = $this->checkDatabaseBanTables($ip, $fpInfo['effective'], $country, $uaRaw);
            if ($dbVerdict !== null) {
                return $dbVerdict;
            }
        }

        return BlockVerdict::allow($ip, $country, $fpInfo['effective']);
    }

    /**
     * Enforces `AccessGuard` at the earliest stage of kernel handling; sets headers and throws `ForbiddenException` when blocked.
     */
    #[Override]
    public function enforceRequest(Request $request, ?Response $response = null): BlockVerdict
    {
        $verdict = $this->inspect($request);
        if (!$verdict->blocked) {
            return $verdict;
        }

        if ($response !== null) {
            $response->statusCode($verdict->httpStatus, 'AccessGuard: ' . $verdict->reason);
            $response->setHeader('X-Access-Guard-Reason', $verdict->reason);
        }

        throw new ForbiddenException(
            \sprintf('Access denied by security policy (%s).', $verdict->reason),
            $verdict->httpStatus,
        );
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return $terminal
            ->withCommand(
                'guard:status',
                function (array $args, Terminal $term): int {
                    $term->table(
                        ['Rule Category', 'Configuration'],
                        [
                            ['Enabled', $this->enabled ? 'yes' : 'no'],
                            ['Allowed IPs/CIDRs', \implode(', ', $this->allowedIps) ?: '(none)'],
                            ['Blocked IPs/CIDRs', \implode(', ', $this->blockedIps) ?: '(none)'],
                            ['Blocked Countries', \implode(', ', \array_keys($this->blockedCountries)) ?: '(none)'],
                            ['Allowed Countries', \implode(', ', \array_keys($this->allowedCountries)) ?: '(all)'],
                            ['Blocked Fingerprints', (string) \count($this->blockedFingerprints)],
                            ['Blocked ASNs', \implode(', ', \array_keys($this->blockedAsns)) ?: '(none)'],
                            ['Blocked User-Agents', \implode(', ', $this->blockedUserAgents) ?: '(none)'],
                            ['SQL Ban Check', $this->checkDatabaseBans ? 'enabled' : 'disabled'],
                        ],
                    );
                    return 0;
                },
                'Display AccessGuard IP, CIDR, Fingerprint, Country, and threat blocker settings',
            )
            ->withCommand(
                'guard:check',
                function (array $args, Terminal $term): int {
                    $ip = (string) ($args[0] ?? '127.0.0.1');
                    $country = (string) ($args[1] ?? '');
                    $fp = (string) ($args[2] ?? '');

                    $headers = [];
                    if ($country !== '') {
                        $headers['CF-IPCountry'] = $country;
                    }
                    if ($fp !== '') {
                        $headers['X-Client-Fingerprint'] = $fp;
                    }

                    $req = Request::fromRequest('GET', '/', headers: $headers, serverParams: ['REMOTE_ADDR' => $ip]);
                    $verdict = $this->inspect($req, bypassCliCheck: true);

                    if ($verdict->blocked) {
                        $term->error("BLOCKED [{$verdict->reason}] rule={$verdict->matchedRule}");
                        return 1;
                    }

                    $term->success("ALLOWED (ip={$verdict->ip}, country={$verdict->country}, fp={$verdict->fingerprint})");
                    return 0;
                },
                'Test an IP, country code, and client fingerprint against active AccessGuard rules',
            );
    }

    /**
     * @param list<string> $rules
     */
    private function matchesAnyIpRule(string $ip, array $rules): bool
    {
        return \array_any(
            $rules,
            static fn(string $rule): bool => AddressRule::matches($ip, $rule),
        );
    }

    private function storeDynamicBan(string $type, string $key, string $reason, ?Duration $ttl): void
    {
        $ttlSec = $ttl !== null ? \clamp($ttl->seconds, 1, 31_536_000) : 86_400;
        $cacheKey = "ag_ban:{$type}:{$key}";
        $this->memoryCache->set($cacheKey, $reason, $ttlSec);

        if ($this->redis !== null && $this->redis->isAvailable()) {
            $this->redis->set($cacheKey, $reason, $ttlSec);
        }
    }

    private function removeDynamicBan(string $type, string $key): void
    {
        $cacheKey = "ag_ban:{$type}:{$key}";
        $this->memoryCache->delete($cacheKey);

        if ($this->redis !== null && $this->redis->isAvailable()) {
            $this->redis->del($cacheKey);
        }
    }

    private function lookupDynamicBan(string $type, string $key): ?string
    {
        $cacheKey = "ag_ban:{$type}:{$key}";
        $memHit = $this->memoryCache->get($cacheKey);
        if (\is_string($memHit) && $memHit !== '') {
            return $memHit;
        }

        if ($this->redis !== null && $this->redis->isAvailable()) {
            $redisHit = $this->redis->get($cacheKey);
            if (\is_string($redisHit) && $redisHit !== '') {
                $this->memoryCache->set($cacheKey, $redisHit, 60);
                return $redisHit;
            }
        }

        return null;
    }

    private function checkDatabaseBanTables(string $ip, string $fingerprint, string $country, string $userAgent): ?BlockVerdict
    {
        if ($this->db === null) {
            return null;
        }

        $uaHash = $userAgent !== '' ? \hash('sha256', \strtolower($userAgent)) : '';
        $probeKey = $this->databaseCacheKey('chk:' . \hash('xxh3', "{$ip}|{$fingerprint}|{$country}|{$uaHash}"));
        $cached = $this->memoryCache->get($probeKey);

        if (\is_array($cached)) {
            if (($cached['blocked'] ?? false) === true) {
                return BlockVerdict::deny(
                    Settings::of($cached)->string('reason', 'database_ban'),
                    Settings::of($cached)->string('rule', 'sql'),
                    $ip,
                    $country,
                    $fingerprint,
                    $this->responseStatusCode,
                );
            }
            return null;
        }

        $nowSql = \gmdate('Y-m-d H:i:s');
        $ranges = $ip !== '' ? $this->databaseRanges($this->db, $nowSql) : [];

        // 1. Check `{{prefix}}access_guard_rules` (`ag0001` module table)
        try {
            $candidates = \array_values(\array_filter([$ip, $fingerprint, $country, $uaHash]));
            $rows = $candidates === [] ? [] : $this->db->fetchRows('access_guard_rules', [
                'is_active' => 1,
                'rule_value' => $candidates,
            ], ['rule_type', 'rule_value', 'action', 'reason', 'expires_at'], limit: 10);

            // A rule for this visitor comes before a rule for the whole network.
            foreach ([...$rows, ...$ranges] as $row) {
                $exp = $row['expires_at'] ?? null;
                if (\is_string($exp) && $exp !== '' && $exp < $nowSql) {
                    continue;
                }

                $rule = Settings::of($row);
                $ruleVal = $rule->string('rule_value');
                if (($row['rule_type'] ?? '') === 'cidr' && !AddressRule::matches($ip, $ruleVal)) {
                    continue;
                }
                if (\strtolower($rule->string('action', 'block')) === 'allow') {
                    $this->memoryCache->set($probeKey, ['blocked' => false], $this->dbCacheTtlSeconds);
                    return null;
                }
                $reason = 'db_' . $rule->string('rule_type', 'ban');
                $this->memoryCache->set($probeKey, ['blocked' => true, 'reason' => $reason, 'rule' => $ruleVal], $this->dbCacheTtlSeconds);
                return BlockVerdict::deny($reason, $ruleVal, $ip, $country, $fingerprint, $this->responseStatusCode);
            }
        } catch (Throwable $e) {
            self::warnAboutDatabase($e);
        }

        // 2. Check core `{{prefix}}connections_banned` (`at0004` core migration)
        try {
            foreach ($this->fetchCoreBans($this->db, $ip, $fingerprint, $uaHash) as $ban) {
                $expiresAt = $ban['expires_at'] ?? null;
                if (\is_string($expiresAt) && $expiresAt !== '' && $expiresAt < $nowSql) {
                    continue;
                }

                $matchedId = Row::toString($ban['entity_value']);
                $this->memoryCache->set($probeKey, ['blocked' => true, 'reason' => 'connections_banned', 'rule' => $matchedId], $this->dbCacheTtlSeconds);
                return BlockVerdict::deny('connections_banned', $matchedId, $ip, $country, $fingerprint, $this->responseStatusCode);
            }
        } catch (Throwable $e) {
            self::warnAboutDatabase($e);
        }

        $this->memoryCache->set($probeKey, ['blocked' => false], $this->dbCacheTtlSeconds);
        return null;
    }

    /**
     * Networks cannot be found by the address of a visitor, so all of them are read and kept in memory for a while.
     * Exceptions (`allow`) come first.
     *
     * @return list<array<string, mixed>> rows of `access_guard_rules`; bans of `connections_banned` in the same form
     */
    private function databaseRanges(Database $db, string $nowSql): array
    {
        $cacheKey = $this->databaseCacheKey('ranges');
        $cached = $this->memoryCache->get($cacheKey);
        if (\is_array($cached)) {
            $ranges = [];
            foreach ($cached as $range) {
                if (\is_array($range)) {
                    $ranges[] = Settings::of($range)->all();
                }
            }

            return $ranges;
        }

        $ranges = [];
        try {
            $ranges = $db->fetchRows(
                'access_guard_rules',
                ['is_active' => 1, 'rule_type' => 'cidr'],
                ['rule_type', 'rule_value', 'action', 'expires_at'],
                limit: self::MAX_DATABASE_RANGES,
            );
        } catch (Throwable $e) {
            self::warnAboutDatabase($e);
        }

        try {
            $banned = $db->fetchRows(
                'connections_banned',
                ['entity_type_id' => BannedEntity::IpRange->value],
                ['entity_value', 'expires_at'],
                limit: self::MAX_DATABASE_RANGES,
            );
            foreach ($banned as $ban) {
                $ranges[] = ['rule_type' => 'cidr', 'rule_value' => $ban['entity_value'], 'action' => 'block', 'expires_at' => $ban['expires_at']];
            }
        } catch (Throwable $e) {
            self::warnAboutDatabase($e);
        }

        $ranges = \array_values(\array_filter($ranges, static function (array $range) use ($nowSql): bool {
            $expiresAt = $range['expires_at'] ?? null;

            return !\is_string($expiresAt) || $expiresAt === '' || $expiresAt >= $nowSql;
        }));
        \usort($ranges, static fn(array $a, array $b): int => ($b['action'] === 'allow') <=> ($a['action'] === 'allow'));
        $this->memoryCache->set($cacheKey, $ranges, $this->dbCacheTtlSeconds);

        return $ranges;
    }

    /**
     * Verdicts remembered before the last change of the rules get another key, so they are not used any more.
     */
    private function databaseCacheKey(string $name): string
    {
        $changes = $this->memoryCache->get(self::RULES_CHANGED_KEY);

        return 'ag_db:' . (\is_string($changes) ? $changes : '0') . ':' . $name;
    }

    private function forgetDatabaseVerdicts(): void
    {
        $this->memoryCache->set(self::RULES_CHANGED_KEY, \bin2hex(\random_bytes(6)), 2 * $this->dbCacheTtlSeconds);
    }

    /**
     * @param list<string> $ruleTypes
     */
    private function withdrawRulesFromDb(array $ruleTypes, string $ruleValue): void
    {
        if ($this->db === null || $ruleValue === '') {
            return;
        }

        try {
            $this->db->updateRows(
                'access_guard_rules',
                ['is_active' => 0],
                ['is_active' => 1, 'action' => 'block', 'rule_type' => $ruleTypes, 'rule_value' => $ruleValue],
            );
        } catch (Throwable $e) {
            self::warnAboutDatabase($e);
        }

        $this->forgetDatabaseVerdicts();
    }

    /**
     * A missing table is normal, because the module works without its migrations. Anything else means that bans are not read.
     */
    private static function warnAboutDatabase(Throwable $e): void
    {
        if (!$e instanceof TableNotFoundException) {
            self::warn('The rules in the database could not be used: ' . $e->getMessage());
        }
    }

    private static function warn(string $message): void
    {
        if (isset(Atom::$app->log)) {
            Atom::$app->log->warning('AccessGuard: ' . $message);
        }
    }

    /**
     * Reads the bans of this visitor through the unique index over the type and the hash of the banned value.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchCoreBans(Database $db, string $ip, string $fingerprint, string $userAgentHash): array
    {
        $wanted = \array_filter([
            BannedEntity::Ip->value => $ip,
            BannedEntity::Fingerprint->value => $fingerprint,
            BannedEntity::UserAgent->value => $userAgentHash,
        ], static fn(string $value): bool => $value !== '');

        // SQLite has no hash function, so its hash column holds the banned value itself.
        $isSqlite = $db->getDatabasePlatform() instanceof SQLitePlatform;
        $bans = $db->fetchRows(
            'connections_banned',
            [
                'entity_type_id' => \array_keys($wanted),
                'entity_hash' => $isSqlite
                    ? \array_values($wanted)
                    : \array_map(static fn(string $value): string => \hash('sha256', $value, true), \array_values($wanted)),
            ],
            ['entity_type_id', 'entity_value', 'expires_at'],
            types: $isSqlite ? [] : ['entity_hash' => 'binary'],
        );

        return \array_values(\array_filter(
            $bans,
            static fn(array $ban): bool => ($wanted[Row::toInt($ban['entity_type_id'])] ?? null) === $ban['entity_value'],
        ));
    }

    private function persistRuleToDb(string $ruleType, string $ruleValue, string $reason, ?Duration $ttl): void
    {
        if ($this->db === null) {
            return;
        }

        $expiresAt = $ttl !== null
            ? \gmdate('Y-m-d H:i:s', \time() + $ttl->seconds)
            : null;

        try {
            $this->db->insertRow('access_guard_rules', [
                'rule_type' => $ruleType,
                'rule_value' => $ruleValue,
                'action' => 'block',
                'reason' => $reason,
                'is_active' => 1,
                'expires_at' => $expiresAt,
                'created_at' => \gmdate('Y-m-d H:i:s'),
                'server_uuid' => ServerIdentity::current()->toBinary(),
            ], ['server_uuid' => 'binary']);
        } catch (Throwable $e) {
            self::warnAboutDatabase($e);
        }

        $this->forgetDatabaseVerdicts();
    }

    /**
     * @return list<string>
     */
    private static function parseList(mixed $raw): array
    {
        if (\is_array($raw)) {
            $items = [];
            foreach (Settings::texts($raw) as $v) {
                $t = \trim($v);
                if ($t !== '') {
                    $items[] = $t;
                }
            }
            return $items;
        }

        if (!\is_string($raw) || \trim($raw) === '') {
            return [];
        }

        $parts = \preg_split('/[\s,;]+/', \trim($raw)) ?: [];
        $items = [];
        foreach ($parts as $part) {
            $clean = \trim($part);
            if ($clean !== '') {
                $items[] = $clean;
            }
        }

        return $items;
    }

    /**
     * @return array<string, bool>
     */
    private static function parseSet(mixed $raw, bool $lower): array
    {
        $set = [];
        foreach (self::parseList($raw) as $item) {
            $key = $lower ? \strtolower($item) : \strtoupper($item);
            $set[$key] = true;
        }

        return $set;
    }
}
