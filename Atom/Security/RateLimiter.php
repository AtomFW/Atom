<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\Atom;
use Atom\Cache\Contract\RedisAdapterInterface;
use Atom\Cache\MemoryCacheManager;
use Atom\Cache\RamCacheDriver;
use Atom\Cache\RespRedisAdapter;
use Atom\Exception\PayloadTooLargeException;
use Atom\Exception\TooManyRequestsException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use SensitiveParameter;
use Time\Duration;

/**
 * Ultra-fast, stateless HTTP & API RateLimiter designed for the earliest stage of the `Atom` core.
 *
 * Blocks abusive bursts (`429 Too Many Requests`) and oversized payloads (`413 Content Too Large`)
 * BEFORE database connections, sessions, view engines, or controllers are executed.
 *
 * Backends:
 * - Distributed Redis (`RedisAdapterInterface`: `ext-redis` or RESP2 sockets) for multi-node clusters.
 * - Adaptive local shared RAM (`MemoryCacheManager`: `APCu` -> `SysV` IPC) as zero-hop fallback.
 * - Locked files (`SharedCounter`) when a web request has neither, because its own memory ends with the request.
 */
final class RateLimiter
{
    public const string VERSION = '1.0.0';

    private bool $enabled;
    private bool $enforceInCli;
    private bool $trustProxy;
    private int $maxBodyBytes;
    private string $prefix;

    /** @var array<string, true> */
    private array $exemptIps = [];

    /**
     * Bounded map of named rate-limit policies (`policy => [maxAttempts, decaySeconds]`).
     *
     * @var array<string, array{maxAttempts: int, decaySeconds: int}>
     */
    private array $policies = [];

    /** @var array<string, string> Names of policies by the path of the request */
    private array $pathPolicies = [];

    private ?RedisAdapterInterface $redis;
    private MemoryCacheManager $memoryCache;

    /**
     * @param list<string> $exemptIps
     */
    public function __construct(
        bool $enabled = true,
        int $defaultMaxAttempts = 120,
        int|Duration $defaultDecay = 60,
        ?RedisAdapterInterface $redis = null,
        ?MemoryCacheManager $memoryCache = null,
        array $exemptIps = [],
        bool $trustProxy = false,
        bool $enforceInCli = false,
        int $maxBodyBytes = 10_485_760,
        string $prefix = 'atom:rl:',
        private ?SharedCounter $sharedCounter = null,
    ) {
        $this->enabled = $enabled;
        $this->redis = $redis;
        $this->memoryCache = $memoryCache ?? new MemoryCacheManager(maxItems: 8192);
        $this->trustProxy = $trustProxy;
        $this->enforceInCli = $enforceInCli;
        $this->maxBodyBytes = \max(0, $maxBodyBytes);
        $this->prefix = $prefix;

        foreach ($exemptIps as $ip) {
            $trimmed = \trim($ip);
            if ($trimmed !== '') {
                $this->exemptIps[$trimmed] = true;
            }
        }

        $this->registerPolicy('global', $defaultMaxAttempts, $defaultDecay);
    }

