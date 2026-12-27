<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\VisitorStats;

use Atom\Log\T4LOG;
use Atom\Modules\VisitorStats\ConnectionInformation;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

final class ConnectionInformationTest extends TestCase
{
    private function makeLogger(): T4LOG
    {
        // T4LOG requires a path; use runtime dir to avoid permissions issues
        return new T4LOG(['logRootDir' => __DIR__ . '/../../../../runtime']);
    }

    private function makeCache(): CacheInterface
    {
        // Use a simple in-memory cache stub implementing PSR-16 for tests
        return new class implements CacheInterface {
            private array $store = [];
            public function get(string $key, mixed $default = null): mixed { return $this->store[$key] ?? $default; }
            public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool { $this->store[$key] = $value; return true; }
            public function delete(string $key): bool { unset($this->store[$key]); return true; }
            public function clear(): bool { $this->store = []; return true; }
            public function getMultiple(iterable $keys, mixed $default = null): iterable { $out=[]; foreach ($keys as $k){$out[$k]=$this->get($k,$default);} return $out; }
            public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool { foreach ($values as $k=>$v){$this->set($k,$v,$ttl);} return true; }
            public function deleteMultiple(iterable $keys): bool { foreach ($keys as $k){$this->delete($k);} return true; }
            public function has(string $key): bool { return array_key_exists($key, $this->store); }
        };
    }

    /**
     * Test to array structure without browscap.
     */
    public function testToArrayStructureWithoutBrowscap(): void
    {
        $ua = 'TestAgent/1.0';
        $ci = new ConnectionInformation($this->makeCache(), $this->makeLogger(), $ua, false);
        $arr = $ci->toArray();
        $this->assertArrayHasKey('whichbrowser', $arr);
        $this->assertArrayHasKey('combined', $arr);
        $this->assertSame($ua, $ci->getUserAgent());
        $this->assertIsArray($arr['whichbrowser']);
        $this->assertIsArray($arr['combined']);
    }

    /**
     * Test getters have safe defaults.
     */
    public function testGettersHaveSafeDefaults(): void
    {
        $ci = new ConnectionInformation($this->makeCache(), $this->makeLogger(), 'UA/2.0', false);
        $this->assertIsString($ci->getBrowserName());
        $this->assertTrue(is_string($ci->getPlatform()));
        $this->assertTrue(is_bool($ci->isBot()));
        $this->assertTrue(is_bool($ci->isMobile()));
        $this->assertTrue(is_bool($ci->isTablet()));
        $this->assertTrue(is_bool($ci->isDesktop()));
    }

    /**
     * Test version comparison handles null version.
     */
    public function testVersionComparisonHandlesNullVersion(): void
    {
        $ci = new ConnectionInformation($this->makeCache(), $this->makeLogger(), 'UA/3.0', false);
        // When version cannot be determined, isBrowserVersion should be false
        $this->assertFalse($ci->isBrowserVersion('100'));
        $this->assertFalse($ci->isBrowserVersionAtLeast('100'));
    }

    /**
     * Test supports heuristics.
     */
    public function testSupportsHeuristics(): void
    {
        $ci = new ConnectionInformation($this->makeCache(), $this->makeLogger(), 'UA/4.0', false);
        // With no browscap data, JS and cookies fall back to heuristics
        $this->assertTrue(is_bool($ci->supportsJavascript()));
        $this->assertTrue(is_bool($ci->supportsCookies()));
        $this->assertTrue($ci->supportsCssLevel(1));
        $this->assertTrue(is_bool($ci->supportsCssLevel(3)));
    }

    /**
     * Test caching by user agent.
     */
    public function testCachingByUserAgent(): void
    {
        $cache = $this->makeCache();
        $logger = $this->makeLogger();
        $ua = 'CacheTest/1.0';
        $ci1 = new ConnectionInformation($cache, $logger, $ua, false);
        $first = $ci1->toArray();
        $ci2 = new ConnectionInformation($cache, $logger, $ua, false);
        $second = $ci2->toArray();
        $this->assertEquals($first, $second, 'Same UA should hit static cache and yield same parse result');
    }

    public function testHandlesEmptyCurlHealthcheckAndBotUserAgentsWithoutNullVersionError(): void
    {
        $cache = $this->makeCache();
        $logger = $this->makeLogger();

        $cases = [
            '',
            'curl/8.5.0',
            'kube-probe/1.29',
            'AtomSdk/2.0',
            'Googlebot/2.1 (+http://www.google.com/bot.html)',
        ];

        foreach ($cases as $ua) {
            $ci = new ConnectionInformation($cache, $logger, $ua, false);
            $arr = $ci->toArray();

            $this->assertSame($ua, $ci->getUserAgent());
            $this->assertArrayHasKey('whichbrowser', $arr);
            $this->assertArrayHasKey('combined', $arr);
            $this->assertIsString($ci->getBrowserName());
            $this->assertIsString($ci->getPlatform());
            $this->assertFalse($ci->isBrowserVersion('999.0'));
        }

        $emptyCi = new ConnectionInformation($cache, $logger, '', false);
        $this->assertNull($emptyCi->getBrowserVersion());
        $this->assertSame('Unknown', $emptyCi->getBrowserName());
        $this->assertSame('Unknown', $emptyCi->getPlatform());

        $botCi = new ConnectionInformation($cache, $logger, 'Googlebot/2.1 (+http://www.google.com/bot.html)', false);
        $this->assertTrue($botCi->isBot());
    }
}
