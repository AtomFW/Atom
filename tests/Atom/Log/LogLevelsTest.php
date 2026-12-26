<?php

declare(strict_types=1);

namespace Tests\Atom\Log;

use Atom\Log\GlobalErrorEvent;
use Atom\Log\LogTraceEvent;
use Atom\Log\T4LOG;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Own levels of T4LOG: every message keeps the level it was written with, on every system.
 */
final class LogLevelsTest extends TestCase
{
    private string $directory;
    private T4LOG $log;

    /** @var list<LogTraceEvent> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->directory = \dirname(__DIR__, 3) . '/runtime/temp/levels_' . \bin2hex(\random_bytes(4));
        $this->log = new T4LOG(['logRootDir' => $this->directory . '/', 'agentLog' => ['on' => true]]);
        $this->log->onLogTrace('test', function (LogTraceEvent $event): void {
            $this->events[] = $event;
        });
    }

    protected function tearDown(): void
    {
        foreach (['/agent', '/dev', ''] as $part) {
            \array_map(\unlink(...), \glob($this->directory . $part . '/*.*') ?: []);
            if (\is_dir($this->directory . $part)) {
                \rmdir($this->directory . $part);
            }
        }
    }

    /**
     * @return iterable<string, array{int|string, string, int}>
     */
    public static function levels(): iterable
    {
        foreach (T4LOG::LEVEL_NAMES as $number => $name) {
            yield 'number ' . $number => [$number, $name, $number];
            yield 'name ' . $name => [$name, $name, $number];
            yield 'lower case ' . $name => [\strtolower($name), $name, $number];
        }
        yield 'PSR-3 emergency' => ['emergency', 'EMERG', T4LOG::PRIORITY_EMERG];
        yield 'PSR-3 critical' => ['critical', 'CRIT', T4LOG::PRIORITY_CRIT];
        yield 'PSR-3 error' => ['error', 'ERR', T4LOG::PRIORITY_ERR];
        yield 'number as text' => ['4', 'WARNING', T4LOG::PRIORITY_WARNING];
    }

    #[DataProvider('levels')]
    public function testLevelIsTheSameInEveryPlace(int|string $level, string $name, int $number): void
    {
        $this->log->log($level, 'wiadomość');

        $path = $name === 'DEV' ? $this->log->getCurrentDevLogPath() : $this->log->getCurrentLogPath();
        self::assertStringContainsString(" [{$name}] ", $this->lastLine($path));
        $agent = \json_decode($this->lastLine($this->log->getCurrentAgentLogPath()), true);
        self::assertSame([$name, $number], [$agent['level'], $agent['priority']]);
        self::assertSame([$name, $number], [$this->events[0]->level, $this->events[0]->priority]);
        self::assertSame(\in_array($name, ['ERR', 'CRIT', 'ALERT', 'EMERG'], true), $this->events[0]->isError());
    }

    public function testMoreSeriousLevelHasAHigherNumber(): void
    {
        self::assertSame(
            ['DEV', 'DEBUG', 'INFO', 'NOTICE', 'WARNING', 'ERR', 'CRIT', 'ALERT', 'EMERG'],
            \array_values(T4LOG::LEVEL_NAMES),
        );
        $numbers = \array_keys(T4LOG::LEVEL_NAMES);
        $sorted = $numbers;
        \sort($sorted);
        self::assertSame($sorted, $numbers);
        self::assertSame(\range(0, 8), $numbers);
    }

