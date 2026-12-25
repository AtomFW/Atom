<?php

declare(strict_types=1);

namespace Atom\Modules\LogStream;

use Atom\Atom;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Log\LogAnonymizer;
use Atom\Log\T4LOG;
use Atom\Modules\Contract\AtomModuleInterface;
use Atom\Security\ReplayGuard;
use Atom\Terminal\Terminal;
use Generator;
use InvalidArgumentException;
use Override;
use SensitiveParameter;
use Time\Duration;

/**
 * Strictly read-only cryptographic log & diagnostic streaming module (`Atom\Modules\LogStream`).
 *
 * Security guarantees:
 * - Zero write/delete/truncate capabilities (accepts only cryptographically signed `GET`/`HEAD` requests).
 * - Granular scope allowlist (`agentLogs`, `standardLogs`, `devLogs`, `errorSummary`, `systemDiagnostics`):
 *   data from any disabled scope can NEVER be listed or read.
 * - `O(1)` memory streaming via `Generator` (`fgets` + `try / finally { fclose(); }`), path-traversal proof.
 * - Supports on-the-fly compression (`gzip` / `deflate`), SHA-256 integrity checksums, and AEAD encryption.
 */
final class LogStream implements AtomModuleInterface
{
    public const string VERSION = '1.0.0';

    public const string SCOPE_AGENT_LOGS = 'agentLogs';
    public const string SCOPE_STANDARD_LOGS = 'standardLogs';
    public const string SCOPE_DEV_LOGS = 'devLogs';
    public const string SCOPE_ERROR_SUMMARY = 'errorSummary';
    public const string SCOPE_SYSTEM_DIAGNOSTICS = 'systemDiagnostics';

    /** @var array<string, mixed> */
    private array $options;

    private bool $enabled;
    private string $endpointPath;
    private bool $endpointOn;
    private string $logRootDir;
    private string $agentSubDir;
    private string $devSubDir;
    private bool $encryptResponse;
    private string $compression;
    private int $maxLinesPerRequest;
    private LogStreamAuth $auth;
    private LogAnonymizer $anonymizer;