    /**
     * Instantiates `RateLimiter` from `config/app.php` (`security.rateLimiter` & `security.maxBodyBytes`)
     * and optional `config/cache.php` Redis configuration.
     *
     * @param array<string, mixed> $appConfig
     * @param array<string, mixed> $cacheConfig
     */
    public static function fromConfig(
        #[SensitiveParameter]
        array $appConfig = [],
        #[SensitiveParameter]
        array $cacheConfig = [],
        ?MemoryCacheManager $memoryCache = null,
        ?RedisAdapterInterface $redisOverride = null,
    ): self {
        $security = \is_array($appConfig['security'] ?? null) ? $appConfig['security'] : [];
        $rlCfg = \is_array($security['rateLimiter'] ?? null) ? $security['rateLimiter'] : [];

        $enabled = (bool) ($rlCfg['on'] ?? true);
        $maxAttempts = \clamp((int) ($rlCfg['maxAttempts'] ?? 120), 1, 1_000_000);
        $decaySeconds = \clamp((int) ($rlCfg['decaySeconds'] ?? 60), 1, 86_400);
        $maxBodyBytes = \max(0, (int) ($security['maxBodyBytes'] ?? 10_485_760));
        $trustedProxies = $security['trustedProxies'] ?? '';
        $trustProxy = \is_array($trustedProxies) ? $trustedProxies !== [] : \trim((string) $trustedProxies) !== '';
        $enforceInCli = (bool) ($rlCfg['enforceInCli'] ?? false);

        $rawExempt = $rlCfg['exemptIps'] ?? '';
        $exemptList = \is_array($rawExempt)
            ? \array_values(\array_map(\strval(...), $rawExempt))
            : (\is_string($rawExempt) && $rawExempt !== '' ? \array_map(\trim(...), \explode(',', $rawExempt)) : []);

        $redis = $redisOverride;
        $preferredStore = \strtolower(\trim((string) ($rlCfg['driver'] ?? ($cacheConfig['default'] ?? 'memory'))));
        if ($redis === null && $enabled && $preferredStore === 'redis') {
            $redisChoices = \is_array($cacheConfig['choices']['redis'] ?? null) ? $cacheConfig['choices']['redis'] : [];
            if ($redisChoices !== []) {
                $candidate = new RespRedisAdapter([
                    'host' => (string) ($redisChoices['host'] ?? '127.0.0.1'),
                    'port' => (int) ($redisChoices['port'] ?? 6379),
                    'username' => $redisChoices['username'] ?? null,
                    'password' => $redisChoices['password'] ?? null,
                    'database' => (int) ($redisChoices['database'] ?? 0),
                    'prefix' => (string) ($cacheConfig['prefix'] ?? 'atom_rl_'),
                    'timeout' => $redisChoices['timeout'] ?? null,
                    'readTimeout' => $redisChoices['readTimeout'] ?? null,
                ]);
                if ($candidate->isAvailable()) {
                    $redis = $candidate;
                } elseif (isset(Atom::$app->log)) {
                    Atom::$app->log->warning('RateLimiter: Redis does not answer, so every server counts requests on its own.');
                }
            }
        }

        $limiter = new self(
            enabled: $enabled,
            defaultMaxAttempts: $maxAttempts,
            defaultDecay: $decaySeconds,
            redis: $redis,
            memoryCache: $memoryCache,
            exemptIps: $exemptList,
            trustProxy: $trustProxy,
            enforceInCli: $enforceInCli,
            maxBodyBytes: $maxBodyBytes,
        );
        if (\PHP_SAPI !== 'cli') {
            $limiter->shareCounters();
        }

        // Pre-register dedicated policies if configured under `security.rateLimiter.policies`
        if (\is_array($rlCfg['policies'] ?? null)) {
            foreach ($rlCfg['policies'] as $policyName => $spec) {
                if (\is_array($spec)) {
                    $limiter->registerPolicy(
                        (string) $policyName,
                        (int) ($spec['maxAttempts'] ?? $maxAttempts),
                        (int) ($spec['decaySeconds'] ?? $decaySeconds),
                    );
                }
            }
        }

        return $limiter;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Counts requests of a server started from the command line (OpenSwoole), where the limiter otherwise does nothing.
     * Has to be called before the server starts its workers.
     */
    public function enforceForServer(): void
    {
        $this->enforceInCli = true;
        $this->shareCounters();
    }

    /**
     * Counters kept in the memory of one process would let a visitor start again in every other process.
     */
    private function shareCounters(): void
    {
        if ($this->enabled && $this->redis === null && $this->memoryCache->getDriver() === RamCacheDriver::Memory) {
            $this->sharedCounter ??= SharedCounter::inRuntime('rate-limit');
        }
    }

    /**
     * Registers or updates a named rate-limit policy (e.g. `'global'`, `'atpi'`, `'livedata'`, `'login'`).
     */
    public function registerPolicy(string $policy, int $maxAttempts, int|Duration $decay): self
    {
        $cleanName = \trim($policy) !== '' ? \trim($policy) : 'global';
        if (!isset($this->policies[$cleanName]) && \count($this->policies) >= 128) {
            $oldest = \array_key_first($this->policies);
            if ($oldest !== null && $oldest !== 'global') {
                unset($this->policies[$oldest]);
            }
        }

        $decaySec = $decay instanceof Duration ? (int) $decay->seconds : $decay;
        $this->policies[$cleanName] = [
            'maxAttempts' => \clamp($maxAttempts, 1, 10_000_000),
            'decaySeconds' => \clamp($decaySec, 1, 604_800),
        ];

        return $this;
    }

    /**
     * Records `$cost` hit(s) against `$identifier` under `$policy` (or explicit `$maxAttempts` / `$decay`)
     * and returns an immutable `RateLimitDecision`.
     */
    public function attempt(
        #[SensitiveParameter]
        string $identifier,
        ?int $maxAttempts = null,
        int|Duration|null $decay = null,
        string $policy = 'global',
        int $cost = 1,
        ?int $nowEpoch = null,
    ): RateLimitDecision {
        $spec = $this->policies[$policy] ?? $this->policies['global'] ?? ['maxAttempts' => 120, 'decaySeconds' => 60];
        $limit = $maxAttempts !== null ? \clamp($maxAttempts, 1, 10_000_000) : $spec['maxAttempts'];
        $decaySec = $decay !== null
            ? \clamp($decay instanceof Duration ? (int) $decay->seconds : $decay, 1, 604_800)
            : $spec['decaySeconds'];

        $now = $nowEpoch ?? \time();
        $windowIndex = \intdiv($now, $decaySec);
        $resetAt = ($windowIndex + 1) * $decaySec;
        $ttl = \max(1, $resetAt - $now);

        $hashedId = \hash('xxh3', $identifier);
        $bucketKey = "{$this->prefix}{$policy}:{$windowIndex}:{$hashedId}";

        if (!$this->enabled) {
            return new RateLimitDecision(
                allowed: true,
                policy: $policy,
                bucketKey: $bucketKey,
                limit: $limit,
                remaining: $limit,
                hits: 0,
                resetAtEpoch: $resetAt,
                retryAfterSeconds: 0,
            );
        }

        $step = \clamp($cost, 1, 10_000);
        $hits = $this->incrementWindowCounter($bucketKey, $step, $ttl);
        $allowed = $hits <= $limit;
        $remaining = \max(0, $limit - $hits);

        return new RateLimitDecision(
            allowed: $allowed,
            policy: $policy,
            bucketKey: $bucketKey,
            limit: $limit,
            remaining: $remaining,
            hits: $hits,
            resetAtEpoch: $resetAt,
            retryAfterSeconds: $allowed ? 0 : $ttl,
        );
    }

    /**
     * Evaluates an incoming `Request` against `$policy` without throwing.
     */
    public function checkRequest(Request $request, string $policy = 'global', ?int $nowEpoch = null): RateLimitDecision
    {
        $spec = $this->policies[$policy] ?? $this->policies['global'] ?? ['maxAttempts' => 120, 'decaySeconds' => 60];
        $now = $nowEpoch ?? \time();
        $resetAt = (\intdiv($now, $spec['decaySeconds']) + 1) * $spec['decaySeconds'];

        if (!$this->enabled || (\PHP_SAPI === 'cli' && !$this->enforceInCli)) {
            return new RateLimitDecision(
                allowed: true,
                policy: $policy,
                bucketKey: 'bypass',
                limit: $spec['maxAttempts'],
                remaining: $spec['maxAttempts'],
                hits: 0,
                resetAtEpoch: $resetAt,
            );
        }

        // Preflight `OPTIONS` requests are not charged against client quota
        if ($request->isOptions()) {
            return new RateLimitDecision(
                allowed: true,
                policy: $policy,
                bucketKey: 'options_preflight',
                limit: $spec['maxAttempts'],
                remaining: $spec['maxAttempts'],
                hits: 0,
                resetAtEpoch: $resetAt,
            );
        }

        $clientIp = $request->getClientIp(trustProxy: $this->trustProxy);
        if (isset($this->exemptIps[$clientIp])) {
            return new RateLimitDecision(
                allowed: true,
                policy: $policy,
                bucketKey: 'exempt:' . $clientIp,
                limit: $spec['maxAttempts'],
                remaining: $spec['maxAttempts'],
                hits: 0,
                resetAtEpoch: $resetAt,
            );
        }

        // The address is always counted. A token is not verified yet, so on its own it could be invented for every request.
        $byAddress = $this->attempt('ip:' . self::networkOf($clientIp), policy: $policy, nowEpoch: $now);
        $credential = $request->getBearerToken() ?? $request->getApiKey();
        if (!$byAddress->allowed || $credential === null) {
            return $byAddress;
        }

        $byCredential = $this->attempt('credential:' . $credential, policy: $policy, nowEpoch: $now);

        return $byCredential->remaining < $byAddress->remaining || !$byCredential->allowed ? $byCredential : $byAddress;
    }

    /**
     * Returns the part of the address that belongs to one customer of a network provider. A single customer has
     * 2^64 addresses of IPv6 and could otherwise use a new one for every request.
     */
    public static function networkOf(string $ip): string
    {
        $packed = \filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false ? \inet_pton($ip) : false;
        if ($packed === false) {
            return $ip;
        }

        return \str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")
            ? (string) \inet_ntop(\substr($packed, 12))
            : \inet_ntop(\substr($packed, 0, 8) . \str_repeat("\0", 8)) . '/64';
    }

    /**
     * Earliest-stage kernel guard: validates `maxBodyBytes` (`413`) and rate-limit quota (`429`),
     * attaching `X-RateLimit-*` / `Retry-After` headers onto `$response`.
     */
    public function enforceRequest(
        Request $request,
        Response $response,
        string $policy = 'global',
        ?int $nowEpoch = null,
    ): RateLimitDecision {
        if ($this->maxBodyBytes > 0) {
            $length = $request->measureBody($this->maxBodyBytes);
            if ($length > $this->maxBodyBytes) {
                throw new PayloadTooLargeException($length, $this->maxBodyBytes);
            }
        }

        if ($policy === 'global') {
            $policy = $this->pathPolicies[$request->getUrl()] ?? $policy;
        }
        $decision = $this->checkRequest($request, $policy, $nowEpoch);
        if ($decision->bucketKey !== 'bypass' && $decision->bucketKey !== 'options_preflight') {
            $response->withRateLimitHeaders(
                limit: $decision->limit,
                remaining: $decision->remaining,
                resetAtEpoch: $decision->resetAtEpoch,
                retryAfterSeconds: $decision->allowed ? null : $decision->retryAfterSeconds,
            );
        }

        if (!$decision->allowed) {
            throw new TooManyRequestsException($decision);
        }

        return $decision;
    }

    /**
     * Counts requests to one path separately, so other requests from the same address do not use up its limit.
     */
    public function limitPathSeparately(string $path, string $policy, int $maxAttempts, int|Duration $decay): self
    {
        $this->pathPolicies[$path] = $policy;

        return $this->registerPolicy($policy, $maxAttempts, $decay);
    }

    /**
     * Resets the current time-window counter for `$identifier` under `$policy`.
     */
    public function reset(#[SensitiveParameter] string $identifier, string $policy = 'global', ?int $nowEpoch = null): void
    {
        $spec = $this->policies[$policy] ?? $this->policies['global'] ?? ['maxAttempts' => 120, 'decaySeconds' => 60];
        $now = $nowEpoch ?? \time();
        $windowIndex = \intdiv($now, $spec['decaySeconds']);
        $hashedId = \hash('xxh3', $identifier);
        $bucketKey = "{$this->prefix}{$policy}:{$windowIndex}:{$hashedId}";

        if ($this->redis !== null) {
            $this->redis->del($bucketKey);
        }
        $this->sharedCounter?->forget($bucketKey);
        $this->memoryCache->delete($bucketKey);
    }

    private function incrementWindowCounter(string $bucketKey, int $step, int $ttlSeconds): int
    {
        if ($this->redis !== null) {
            $total = 0;
            for ($i = 0; $i < $step; $i++) {
                $total = $this->redis->incr($bucketKey, $ttlSeconds);
            }
            if ($total > 0) {
                return $total;
            }
        }

        if ($this->sharedCounter !== null) {
            return $this->sharedCounter->increment($bucketKey, $ttlSeconds, $step);
        }

        return $this->memoryCache->increment($bucketKey, $step, Duration::fromSeconds($ttlSeconds));
    }
}
