<?php

declare(strict_types=1);

namespace Atom\Async;

use Atom\Config\Config;

/**
 * Stateless PHP runtime & configuration capability detector (`final readonly`).
 *
 * Detects:
 * - Whether PHP runs under FPM (`fpm-fcgi`) or plain FastCGI (`cgi-fcgi`),
 * - Whether the runtime must execute code immediately (`ImmediateOnly`) or can flush the HTTP response
 *   to the client first and execute post-response code (`ReturnThenContinue`),
 * - Whether Swoole or OpenSwoole is active in PHP OR configured in `config/app.php` / `config/async.php` / `.env`,
 *   ensuring identical detection and capability marking in both live workers and config-driven setups.
 */
final readonly class RuntimeDetector
{
    public const string VERSION = '1.0.0';

    public function __construct(
        public RuntimeEngine $engine,
        public ResponseExecutionStrategy $strategy,
        public string $sapi,
        public bool $isFpm,
        public bool $isFastCgi,
        public bool $hasFastCgiFinishRequest,
        public bool $hasFrankenPhpFinishRequest,
        public bool $hasLiteSpeedFinishRequest,
        public bool $swooleExtensionLoaded,
        public bool $openSwooleExtensionLoaded,
        public bool $inSwooleCoroutine,
        public bool $swooleConfigured,
        public bool $openSwooleConfigured,
    ) {}

    /**
     * Automatically inspects PHP SAPI, native finish functions, loaded extensions, and Atom `Config` / `.env`.
     *
     * Optional override parameters allow deterministic unit testing of every SAPI and configuration combination.
     *
     * @param array<string, mixed>|null $appConfig
     * @param array<string, mixed>|null $asyncConfig
     * @param list<string>|null $availableFunctionsOverride
     * @param list<string>|null $loadedExtensionsOverride
     */
    public static function detect(
        ?array $appConfig = null,
        ?array $asyncConfig = null,
        ?string $sapiOverride = null,
        ?array $availableFunctionsOverride = null,
        ?array $loadedExtensionsOverride = null,
        ?bool $inCoroutineOverride = null,
    ): self {
        $resolvedAppCfg = $appConfig ?? (Config::isLoaded('app') && \is_array($cfg = Config::get('app')) ? $cfg : []);
        $resolvedAsyncCfg = $asyncConfig ?? (Config::isLoaded('async') && \is_array($aCfg = Config::get('async')) ? $aCfg : []);

        $sapi = \strtolower(\trim($sapiOverride ?? \PHP_SAPI));

        $hasFunction = static function (string $fn) use ($availableFunctionsOverride): bool {
            if ($availableFunctionsOverride !== null) {
                return \in_array($fn, $availableFunctionsOverride, true);
            }
            return \function_exists($fn);
        };

        $hasExtension = static function (string $ext) use ($loadedExtensionsOverride): bool {
            if ($loadedExtensionsOverride !== null) {
                return \in_array(\strtolower($ext), \array_map(\strtolower(...), $loadedExtensionsOverride), true);
            }
            return \extension_loaded($ext);
        };

        $hasFastCgiFinish = $hasFunction('fastcgi_finish_request');
        $hasFrankenFinish = $hasFunction('frankenphp_finish_request');
        $hasLiteSpeedFinish = $hasFunction('litespeed_finish_request');

        $swooleExt = $hasExtension('swoole');
        $openSwooleExt = $hasExtension('openswoole');
        $inCoroutine = $inCoroutineOverride ?? Async::isInSwooleCoroutine();

        [$swooleCfg, $openSwooleCfg, $configuredEngine] = self::inspectConfiguration($resolvedAppCfg, $resolvedAsyncCfg);

        $isFpm = $sapi === 'fpm-fcgi' || ($configuredEngine === 'fpm' && ($sapi === 'cgi-fcgi' || $hasFastCgiFinish));
        $isFastCgi = $isFpm || $sapi === 'cgi-fcgi' || \str_contains($sapi, 'fcgi') || $hasFastCgiFinish;

        $isOpenSwooleMode = $openSwooleCfg || ($openSwooleExt && ($inCoroutine || $swooleCfg || $configuredEngine === 'auto'));
        $isSwooleMode = $isOpenSwooleMode || $swooleCfg || ($swooleExt && $inCoroutine);

        $engine = match (true) {
            $isOpenSwooleMode => RuntimeEngine::OpenSwoole,
            $isSwooleMode => RuntimeEngine::Swoole,
            $hasFrankenFinish || $sapi === 'frankenphp' || $configuredEngine === 'frankenphp' => RuntimeEngine::FrankenPhp,
            $hasLiteSpeedFinish || $sapi === 'litespeed' => RuntimeEngine::LiteSpeed,
            $sapi === 'fpm-fcgi' || ($isFpm && $hasFastCgiFinish) => RuntimeEngine::FpmFastCgi,
            $isFastCgi => RuntimeEngine::FastCgi,
            $sapi === 'cli-server' => RuntimeEngine::CliServer,
            $sapi === 'cli' || $sapi === 'phpdbg' => RuntimeEngine::Cli,
            default => RuntimeEngine::HttpSapi,
        };

        $canFinishEarly = $hasFastCgiFinish
            || $hasFrankenFinish
            || $hasLiteSpeedFinish
            || $isSwooleMode
            || $isOpenSwooleMode;

        $strategy = $canFinishEarly
            ? ResponseExecutionStrategy::ReturnThenContinue
            : ResponseExecutionStrategy::ImmediateOnly;

        return new self(
            engine: $engine,
            strategy: $strategy,
            sapi: $sapi,
            isFpm: $isFpm,
            isFastCgi: $isFastCgi,
            hasFastCgiFinishRequest: $hasFastCgiFinish,
            hasFrankenPhpFinishRequest: $hasFrankenFinish,
            hasLiteSpeedFinishRequest: $hasLiteSpeedFinish,
            swooleExtensionLoaded: $swooleExt,
            openSwooleExtensionLoaded: $openSwooleExt,
            inSwooleCoroutine: $inCoroutine,
            swooleConfigured: $swooleCfg,
            openSwooleConfigured: $openSwooleCfg,
        );
    }

    /**
     * Returns true when PHP is running in FPM (`fpm-fcgi`).
     */
    public function isFpmMode(): bool
    {
        return $this->isFpm;
    }

    /**
     * Returns true when PHP is running under any FastCGI SAPI (`fpm-fcgi` or `cgi-fcgi`),
     * regardless of whether `fastcgi_finish_request()` is available.
     */
    public function isFastCgiMode(): bool
    {
        return $this->isFastCgi;
    }

    /**
     * Returns true when PHP is in FastCGI mode WITHOUT early request finish capability
     * (meaning code must execute immediately before returning).
     */
    public function isFastCgiImmediateOnly(): bool
    {
        return $this->isFastCgi && $this->strategy === ResponseExecutionStrategy::ImmediateOnly;
    }

    /**
     * Returns true when PHP can flush and return the response to the user first,
     * and then continue executing final/post-response code (`fastcgi_finish_request()`,
     * FrankenPHP, LiteSpeed, or Swoole/OpenSwoole).
     */
    public function canReturnResponseAndContinue(): bool
    {
        return $this->strategy === ResponseExecutionStrategy::ReturnThenContinue;
    }

    /**
     * Alias for `canReturnResponseAndContinue()`.
     */
    public function canExecuteAfterResponse(): bool
    {
        return $this->canReturnResponseAndContinue();
    }

    /**
     * Returns true when the current runtime CANNOT continue after sending the response
     * and must execute tasks immediately before finishing.
     */
    public function mustExecuteImmediately(): bool
    {
        return $this->strategy === ResponseExecutionStrategy::ImmediateOnly;
    }

    /**
     * Returns true when EITHER Swoole OR OpenSwoole is active at runtime OR enabled in configuration.
     */
    public function isSwooleMode(): bool
    {
        return $this->engine === RuntimeEngine::Swoole
            || $this->engine === RuntimeEngine::OpenSwoole
            || $this->swooleConfigured
            || $this->openSwooleConfigured
            || $this->inSwooleCoroutine;
    }

    /**
     * Returns true specifically when OpenSwoole is active at runtime OR selected in configuration.
     */
    public function isOpenSwooleMode(): bool
    {
        return $this->engine === RuntimeEngine::OpenSwoole
            || $this->openSwooleConfigured
            || ($this->openSwooleExtensionLoaded && $this->inSwooleCoroutine);
    }

    /**
     * Returns true when configuration (`app.php`, `async.php`, or `.env`) explicitly enables Swoole or OpenSwoole.
     */
    public function isSwooleConfigured(): bool
    {
        return $this->swooleConfigured || $this->openSwooleConfigured;
    }

    /**
     * Returns true when configuration explicitly targets OpenSwoole (`runtimeEngine = 'openswoole'`,
     * `OPENSWOOLE_ON = true`, or `ASYNC_DRIVER = 'openswoole'`).
     */
    public function isOpenSwooleConfigured(): bool
    {
        return $this->openSwooleConfigured;
    }

    /**
     * Returns true when running inside a persistent worker loop (Swoole, OpenSwoole, or FrankenPHP worker).
     */
    public function isPersistentWorker(): bool
    {
        return $this->isSwooleMode() || $this->engine === RuntimeEngine::FrankenPhp;
    }

    /**
     * The same process after it became a server of Swoole / OpenSwoole, whatever `APP_RUNTIME_ENGINE` says.
     */
    public function asServer(bool $isOpenSwoole): self
    {
        return new self(
            engine: $isOpenSwoole ? RuntimeEngine::OpenSwoole : RuntimeEngine::Swoole,
            strategy: ResponseExecutionStrategy::ReturnThenContinue,
            sapi: $this->sapi,
            isFpm: false,
            isFastCgi: false,
            hasFastCgiFinishRequest: $this->hasFastCgiFinishRequest,
            hasFrankenPhpFinishRequest: $this->hasFrankenPhpFinishRequest,
            hasLiteSpeedFinishRequest: $this->hasLiteSpeedFinishRequest,
            swooleExtensionLoaded: $this->swooleExtensionLoaded,
            openSwooleExtensionLoaded: $this->openSwooleExtensionLoaded,
            inSwooleCoroutine: $this->inSwooleCoroutine,
            swooleConfigured: true,
            openSwooleConfigured: $isOpenSwoole,
        );
    }

    /**
     * Flushes buffered HTTP output and detaches the client connection in FPM / FrankenPHP / LiteSpeed SAPIs
     * so subsequent post-response tasks execute with zero user-perceived latency.
     *
     * Note: In Swoole/OpenSwoole HTTP servers, `$swooleResponse->end($body)` detaches the client directly
     * inside `OpenSwooleServer`, so SAPI finish functions are intentionally skipped there.
     */
    public function flushResponseToClient(): bool
    {
        if ($this->inSwooleCoroutine || $this->engine === RuntimeEngine::Swoole || $this->engine === RuntimeEngine::OpenSwoole) {
            return false;
        }

        if ($this->hasFastCgiFinishRequest && \function_exists('fastcgi_finish_request')) {
            return \fastcgi_finish_request();
        }

        if ($this->hasFrankenPhpFinishRequest && \function_exists('frankenphp_finish_request')) {
            return (bool) \frankenphp_finish_request();
        }

        if ($this->hasLiteSpeedFinishRequest && \function_exists('litespeed_finish_request')) {
            return (bool) \litespeed_finish_request();
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'engine' => $this->engine->value,
            'strategy' => $this->strategy->value,
            'sapi' => $this->sapi,
            'isFpm' => $this->isFpm,
            'isFastCgi' => $this->isFastCgi,
            'isFastCgiImmediateOnly' => $this->isFastCgiImmediateOnly(),
            'canReturnResponseAndContinue' => $this->canReturnResponseAndContinue(),
            'mustExecuteImmediately' => $this->mustExecuteImmediately(),
            'isSwooleMode' => $this->isSwooleMode(),
            'isOpenSwooleMode' => $this->isOpenSwooleMode(),
            'isSwooleConfigured' => $this->isSwooleConfigured(),
            'isOpenSwooleConfigured' => $this->openSwooleConfigured,
            'swooleExtensionLoaded' => $this->swooleExtensionLoaded,
            'openSwooleExtensionLoaded' => $this->openSwooleExtensionLoaded,
            'inSwooleCoroutine' => $this->inSwooleCoroutine,
            'hasFastCgiFinishRequest' => $this->hasFastCgiFinishRequest,
            'hasFrankenPhpFinishRequest' => $this->hasFrankenPhpFinishRequest,
            'hasLiteSpeedFinishRequest' => $this->hasLiteSpeedFinishRequest,
        ];
    }

    /**
     * @param array<string, mixed> $appConfig
     * @param array<string, mixed> $asyncConfig
     * @return array{0: bool, 1: bool, 2: string} `[swooleConfigured, openSwooleConfigured, runtimeEngine]`
     */
    private static function inspectConfiguration(array $appConfig, array $asyncConfig): array
    {
        $useEnvFallback = $appConfig === [];
        $stateless = \is_array($appConfig['stateless'] ?? null) ? $appConfig['stateless'] : [];
        $runtimeEngine = \strtolower(\trim((string) ($stateless['runtimeEngine'] ?? ($useEnvFallback && \function_exists('env') ? env('APP_RUNTIME_ENGINE', '') : ''))));

        $swooleBlock = \is_array($stateless['swoole'] ?? null) ? $stateless['swoole'] : [];
        $openSwooleBlock = \is_array($stateless['openswoole'] ?? null) ? $stateless['openswoole'] : [];

        $swooleOnFlag = (bool) ($swooleBlock['on'] ?? ($useEnvFallback && \function_exists('env') ? env('SWOOLE_ON', false) : false));
        $openSwooleOnFlag = (bool) ($openSwooleBlock['on'] ?? ($useEnvFallback && \function_exists('env') ? env('OPENSWOOLE_ON', false) : false));

        $useAsyncEnvFallback = $asyncConfig === [];
        $asyncDefault = \strtolower(\trim((string) (
            (\is_array($asyncConfig['driver'] ?? null) ? ($asyncConfig['driver']['driver'] ?? null) : null)
            ?? ($asyncConfig['default'] ?? ($useAsyncEnvFallback && \function_exists('env') ? env('ASYNC_DRIVER', '') : ''))
        )));

        $openSwooleConfigured = $runtimeEngine === 'openswoole'
            || $openSwooleOnFlag
            || $asyncDefault === 'openswoole';

        $swooleConfigured = $openSwooleConfigured
            || $runtimeEngine === 'swoole'
            || $swooleOnFlag
            || $asyncDefault === 'swoole';

        return [$swooleConfigured, $openSwooleConfigured, $runtimeEngine];
    }
}