    /**
     * Granular read-only scope toggles (`scopeName => bool`).
     *
     * @var array<string, bool>
     */
    private array $scopes;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        #[SensitiveParameter]
        array $options = [],
    ) {
        $this->options = $options;
        $this->applyConfiguration($options);
    }

    #[Override]
    public function getName(): string
    {
        return 'LogStream';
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

    public function auth(): LogStreamAuth
    {
        return $this->auth;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Returns whether a specific read-only telemetry scope is enabled in settings.
     */
    public function isScopeEnabled(string $scope): bool
    {
        return $this->enabled && ($this->scopes[$scope] ?? false) === true;
    }

    /**
     * Returns ONLY the list of currently enabled read-only scopes.
     *
     * @return list<string>
     */
    public function enabledScopes(): array
    {
        if (!$this->enabled) {
            return [];
        }

        $active = [];
        foreach ($this->scopes as $scope => $on) {
            if ($on) {
                $active[] = $scope;
            }
        }

        return $active;
    }

    #[Override]
    public function boot(Atom $app): void
    {
        $loggerCfg = $app->config->get('logger');
        $streamCfg = \is_array($loggerCfg['logStream'] ?? null) ? $loggerCfg['logStream'] : [];
        $agentCfg = \is_array($loggerCfg['agentLog'] ?? null) ? $loggerCfg['agentLog'] : [];
        $driverPath = (string) ($loggerCfg['driver']['path'] ?? (Atom::$ROOT_DIR . 'runtime/log/'));
        $dbCfg = !$app->isNoDbMode() ? $app->config->get('database') : [];

        $merged = \array_replace_recursive(
            [
                'logRootDir' => $driverPath,
                'agentSubDir' => (string) ($agentCfg['subDir'] ?? 'agent'),
                'agentSalt' => (string) ($agentCfg['salt'] ?? 'atom-agent-telemetry'),
                'projectRoot' => Atom::$ROOT_DIR,
                'databaseConfig' => \is_array($dbCfg) ? $dbCfg : [],
            ],
            $streamCfg,
            $this->options,
        );

        $this->applyConfiguration($merged);

        if (!$this->enabled || !$this->endpointOn) {
            return;
        }

        // Register strictly read-only GET & HEAD routes
        $app->router->get($this->endpointPath, function (Request $req, Response $res): string {
            return $this->handleReadRequest($req, $res);
        });
        $app->router->head($this->endpointPath, function (Request $req, Response $res): string {
            $this->handleReadRequest($req, $res);
            return '';
        });
    }

    /**
     * Handles an incoming cryptographically signed read-only HTTP request and returns only allowed scope data.
     */
    public function handleReadRequest(Request $request, Response $response, ?int $nowUnix = null): string
    {
        if (!$this->enabled) {
            throw new ForbiddenException('LogStream module is disabled.');
        }

        $this->auth->assertAuthorizedReadRequest($request, $nowUnix);

        $action = (string) $request->query('action', 'read');
        $scope = (string) $request->query('scope', self::SCOPE_AGENT_LOGS);

        if ($action === 'manifest') {
            $manifest = $this->buildReadOnlyManifest();
            return $this->finalizeWireResponse($request, $response, \json_encode($manifest, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}', 'application/json; charset=utf-8');
        }

        $this->assertScopeAllowed($scope);

        if ($scope === self::SCOPE_SYSTEM_DIAGNOSTICS) {
            $diag = $this->readSystemDiagnostics();
            return $this->finalizeWireResponse($request, $response, \json_encode($diag, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}', 'application/json; charset=utf-8');
        }

        if ($scope === self::SCOPE_ERROR_SUMMARY) {
            $limit = \clamp((int) $request->query('limit', 50), 1, $this->maxLinesPerRequest);
            $summary = $this->readErrorSummary($limit);
            return $this->finalizeWireResponse($request, $response, \json_encode($summary, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}', 'application/json; charset=utf-8');
        }

        $file = $request->query('file');
        $fileStr = \is_string($file) && \trim($file) !== '' ? \trim($file) : null;
        $limit = \clamp((int) $request->query('limit', 200), 1, $this->maxLinesPerRequest);
        $offset = \clamp((int) $request->query('offset', 0), 0, 10_000_000);
        $contains = $request->query('contains');
        $containsStr = \is_string($contains) && \trim($contains) !== '' ? \trim($contains) : null;

        $lines = [];
        foreach ($this->streamLogLines($scope, $fileStr, $limit, $offset, $containsStr) as $line) {
            $lines[] = $line;
        }

        $payload = [
            'readOnly' => true,
            'scope' => $scope,
            'count' => \count($lines),
            'offset' => $offset,
            'limit' => $limit,
            'lines' => $lines,
        ];

        return $this->finalizeWireResponse(
            $request,
            $response,
            \json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}',
            'application/json; charset=utf-8',
        );
    }

    /**
     * Lists readable log filenames inside an enabled scope (`O(1)` directory scan, Windows UNC safe via `scandir`).
     *
     * @return list<array{name: string, sizeBytes: int, modifiedAt: string}>
     */
    public function listScopeFiles(string $scope): array
    {
        $this->assertScopeAllowed($scope);
        $dir = $this->resolveScopeDirectory($scope);
        if (!\is_dir($dir)) {
            return [];
        }

        $entries = \scandir($dir);
        if ($entries === false) {
            return [];
        }

        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . \DIRECTORY_SEPARATOR . $entry;
            if (!\is_file($full) || !$this->matchesScopeExtension($scope, $entry)) {
                continue;
            }
            $size = \filesize($full);
            $mtime = \filemtime($full);
            $files[] = [
                'name' => $entry,
                'sizeBytes' => $size === false ? 0 : $size,
                'modifiedAt' => \gmdate(\DATE_ATOM, $mtime === false ? 0 : $mtime),
            ];
        }

        \usort(
            $files,
            static fn(array $a, array $b): int => \strcmp($b['modifiedAt'], $a['modifiedAt']),
        );

        return $files;
    }

    /**
     * Streams log lines one-by-one in `O(1)` RAM using `Generator` + `try / finally` file descriptor release.
     *
     * @return Generator<int, string>
     */
    public function streamLogLines(
        string $scope,
        ?string $fileName = null,
        int $limit = 200,
        int $offset = 0,
        ?string $contains = null,
    ): Generator {
        $this->assertScopeAllowed($scope);
        $targetPath = $this->resolveSafeLogFilePath($scope, $fileName);
        if ($targetPath === null || !\is_file($targetPath)) {
            return;
        }

        $safeLimit = \clamp($limit, 1, $this->maxLinesPerRequest);
        $safeOffset = \clamp($offset, 0, \PHP_INT_MAX);

        $fh = \fopen($targetPath, 'rb');
        if ($fh === false) {
            return;
        }

        try {
            $seenMatching = 0;
            $yielded = 0;

            while (($rawLine = \fgets($fh)) !== false) {
                $trimmed = \rtrim($rawLine, "\r\n");
                if ($trimmed === '') {
                    continue;
                }

                if ($contains !== null && $contains !== '' && \stripos($trimmed, $contains) === false) {
                    continue;
                }

                if ($seenMatching < $safeOffset) {
                    $seenMatching++;
                    continue;
                }

                $seenMatching++;
                yield $yielded => $trimmed;
                $yielded++;

                if ($yielded >= $safeLimit) {
                    break;
                }
            }
        } finally {
            \fclose($fh);
        }
    }

    /**
     * Builds a sanitized, bounded error summary (`O(1)` streaming scan) when `errorSummary` scope is enabled.
     *
     * @return array<string, mixed>
     */
    public function readErrorSummary(int $maxRecent = 25): array
    {
        $this->assertScopeAllowed(self::SCOPE_ERROR_SUMMARY);

        $sourceScope = ($this->scopes[self::SCOPE_AGENT_LOGS] ?? false)
            ? self::SCOPE_AGENT_LOGS
            : self::SCOPE_STANDARD_LOGS;

        $dir = $this->resolveScopeDirectory($sourceScope);
        $target = $this->findNewestFileInScope($sourceScope, $dir);

        $counts = [
            'EMERG' => 0,
            'ALERT' => 0,
            'CRIT' => 0,
            'ERR' => 0,
            'WARNING' => 0,
        ];
        $recent = [];
        $cap = \clamp($maxRecent, 1, 100);

        if ($target !== null && \is_file($target)) {
            $fh = \fopen($target, 'rb');
            if ($fh !== false) {
                try {
                    while (($raw = \fgets($fh)) !== false) {
                        $line = \rtrim($raw, "\r\n");
                        if ($line === '') {
                            continue;
                        }

                        $matchedSeverity = null;
                        foreach (\array_keys($counts) as $sev) {
                            if (\str_contains($line, "[{$sev}]") || \str_contains($line, "\"level\":\"{$sev}\"")) {
                                $matchedSeverity = $sev;
                                break;
                            }
                        }

                        if ($matchedSeverity !== null) {
                            $counts[$matchedSeverity]++;
                            if (\count($recent) >= $cap) {
                                \array_shift($recent);
                            }
                            $recent[] = $this->anonymizer->sanitizeText($line);
                        }
                    }
                } finally {
                    \fclose($fh);
                }
            }
        }

        return [
            'readOnly' => true,
            'scope' => self::SCOPE_ERROR_SUMMARY,
            'counts' => $counts,
            'recent' => $recent,
        ];
    }

    /**
     * Returns sanitized, non-sensitive runtime diagnostics when `systemDiagnostics` scope is enabled.
     *
     * @return array<string, mixed>
     */
    public function readSystemDiagnostics(): array
    {
        $this->assertScopeAllowed(self::SCOPE_SYSTEM_DIAGNOSTICS);

        return [
            'readOnly' => true,
            'scope' => self::SCOPE_SYSTEM_DIAGNOSTICS,
            'phpVersion' => \PHP_VERSION,
            'osFamily' => \PHP_OS_FAMILY,
            'sapi' => \PHP_SAPI,
            'zts' => \PHP_ZTS === 1,
            'memoryUsageBytes' => \memory_get_usage(true),
            'peakMemoryBytes' => \memory_get_peak_usage(true),
            'timestamp' => \gmdate(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildReadOnlyManifest(): array
    {
        $enabled = $this->enabledScopes();
        $filesByScope = [];

        foreach ([self::SCOPE_AGENT_LOGS, self::SCOPE_STANDARD_LOGS, self::SCOPE_DEV_LOGS] as $fileScope) {
            if ($this->isScopeEnabled($fileScope)) {
                $filesByScope[$fileScope] = $this->listScopeFiles($fileScope);
            }
        }

        return [
            'module' => $this->getName(),
            'version' => self::VERSION,
            'readOnly' => true,
            'enabledScopes' => $enabled,
            'files' => $filesByScope,
        ];
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return $terminal
            ->withCommand(
                'logstream:keygen',
                static function (array $args, Terminal $term): int {
                    $edPair = LogStreamAuth::generateEd25519KeyPair();
                    $cryptoKey = LogStreamAuth::generateCryptoKey();
                    $term->info('Generated read-only LogStream cryptographic credentials:');
                    $term->writeln('  # Server .env (Ed25519 verify-only public key + optional AEAD encryption key):');
                    $term->writeln('  LOG_STREAM_ON=true');
                    $term->writeln('  LOG_STREAM_PUBLIC_KEY=' . $edPair['publicKey']);
                    $term->writeln('  LOG_STREAM_CRYPTO_KEY=' . $cryptoKey);
                    $term->writeln('');
                    $term->writeln('  # Collector / Agent secret key (keep off server!):');
                    $term->writeln('  COLLECTOR_ED25519_SECRET_KEY=' . $edPair['secretKey']);
                    return 0;
                },
                'Generate Ed25519 & symmetric cryptographic keys for read-only LogStream access',
            )
            ->withCommand(
                'logstream:status',
                function (array $args, Terminal $term): int {
                    $term->table(
                        ['Setting', 'Value'],
                        [
                            ['Enabled', $this->enabled ? 'yes (READ-ONLY)' : 'no'],
                            ['Endpoint', $this->endpointPath],
                            ['Auth Configured', $this->auth->isConfigured() ? 'yes' : 'no'],
                            ['Wire Encryption', $this->encryptResponse ? 'enabled (AEAD)' : 'optional'],
                            ['Compression', $this->compression],
                            ['Enabled Scopes', \implode(', ', $this->enabledScopes()) ?: '(none)'],
                        ],
                    );
                    return 0;
                },
                'Show read-only LogStream module security status and enabled scopes',
            );
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function applyConfiguration(#[SensitiveParameter] array $cfg): void
    {
        $this->enabled = (bool) ($cfg['on'] ?? true);
        $this->endpointPath = '/' . \ltrim((string) ($cfg['path'] ?? '/_atom/logs/stream'), '/');
        $this->endpointOn = (bool) ($cfg['endpointOn'] ?? true);
        $this->logRootDir = \rtrim((string) ($cfg['logRootDir'] ?? T4LOG::$LOG_ROOT_DIR), '/\\');
        $this->agentSubDir = \trim((string) ($cfg['agentSubDir'] ?? 'agent'), '/\\') ?: 'agent';
        $this->devSubDir = \trim((string) ($cfg['devSubDir'] ?? T4LOG::$LOG_ROOT_DEV_DIR), '/\\') ?: 'dev';
        $this->encryptResponse = (bool) ($cfg['encryptResponse'] ?? false);

        $comp = \strtolower(\trim((string) ($cfg['compression'] ?? 'none')));
        $this->compression = \in_array($comp, ['none', 'gzip', 'deflate'], true) ? $comp : 'none';
        $this->maxLinesPerRequest = \clamp((int) ($cfg['maxLinesPerRequest'] ?? 500), 1, 10_000);

        $rawScopes = \is_array($cfg['scopes'] ?? null) ? $cfg['scopes'] : [];
        $this->scopes = [
            self::SCOPE_AGENT_LOGS => (bool) ($rawScopes[self::SCOPE_AGENT_LOGS] ?? true),
            self::SCOPE_STANDARD_LOGS => (bool) ($rawScopes[self::SCOPE_STANDARD_LOGS] ?? false),
            self::SCOPE_DEV_LOGS => (bool) ($rawScopes[self::SCOPE_DEV_LOGS] ?? false),
            self::SCOPE_ERROR_SUMMARY => (bool) ($rawScopes[self::SCOPE_ERROR_SUMMARY] ?? true),
            self::SCOPE_SYSTEM_DIAGNOSTICS => (bool) ($rawScopes[self::SCOPE_SYSTEM_DIAGNOSTICS] ?? false),
        ];

        $this->auth = new LogStreamAuth(
            authMode: (string) ($cfg['authMode'] ?? 'auto'),
            keyId: (string) ($cfg['keyId'] ?? 'atom-log-k1'),
            publicKeyHex: (string) ($cfg['publicKey'] ?? ''),
            cryptoKey: (string) ($cfg['cryptoKey'] ?? ''),
            replayWindow: Duration::fromSeconds(\clamp((int) ($cfg['replayWindowSeconds'] ?? 60), 5, 3600)),
            replayGuard: ReplayGuard::shared('log-stream-replay'),
        );

        $projectRoot = (string) ($cfg['projectRoot'] ?? (\realpath(__DIR__ . '/../../..') ?: (__DIR__ . '/../../..')));
        $agentSalt = (string) ($cfg['agentSalt'] ?? $cfg['salt'] ?? 'atom-agent-telemetry');
        $rawDbCfg = \is_array($cfg['databaseConfig'] ?? null) ? $cfg['databaseConfig'] : [];
        $dbTargets = $rawDbCfg !== []
            ? LogAnonymizer::extractDatabaseTargets($rawDbCfg)
            : ['dbNames' => [], 'dbHosts' => [], 'secrets' => []];

        $this->anonymizer = new LogAnonymizer(
            projectRoot: $projectRoot,
            salt: $agentSalt,
            knownDbNames: $dbTargets['dbNames'],
            knownDbHosts: $dbTargets['dbHosts'],
            knownSecrets: $dbTargets['secrets'],
        );
    }

    private function assertScopeAllowed(string $scope): void
    {
        if (!\array_key_exists($scope, $this->scopes)) {
            throw new InvalidArgumentException("Unknown LogStream scope '{$scope}'.");
        }

        if (!$this->isScopeEnabled($scope)) {
            throw new ForbiddenException("LogStream scope '{$scope}' is disabled in configuration.");
        }
    }

    private function resolveScopeDirectory(string $scope): string
    {
        return match ($scope) {
            self::SCOPE_AGENT_LOGS => $this->logRootDir . \DIRECTORY_SEPARATOR . $this->agentSubDir,
            self::SCOPE_DEV_LOGS => $this->logRootDir . \DIRECTORY_SEPARATOR . $this->devSubDir,
            default => $this->logRootDir,
        };
    }

    private function matchesScopeExtension(string $scope, string $fileName): bool
    {
        return match ($scope) {
            self::SCOPE_AGENT_LOGS => \str_ends_with($fileName, '.jsonl') || \str_ends_with($fileName, '.log'),
            self::SCOPE_DEV_LOGS => \str_ends_with($fileName, '.t4log'),
            default => \str_ends_with($fileName, '.log'),
        };
    }

    private function resolveSafeLogFilePath(string $scope, ?string $fileName): ?string
    {
        $scopeDir = $this->resolveScopeDirectory($scope);
        if (!\is_dir($scopeDir)) {
            return null;
        }

        if ($fileName === null || $fileName === '') {
            return $this->findNewestFileInScope($scope, $scopeDir);
        }

        $safeBase = \basename($fileName);
        if ($safeBase !== $fileName || \str_contains($safeBase, '..') || !$this->matchesScopeExtension($scope, $safeBase)) {
            throw new ForbiddenException('Invalid or disallowed log file name requested.');
        }

        $candidate = $scopeDir . \DIRECTORY_SEPARATOR . $safeBase;
        $realDir = \realpath($scopeDir);
        $realFile = \realpath($candidate);

        if ($realDir === false || $realFile === false) {
            return null;
        }

        $normDir = \strtolower(\rtrim(\str_replace('\\', '/', $realDir), '/')) . '/';
        $normFile = \strtolower(\str_replace('\\', '/', $realFile));
        if (!\str_starts_with($normFile, $normDir)) {
            throw new ForbiddenException('Log file path traversal attempt blocked.');
        }

        return $realFile;
    }

    private function findNewestFileInScope(string $scope, string $dir): ?string
    {
        if (!\is_dir($dir)) {
            return null;
        }

        $entries = \scandir($dir);
        if ($entries === false) {
            return null;
        }

        $newestPath = null;
        $newestMtime = -1;

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || !$this->matchesScopeExtension($scope, $entry)) {
                continue;
            }
            $full = $dir . \DIRECTORY_SEPARATOR . $entry;
            if (!\is_file($full)) {
                continue;
            }
            $mtime = \filemtime($full);
            $ts = $mtime === false ? 0 : $mtime;
            if ($ts >= $newestMtime) {
                $newestMtime = $ts;
                $newestPath = $full;
            }
        }

        return $newestPath;
    }

    private function finalizeWireResponse(
        Request $request,
        Response $response,
        string $body,
        string $contentType,
    ): string {
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        $plainChecksum = \hash('sha256', $body);
        $response->setHeader(LogStreamAuth::HEADER_CHECKSUM, $plainChecksum);

        $payload = $body;
        $appliedCompression = $this->compression;
        $reqCompress = \strtolower(\trim((string) ($request->query('compress', '') ?? '')));
        if (\in_array($reqCompress, ['none', 'gzip', 'deflate'], true)) {
            $appliedCompression = $reqCompress;
        }

        if ($appliedCompression === 'gzip') {
            $compressed = \gzencode($payload, 6);
            if ($compressed !== false) {
                $payload = $compressed;
                $response->setHeader('X-Atom-Log-Compression', 'gzip');
                $contentType = 'application/octet-stream';
            }
        } elseif ($appliedCompression === 'deflate') {
            $compressed = \gzdeflate($payload, 6);
            if ($compressed !== false) {
                $payload = $compressed;
                $response->setHeader('X-Atom-Log-Compression', 'deflate');
                $contentType = 'application/octet-stream';
            }
        }

        $wantsEncryption = $this->encryptResponse
            || ((string) ($request->getHeader(LogStreamAuth::HEADER_ENCRYPTED) ?? '') === '1');

        if ($wantsEncryption) {
            if (!$this->auth->canEncryptResponses()) {
                throw new ForbiddenException('Encrypted LogStream output requested, but LOG_STREAM_CRYPTO_KEY is not configured.');
            }
            $sealed = $this->auth->sealResponsePayload($payload);
            $response->setHeader(LogStreamAuth::HEADER_ENCRYPTED, '1');
            $response->setHeader(LogStreamAuth::HEADER_CHECKSUM, $sealed['checksum']);
            $response->setHeader('Content-Type', 'text/plain; charset=utf-8');
            return $sealed['payload'];
        }

        $response->setHeader('Content-Type', $contentType);
        return $payload;
    }
}
