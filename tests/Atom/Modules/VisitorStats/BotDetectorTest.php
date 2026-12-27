<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\VisitorStats;

use Atom\Log\T4LOG;
use Atom\Modules\VisitorStats\BotDetector;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;

/**
 * Tests for BotDetector class.
 */
final class BotDetectorTest extends TestCase
{
    private T4LOG $logger;
    private string $tempDir;
    private string $testUserAgent = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    protected function setUp(): void
    {
        $this->tempDir = \dirname(__DIR__, 3) . '/runtime/temp/bot_detector_test_' . \uniqid();
        if (!\is_dir($this->tempDir)) {
            \mkdir($this->tempDir, 0777, true);
        }

        $this->logger = new T4LOG([
            'logRootDir' => $this->tempDir . '/',
            'agentLog' => ['on' => true, 'salt' => 'test-bot-detector-salt'],
        ]);

        // Reset static loader cache between tests for deterministic assertions
        $resetDetector = new BotDetector($this->logger, '', false, null);
        $resetDetector->refreshLoads(null, true);
    }

    protected function tearDown(): void
    {
        $resetDetector = new BotDetector($this->logger, '', false, null);
        $resetDetector->refreshLoads(null, true);

        T4LOG::$LOG_ROOT_DIR = \dirname(__DIR__, 3) . '/runtime/log/';
        T4LOG::$LOG_ROOT_DEV_DIR = 'dev/';

        if (\is_dir($this->tempDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $p = $file->getPathname();
                $file->isDir() ? \rmdir($p) : \unlink($p);
            }
            \rmdir($this->tempDir);
        }
    }

    public function test_constructor_initializes_correctly(): void
    {
        $detector = new BotDetector($this->logger, $this->testUserAgent, true, null);

        self::assertSame($this->testUserAgent, $detector->getUserAgent());
        self::assertTrue($detector->isBot());
        self::assertTrue(BotDetector::isCrawlerDetectAvailable());
    }

    public function test_default_is_bot_file_resolves_relative_to_atom_core_regardless_of_cwd(): void
    {
        $originalCwd = \getcwd();
        \chdir(\dirname(\PHP_BINARY));
        try {
            $detector = new BotDetector($this->logger, $this->testUserAgent, false);
        } finally {
            if (\is_string($originalCwd) && $originalCwd !== '') {
                \chdir($originalCwd);
            }
        }

        self::assertTrue(BotDetector::isIsBotFileLoaded());
        self::assertNotNull(BotDetector::getIsBotFilePath());
        self::assertFileExists((string) BotDetector::getIsBotFilePath());
        self::assertSame('is_bot_file', $detector->preferredDetector());
        self::assertTrue($detector->isBot());
    }

    public function test_missing_custom_is_bot_file_does_not_throw_and_caches_negative_lookup_without_warning_spam(): void
    {
        $missingPath = $this->tempDir . '/does_not_exist_custom_is_bot.php';

        $first = new BotDetector($this->logger, 'curl/8.0', false, $missingPath);
        $second = new BotDetector($this->logger, 'curl/8.0', false, $missingPath);
        $third = new BotDetector($this->logger, 'Mozilla/5.0', false, $missingPath);

        self::assertFalse(BotDetector::isIsBotFileLoaded());
        self::assertTrue($first->isBot());
        self::assertTrue($second->isBot());
        self::assertTrue($third->isHuman());

        $agentFiles = \glob($this->tempDir . '/agent/*_agent.jsonl') ?: [];
        $warningCount = 0;
        foreach ($agentFiles as $agentFile) {
            $lines = \file($agentFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                if (\str_contains($line, 'is_bot file not found or not readable')) {
                    $warningCount++;
                }
            }
        }

        self::assertSame(1, $warningCount, 'Expected missing custom is_bot.php warning to be logged only once.');
    }

    public function test_constructor_with_heuristic_bot_when_is_bot_file_disabled(): void
    {
        $detector = new BotDetector($this->logger, 'curl/7.0', false, null);

        self::assertFalse(BotDetector::isIsBotFileLoaded());
        self::assertSame('heuristic', $detector->preferredDetector());
        self::assertTrue($detector->isBot());
    }

    public function test_heuristic_detection(): void
    {
        $detector = new BotDetector($this->logger, $this->testUserAgent, false, null);
        $method = new ReflectionMethod(BotDetector::class, 'heuristicIsBot');

        self::assertTrue($method->invoke($detector, 'Googlebot'));
        self::assertTrue($method->invoke($detector, 'crawler'));
        self::assertFalse($method->invoke($detector, 'Mozilla/5.0'));
    }

    public function test_user_agent_methods(): void
    {
        $detector = new BotDetector($this->logger, 'Test UA', false, null);

        self::assertSame('Test UA', $detector->getUserAgent());

        $detector->setUserAgent('New UA');
        self::assertSame('New UA', $detector->getUserAgent());
    }

    public function test_debug_state(): void
    {
        $detector = new BotDetector($this->logger, $this->testUserAgent, true);
        $debug = $detector->debugState();

        self::assertArrayHasKey('ua', $debug);
        self::assertSame($this->testUserAgent, $debug['ua']);
        self::assertTrue($debug['is_bot_file_loaded']);
        self::assertTrue($debug['crawler_detect_available']);
    }

    public function test_human_detection(): void
    {
        $detector = new BotDetector($this->logger, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', false);
        self::assertTrue($detector->isHuman());

        $bot = new BotDetector($this->logger, 'Googlebot/2.1', false);
        self::assertFalse($bot->isHuman());
    }

    public function test_detect_bot_name_with_heuristic(): void
    {
        $detector = new BotDetector($this->logger, 'curl/7.0', false, null);
        self::assertSame('curl', $detector->detectBotName());
    }

    public function test_detect_bot_name_with_known_bot(): void
    {
        $detector = new BotDetector($this->logger, 'Googlebot/2.1', false, null);
        self::assertSame('Googlebot', $detector->detectBotName());
    }

    public function test_detect_bot_name_with_known_bot_case_insensitive(): void
    {
        $detector = new BotDetector($this->logger, 'facebookexternalhit/1.0', false, null);
        self::assertSame('FacebookExternalHit', $detector->detectBotName());
    }

    public function test_is_bot_with_empty_or_null_ua_even_when_is_bot_file_loaded(): void
    {
        $emptyDetector = new BotDetector($this->logger, '');
        self::assertTrue(BotDetector::isIsBotFileLoaded());
        self::assertFalse($emptyDetector->isBot());

        $nullDetector = new BotDetector($this->logger, null);
        self::assertFalse($nullDetector->isBot());
    }

    public function test_refresh_loads(): void
    {
        $detector = new BotDetector($this->logger);
        self::assertTrue(BotDetector::isIsBotFileLoaded());

        $detector->refreshLoads(null, true);
        self::assertFalse(BotDetector::isIsBotFileLoaded());

        $detector->refreshLoads(BotDetector::DEFAULT_IS_BOT_FILE, false);
        self::assertTrue(BotDetector::isIsBotFileLoaded());
    }
}