    #[DataProvider('ownLevels')]
    public function testLogLevelSkipsLessSeriousEntries(string $minimum): void
    {
        $log = new T4LOG(['logRootDir' => $this->directory . '/', 'level' => \strtolower($minimum), 'agentLog' => ['on' => true]]);
        foreach (T4LOG::LEVEL_NAMES as $number => $name) {
            $log->log($name, 'wpis próbny ' . $number);
        }
        unset($log);

        $expected = \array_slice(\array_values(T4LOG::LEVEL_NAMES), (int) \array_search($minimum, \array_values(T4LOG::LEVEL_NAMES), true));
        $agentPath = $this->log->getCurrentAgentLogPath();
        if ($minimum === 'DEV') {
            self::assertStringContainsString('wpis próbny 0', $this->lastLine($this->log->getCurrentDevLogPath()));
            \file_put_contents($agentPath, \str_replace('"level":"DEV"', '"level":"-"', (string) \file_get_contents($agentPath)));
            $expected = \array_slice($expected, 1);
        }
        foreach ([$this->log->getCurrentLogPath() => '/ \[([A-Z]+)\] .*wpis próbny/', $agentPath => '/"level":"([A-Z]+)".*wpis próbny/'] as $path => $pattern) {
            \preg_match_all($pattern, (string) \file_get_contents($path), $found);
            self::assertSame($expected, $found[1]);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ownLevels(): iterable
    {
        foreach (T4LOG::LEVEL_NAMES as $name) {
            yield $name => [$name];
        }
    }

    public function testSkippedEntryStillReachesListeners(): void
    {
        $log = new T4LOG(['logRootDir' => $this->directory . '/', 'level' => 'error']);
        $events = [];
        $log->onLogTrace('test', static function (LogTraceEvent $event) use (&$events): void {
            $events[] = $event->level;
        });
        $log->info('tylko dla narzędzi');

        self::assertSame(['INFO'], $events);
        self::assertStringNotContainsString('tylko dla narzędzi', (string) \file_get_contents($log->getCurrentLogPath()));
    }

    public function testStartAndStopEntriesObeyTheLevel(): void
    {
        $directory = $this->directory . '/warning/';
        $log = new T4LOG(['logRootDir' => $directory, 'level' => 'warning', 'autoLogStartStopConnection' => true]);
        $log->notice('pominięty');
        unset($log);

        self::assertDirectoryDoesNotExist($directory);
    }

    #[DataProvider('settingsWithoutALevel')]
    public function testWithoutAKnownLevelEverythingIsWritten(mixed $setting, bool $isWarned): void
    {
        $log = new T4LOG(['logRootDir' => $this->directory . '/', 'level' => $setting]);
        $log->dev('najniższy');

        $content = (string) \file_get_contents($log->getCurrentLogPath());
        self::assertStringContainsString('najniższy', $this->lastLine($log->getCurrentDevLogPath()));
        self::assertSame($isWarned, \str_contains($content, 'LOG_LEVEL has an unknown value'));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function settingsWithoutALevel(): iterable
    {
        yield 'empty' => ['', false];
        yield 'null' => [null, false];
        yield 'misspelt' => ['warnning', true];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unknownLevels(): iterable
    {
        yield 'number' => [99];
        yield 'negative number' => [-1];
        yield 'word' => ['bardzo ważne'];
        yield 'nothing' => [null];
        yield 'array' => [['error']];
    }

    #[DataProvider('unknownLevels')]
    public function testUnknownLevelIsNotLostAndIsNotAnError(mixed $level): void
    {
        $this->log->log($level, 'wiadomość o nieznanym poziomie');

        $line = $this->lastLine($this->log->getCurrentLogPath());
        self::assertStringContainsString(' [NOTICE] ', $line);
        self::assertStringContainsString('wiadomość o nieznanym poziomie', $line);
        self::assertFalse($this->events[0]->isError());
        self::assertArrayHasKey('unknown_level', $this->events[0]->context);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function phpSeverities(): iterable
    {
        yield 'E_ERROR' => [\E_ERROR, T4LOG::PRIORITY_CRIT];
        yield 'E_USER_ERROR' => [\E_USER_ERROR, T4LOG::PRIORITY_ERR];
        yield 'E_WARNING' => [\E_WARNING, T4LOG::PRIORITY_WARNING];
        yield 'E_PARSE, the number 4' => [\E_PARSE, T4LOG::PRIORITY_CRIT];
        yield 'E_CORE_WARNING' => [\E_CORE_WARNING, T4LOG::PRIORITY_WARNING];
        yield 'E_COMPILE_WARNING' => [\E_COMPILE_WARNING, T4LOG::PRIORITY_WARNING];
        yield 'E_NOTICE' => [\E_NOTICE, T4LOG::PRIORITY_NOTICE];
        yield 'E_DEPRECATED' => [\E_DEPRECATED, T4LOG::PRIORITY_NOTICE];
        yield 'severity unknown to Atom' => [1 << 20, T4LOG::PRIORITY_WARNING];
    }

    #[DataProvider('phpSeverities')]
    public function testSeverityOfPhpGetsAnOwnLevel(int $severity, int $priority): void
    {
        self::assertSame($priority, T4LOG::mapPhpSeverityToPriority($severity));
        self::assertSame($priority >= T4LOG::PRIORITY_ERR, new LogTraceEvent($priority, '', '', '')->isError());
    }

    public function testCompilerWarningIsNotAFatalStop(): void
    {
        self::assertNull($this->log->captureFatalShutdown(['type' => \E_COMPILE_WARNING, 'message' => 'x', 'file' => 'a.php', 'line' => 1]));
        self::assertNotNull($this->log->captureFatalShutdown(['type' => \E_ERROR, 'message' => 'x', 'file' => 'a.php', 'line' => 1]));
    }

    public function testCapturedExceptionNamesItsLevel(): void
    {
        $refused = $this->log->captureThrowable(new RuntimeException('brak strony'), priority: T4LOG::PRIORITY_NOTICE);
        $failed = $this->log->captureThrowable(new RuntimeException('awaria'));
        $wrongLevel = $this->log->captureThrowable(new RuntimeException('awaria'), priority: 99);

        self::assertSame(['NOTICE', 'ERR', 'ERR'], \array_map(
            static fn(GlobalErrorEvent $event): string => $event->toArray()['level'],
            [$refused, $failed, $wrongLevel],
        ));
        self::assertSame([false, true, true], \array_map(static fn(LogTraceEvent $event): bool => $event->isError(), $this->events));
    }

    public function testEntryNamesThePlaceThatWroteIt(): void
    {
        $this->log->setLogScheme('{{file}}::{{line}} {{class}}::{{function}} {{message}}');

        $this->log->warning('metoda poziomu');
        $line = __LINE__ - 1;
        $expected = __FILE__ . '::' . $line . ' ' . self::class . '::' . __FUNCTION__ . ' metoda poziomu';
        self::assertStringStartsWith($expected, $this->lastLine($this->log->getCurrentLogPath()));

        $this->log->logT(T4LOG::PRIORITY_INFO, 'numer poziomu');
        self::assertStringStartsWith(__FILE__ . '::' . (__LINE__ - 1), $this->lastLine($this->log->getCurrentLogPath()));
    }

    public function testEntryWithoutALevelIsNotAnAlarm(): void
    {
        self::assertSame(T4LOG::PRIORITY_NOTICE, T4LOG::PRIORITY_DEFAULT);
    }

    private function lastLine(string $path): string
    {
        $lines = \file($path, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [''];

        return $lines[\array_key_last($lines)];
    }
}
