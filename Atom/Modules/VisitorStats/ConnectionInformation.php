<?php

declare(strict_types=1);

namespace Atom\Modules\VisitorStats;

use Atom\Config\Settings;
use Atom\Log\T4LOG;
use BrowscapPHP\Browscap;
use BrowscapPHP\BrowscapUpdater;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;
use WhichBrowser\Model\Version;
use WhichBrowser\Parser as WhichBrowserParser;

/**
 * Combined User-Agent parser (WhichBrowser + optional Browscap) with bounded LRU-style cache
 * to prevent memory leaks in long-running Swoole / FrankenPHP workers.
 */
final class ConnectionInformation
{
    private const int MAX_CACHE_ENTRIES = 256;

    private string $userAgent;
    private bool $extends;

    /** @var array<string, mixed> */
    private array $parsed = [];

    /** @var array<string, array<string, mixed>> Bounded cache by UA */
    private static array $cache = [];

    private static bool $browscapAvailable = false;
    private static string $whichBrowserClass = WhichBrowserParser::class;
    private static ?string $browscapClass = null;
    private static ?Browscap $browscap = null;

    private LoggerInterface $logger;

    public function __construct(
        CacheInterface $cache,
        T4LOG $logger,
        ?string $userAgent = null,
        bool $extends = false,
    ) {
        $this->userAgent = $userAgent ?? Settings::of($_SERVER)->string('HTTP_USER_AGENT');
        $this->extends = $extends;
        $this->logger = $logger;

        $key = $this->cacheKey();
        if (isset(self::$cache[$key])) {
            $this->parsed = self::$cache[$key];
            return;
        }

        if ($extends && self::$browscap === null) {
            $this->initBrowscap($cache, $logger);
        }

        $this->parsed = $this->parse();
        self::putCache($key, $this->parsed);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function putCache(string $key, array $entry): void
    {
        if (\count(self::$cache) >= self::MAX_CACHE_ENTRIES) {
            $oldestKey = \array_key_first(self::$cache);
            unset(self::$cache[$oldestKey]);
        }

        self::$cache[$key] = $entry;
    }

    private function initBrowscap(CacheInterface $cache, LoggerInterface $logger): void
    {
        if (self::$browscap !== null) {
            return;
        }

        if (!\class_exists(Browscap::class)) {
            $logger->warning('ConnectionInformation: the package browscap/browscap-php is not installed, so its data is left out.');
            return;
        }

        self::$browscap = new Browscap($cache, $logger);
        self::$browscapAvailable = true;
        self::$browscapClass = Browscap::class;
    }

    /**
     * @return array<string, mixed>
     */
    private function parse(): array
    {
        if (\class_exists(WhichBrowserParser::class)) {
            $wb = $this->normalizeWhichBrowser(new WhichBrowserParser($this->userAgent));
        } else {
            // Without it the browser stays unknown, but the page still works.
            $this->logger->warning('ConnectionInformation: the package whichbrowser/parser is not installed. Run composer install.');
            $wb = [];
        }
        $combined = $wb;

        if ($this->extends && self::$browscap !== null) {
            try {
                $bc = $this->parseBrowscap();
                if ($bc !== []) {
                    $combined = $this->mergePreferFirst($combined, $this->normalizeWichBrowscap($bc));
                }
            } catch (Throwable $th) {
                $this->logger->warning(
                    'ConnectionInformation: Failed to parse user agent with Browscap during initialization. '
                    . 'Run ConnectionInformation::browscapUpdate() to refresh the database.',
                    ['ua' => $this->userAgent, 'exception' => $th]
                );
            }
        }

        return [
            'whichbrowser' => $wb,
            'combined' => $combined,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseBrowscap(): array
    {
        $browser = self::$browscap?->getBrowser($this->userAgent);

        return $browser === null ? [] : Settings::of(\get_object_vars($browser))->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeWhichBrowser(WhichBrowserParser $parser): array
    {
        // The library leaves properties empty when it does not know them, although it documents them as always set.
        $browser = Settings::of(\get_object_vars($parser->browser));
        $os = Settings::of(\get_object_vars($parser->os));
        $device = Settings::of(\get_object_vars($parser->device));

        $browserVersion = self::versionText($browser);
        $osVersion = self::versionText($os);

        $browserName = $browser->string('name');
        $browserType = $browser->string('type');
        $platform = $os->string('name');
        $engine = Settings::of(\get_object_vars($parser->engine))->string('name');
        $deviceType = $device->string('type');
        $deviceModel = $device->string('model');

        return [
            'browserName' => $browserName !== '' ? $browserName : null,
            'browserType' => $browserType !== '' ? $browserType : null,
            'browserVersion' => $browserVersion !== '' ? $browserVersion : null,
            'platform' => $platform !== '' ? $platform : null,
            'osVersion' => $osVersion !== '' ? $osVersion : null,
            'engine' => $engine !== '' ? $engine : null,
            'deviceType' => $deviceType !== '' ? $deviceType : null,
            'deviceModel' => $deviceModel !== '' ? $deviceModel : null,
            'isBot' => $parser->isType('bot'),
            'isMobile' => $parser->isType('mobile'),
            'isTablet' => $parser->isType('tablet'),
            'isDesktop' => $parser->isType('desktop'),
            'all' => $parser,
        ];
    }

    private static function versionText(Settings $part): string
    {
        $version = $part->all()['version'] ?? null;

        return $version instanceof Version ? (string) ($version->value ?? $version->toString()) : '';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalizeWichBrowscap(array $data): array
    {
        $deviceType = \strtolower(Settings::of($data)->string('device_type'));

        return [
            'browserName' => $data['browser'] ?? null,
            'browserVersion' => $data['version'] ?? null,
            'platform' => $data['platform'] ?? null,
            'engine' => $data['renderingengine_name'] ?? null,
            'deviceType' => $data['device_type'] ?? null,
            'deviceModel' => $data['device_code_name'] ?? null,
            'isBot' => \str_contains(\strtolower(Settings::of($data)->string('comment')), 'bot'),
            'isMobile' => $deviceType === 'mobile',
            'isTablet' => $deviceType === 'tablet',
            'isDesktop' => $deviceType === 'desktop',
        ];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array<string, mixed>
     */
    private function mergePreferFirst(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            if (!isset($a[$k]) || $a[$k] === '') {
                $a[$k] = $v;
            }
        }

        return $a;
    }

    private function cacheKey(): string
    {
        return \hash('xxh128', ($this->extends ? '1:' : '0:') . $this->userAgent);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->parsed;
    }

    public function getUserAgent(): string
    {
        return $this->userAgent;
    }

    private function combined(): Settings
    {
        return Settings::of($this->parsed)->section('combined');
    }

    public function getBrowserName(): string
    {
        return $this->combined()->string('browserName', 'Unknown');
    }

    public function getBrowserVersion(): ?string
    {
        $version = $this->combined()->string('browserVersion');

        return $version !== '' ? $version : null;
    }

    public function getPlatform(): string
    {
        return $this->combined()->string('platform', 'Unknown');
    }

    public function getEngine(): ?string
    {
        $combined = $this->combined();
        $engine = $combined->string('engine', $combined->string('renderingengine_name'));

        return $engine !== '' ? $engine : null;
    }

    /**
     * @return array{type: mixed, model: mixed, brand: mixed}
     */
    public function getDevice(): array
    {
        $parsed = Settings::of($this->parsed);
        $combined = $parsed->section('combined')->all();
        $whichBrowser = $parsed->section('whichbrowser')->all();

        return [
            'type' => $combined['deviceType'] ?? $combined['device_name'] ?? $combined['device'] ?? null,
            'model' => $whichBrowser['deviceModel'] ?? $parsed->section('browscap')->all()['Device_Type'] ?? null,
            'brand' => $whichBrowser['device_brand_name'] ?? $whichBrowser['deviceBrand'] ?? null,
        ];
    }

    public function isBot(): bool
    {
        return $this->combined()->bool('isBot');
    }

    public function isMobile(): bool
    {
        return $this->combined()->bool('isMobile');
    }

    public function isTablet(): bool
    {
        return $this->combined()->bool('isTablet');
    }

    public function isDesktop(): bool
    {
        return $this->combined()->bool('isDesktop');
    }

    public function isBrowserVersion(string $version, string $operator = '>='): bool
    {
        $cur = $this->getBrowserVersion();
        if ($cur === null || $cur === '') {
            return false;
        }

        return (bool) \version_compare($cur, $version, $operator);
    }

    public function isBrowserVersionAtLeast(string $version): bool
    {
        return $this->isBrowserVersion($version, '>=');
    }

    public function supportsJavascript(): bool
    {
        $bc = $this->parsed['browscap'] ?? null;
        if (\is_array($bc) && isset($bc['JavaScript'])) {
            return \filter_var($bc['JavaScript'], \FILTER_VALIDATE_BOOLEAN);
        }

        return $this->getEngine() !== null && !$this->isBot();
    }

    public function supportsCookies(): bool
    {
        $bc = $this->parsed['browscap'] ?? null;
        if (\is_array($bc) && isset($bc['Cookies'])) {
            return \filter_var($bc['Cookies'], \FILTER_VALIDATE_BOOLEAN);
        }

        return !$this->isBot();
    }

    public function supportsCssLevel(int $level = 3): bool
    {
        if ($level <= 1) {
            return true;
        }

        $bc = $this->parsed['browscap'] ?? null;
        if (\is_array($bc) && isset($bc['CssVersion'])) {
            return Settings::of($bc)->int('CssVersion') >= $level;
        }

        $engine = \strtolower((string) ($this->getEngine() ?? ''));
        if (\in_array($engine, ['webkit', 'blink', 'gecko', 'edgehtml'], true)) {
            return $level <= 3;
        }

        return $level <= 2;
    }

    public static function getWhichBrowserClass(): string
    {
        return self::$whichBrowserClass;
    }

    public static function getBrowscapClass(): ?string
    {
        return self::$browscapClass;
    }

    /**
     * @return array<string, mixed>
     */
    public function debugState(): array
    {
        return [
            'ua' => $this->userAgent,
            'whichbrowser_class' => self::$whichBrowserClass,
            'browscap_available' => self::$browscapAvailable,
            'browscap_class' => self::$browscapClass,
            'cached' => isset(self::$cache[$this->cacheKey()]),
            'parsed_summary' => [
                'browser' => $this->getBrowserName(),
                'version' => $this->getBrowserVersion(),
                'platform' => $this->getPlatform(),
                'isBot' => $this->isBot(),
                'isMobile' => $this->isMobile(),
            ],
        ];
    }

    public function refresh(bool $recreateBrowscap = false): void
    {
        if ($recreateBrowscap) {
            self::$browscapAvailable = false;
            self::$browscap = null;
        }

        $this->parsed = $this->parse();
        self::putCache($this->cacheKey(), $this->parsed);
    }

    public static function browscapUpdate(CacheInterface $cache, T4LOG $logger): void
    {
        try {
            $updater = new BrowscapUpdater($cache, $logger);
            $updater->update();
        } catch (Throwable $e) {
            $logger->warning('Browscap update failed: ' . $e->getMessage());
        }
    }
}
