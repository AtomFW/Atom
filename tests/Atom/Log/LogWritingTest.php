<?php

declare(strict_types=1);

namespace Tests\Atom\Log;

use Atom\Log\LogFile;
use Atom\Log\LogSecretMask;
use Atom\Log\RepeatedEntries;
use Atom\Log\T4LOG;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * How entries reach the files: open file, size and number limits, hidden secrets, repetitions and the request number.
 */
final class LogWritingTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = \dirname(__DIR__, 3) . '/runtime/temp/writing_' . \bin2hex(\random_bytes(4));
        \mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        \gc_collect_cycles();
        foreach (['/dev', '/agent', ''] as $part) {
            foreach (\glob($this->directory . $part . '/{,.}[!.]*', \GLOB_BRACE) ?: [] as $path) {
                if (\is_file($path)) {
                    \unlink($path);
                }
            }
            if (\is_dir($this->directory . $part)) {
                \rmdir($this->directory . $part);
            }
        }
    }

    public function testFullFileIsContinuedInTheNextOne(): void
    {
        $path = $this->directory . '/26_12_2026_8.6.0.log';
        $file = new LogFile($path, maxBytes: 100);
        for ($i = 1; $i <= 5; $i++) {
            self::assertTrue($file->append(\str_repeat((string) $i, 59) . "\n"));
        }
        $file->close();
        $next = new LogFile($path, maxBytes: 100);
        $next->append("koniec\n");
        $next->close();

        self::assertSame(120, \filesize($path));
        self::assertSame(120, \filesize($this->directory . '/26_12_2026_8.6.0.2.log'));
        self::assertStringEndsWith("5\nkoniec\n", (string) \file_get_contents($this->directory . '/26_12_2026_8.6.0.3.log'));
        self::assertSame($this->directory . '/26_12_2026_8.6.0.3.log', $next->path());
    }

    public function testOnlyTheNewestLogsStay(): void
    {
        for ($day = 1; $day <= 9; $day++) {
            $path = $this->directory . "/0{$day}_12_2026_8.6.0.log";
            \file_put_contents($path, 'x');
            \touch($path, \time() - 86400 * (20 - $day));
        }
        $others = ['env_changes.log', '01_01_2020_agent.jsonl', 'notatki.txt'];
        foreach ($others as $name) {
            \file_put_contents($this->directory . '/' . $name, 'x');
            \touch($this->directory . '/' . $name, 1);
        }

        $file = new LogFile($this->directory . '/26_12_2026_8.6.0.log', maxFiles: 3);
        $file->append("nowy\n");
        $file->close();

        self::assertSame(
            ['08_12_2026_8.6.0.log', '09_12_2026_8.6.0.log', '26_12_2026_8.6.0.log'],
            \array_map(\basename(...), \glob($this->directory . '/[0-9]*.log') ?: []),
        );
        foreach ($others as $name) {
            self::assertFileExists($this->directory . '/' . $name);
        }
    }

    public function testWithoutALimitNothingIsRemoved(): void
    {
        \file_put_contents($this->directory . '/01_01_2020.log', 'x');
        $file = new LogFile($this->directory . '/26_12_2026_8.6.0.log');
        $file->append("nowy\n");
        $file->close();

        self::assertFileExists($this->directory . '/01_01_2020.log');
    }

    public function testFileMayStayOpenBetweenEntries(): void
    {
        $log = new T4LOG(['logRootDir' => $this->directory . '/']);
        $log->keepFilesOpen(true);
        $log->info('jeden');
        $log->info('dwa');
        self::assertMatchesRegularExpression('/jeden.*\R.*dwa/', $this->content($log));

        $log->keepFilesOpen(false);
        $log->info('trzy');
        self::assertStringContainsString('trzy', $this->content($log));
    }

    public function testFileRemovedByTheAdministratorComesBack(): void
    {
        $path = $this->directory . '/26_12_2026_8.6.0.log';
        $file = new LogFile($path);
        $file->append("pierwszy\n");
        \unlink($path);

        self::assertTrue($file->append("drugi\n"));
        $file->close();
        self::assertSame("drugi\n", \file_get_contents($path));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function secrets(): iterable
    {
        yield 'password' => ['logowanie password=tajne123 użytkownik=ewa', 'logowanie password=[REDACTED] użytkownik=ewa'];
        yield 'Polish name' => ['haslo=tajne123 i hasło: inne456', 'haslo=[REDACTED] i hasło: [REDACTED]'];
        yield 'JSON' => ['{"token": "ab\"c123", "id": 7}', '{"token": [REDACTED], "id": 7}'];
        yield 'address' => ['GET /x?api_key=abc123&strona=2', 'GET /x?api_key=[REDACTED]&strona=2'];
        yield 'user info' => ['redis://ewa:tajne123@10.0.0.1:6379/0', 'redis://ewa:[REDACTED]@10.0.0.1:6379/0'];
        yield 'header' => ['Authorization: Bearer abc.def-123456789012', 'Authorization: Bearer [REDACTED]'];
        yield 'bearer' => ['wysłano Bearer abcdef1234567890abcd', 'wysłano Bearer [REDACTED]'];
        yield 'cookie' => ['Cookie: ATOM=abc123; x=1', 'Cookie: [REDACTED]'];
        yield 'setting' => ['DB_PASSWORD=tajne123', 'DB_PASSWORD=[REDACTED]'];
        yield 'already hidden' => ['password=[REDACTED] token: [REDACTED]', 'password=[REDACTED] token: [REDACTED]'];
        yield 'ordinary text' => ['Undefined array key "token" in a.php:12', 'Undefined array key "token" in a.php:12'];
        yield 'syntax error' => ['syntax error, unexpected token ";"', 'syntax error, unexpected token ";"'];
        yield 'number of tokens' => ['max_tokens=200', 'max_tokens=200'];
        yield 'invalid UTF-8' => ["\xFF password=tajne123", "\xFF password=[REDACTED]"];
    }

    #[DataProvider('secrets')]
    public function testSecretInTheMessageIsHidden(string $message, string $expected): void
    {
        self::assertSame($expected, LogSecretMask::clean($message));
        self::assertSame($expected, LogSecretMask::clean(LogSecretMask::clean($message)));
    }

    public function testNoFileGetsASecret(): void
    {
        $log = new T4LOG(['logRootDir' => $this->directory . '/', 'agentLog' => ['on' => true]]);
        $log->error('password=tajne123', ['opis' => 'token=tajne123', 'wyjatek' => new RuntimeException('secret: tajne123')]);
        $log->dev('haslo=tajne123');
        $event = $log->captureThrowable(new RuntimeException('hasło=tajne123'), context: ['adres' => 'https://a:tajne123@b.pl/']);

        $files = [$log->getCurrentLogPath(), $log->getCurrentDevLogPath(), $log->getCurrentAgentLogPath()];
        foreach ($files as $path) {
            self::assertStringNotContainsString('tajne123', (string) \file_get_contents($path));
        }
        self::assertStringNotContainsString('tajne123', (string) \json_encode($event->toArray()));
    }

    public function testLongTextIsCheckedQuickly(): void
    {
        $started = \hrtime(true);
        foreach (['a-', 'password', '"token":"', 'x=', 'cookie:'] as $part) {
            LogSecretMask::clean(\str_repeat($part, 20_000));
        }

        self::assertLessThan(2.0, (\hrtime(true) - $started) / 1e9);
    }

    public function testNameInsideTheMessageIsNotFilledIn(): void
    {
        $log = new T4LOG(['logRootDir' => $this->directory . '/']);
        $log->info('od gościa: {{server}} {{php_version}}');

        self::assertStringContainsString('{{server}} {{php_version}}', $this->content($log));
    }

    public function testRepeatedErrorIsWrittenOnceWithItsNumber(): void
    {
        $repeats = new RepeatedEntries($this->directory . '/.repeats.json', 60);

        self::assertSame(['isNew' => true, 'finished' => []], $repeats->register('a', 5, 'awaria', 1000));
        for ($i = 1; $i <= 3; $i++) {
            self::assertFalse($repeats->register('a', 5, 'awaria', 1000 + $i)['isNew']);
        }
        self::assertTrue($repeats->register('b', 4, 'inna', 1010)['isNew']);

        $later = $repeats->register('a', 5, 'awaria', 1060);
        self::assertTrue($later['isNew']);
        self::assertCount(1, $later['finished']);
        self::assertSame(5, $later['finished'][0]['level']);
        self::assertStringContainsString('Repeated 3 more time(s)', $later['finished'][0]['text']);
    }

    public function testRepetitionsAreReportedByALaterRequest(): void
    {
        $path = $this->directory . '/.repeats.json';
        $repeats = new RepeatedEntries($path, 60);
        self::assertSame([], $repeats->finish());
        $repeats->register('a', 5, 'awaria');
        $repeats->register('a', 5, 'awaria');
        self::assertSame([], $repeats->finish());

        \touch($path, \time() + 60);
        self::assertCount(1, $repeats->finish(\time() + 120));
        self::assertSame([], $repeats->finish(\time() + 240), 'reported only once');
    }

    public function testDamagedStateDoesNotStopTheLog(): void
    {
        \file_put_contents($this->directory . '/.repeats.json', '{"a": uszkodzone');

        self::assertTrue(new RepeatedEntries($this->directory . '/.repeats.json', 60)->register('a', 5, 'x')['isNew']);
    }

    public function testLongTextIsCutToValidText(): void
    {
        $entries = new RepeatedEntries($this->directory . '/cut.json', 1);
        $entries->register('a', 6, \str_repeat('ż', 400), 100);
        $entries->register('a', 6, \str_repeat('ż', 400), 100);
        $entries->register('b', 6, 'a' . \str_repeat('ż', 400), 100);
        $entries->register('b', 6, 'a' . \str_repeat('ż', 400), 100);

        $texts = \array_column($entries->register('c', 6, 'c', 200)['finished'], 'text');
        self::assertCount(2, $texts);
        foreach ($texts as $text) {
            self::assertSame(1, \preg_match('/ż{149}/u', $text));
        }
    }

    public function testLoggerCountsOnlyRepeatedWarningsAndErrors(): void
    {
        $log = new T4LOG(['logRootDir' => $this->directory . '/', 'repeatSeconds' => 60]);
        for ($i = 0; $i < 3; $i++) {
            $log->error('ten sam błąd');
            $log->notice('ta sama uwaga');
            $log->emergency('ten sam alarm');
            $log->warning('odmowa', ['konto' => $i]);
        }

        $content = $this->content($log);
        self::assertSame(1, \substr_count($content, 'ten sam błąd'));
        self::assertSame(3, \substr_count($content, 'ta sama uwaga'));
        self::assertSame(3, \substr_count($content, 'ten sam alarm'));
        self::assertSame(3, \substr_count($content, 'odmowa'), 'entries with other data are different');
    }

    public function testEntriesOfOneRequestShareItsNumber(): void
    {
        $log = new T4LOG(['logRootDir' => $this->directory . '/', 'agentLog' => ['on' => true]]);
        $current = '';
        $log->useRequestIds(static function () use (&$current): string {
            return $current;
        });
        $own = $log->getRequestId();
        $current = 'zadanie-1';
        $log->info('jeden');
        $log->info('dwa');
        $current = 'zadanie-2';
        $log->info('trzy');

        $content = $this->content($log);
        self::assertSame(2, \substr_count($content, ' zadanie-1 '));
        self::assertSame(1, \substr_count($content, ' zadanie-2 '));
        self::assertStringContainsString($own, $content);
        self::assertStringContainsString('"request":"zadanie-2"', (string) \file_get_contents($log->getCurrentAgentLogPath()));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function outputs(): iterable
    {
        yield 'JSON' => [true];
        yield 'text' => [false];
    }

    #[DataProvider('outputs')]
    public function testStandardOutputHasTheChosenFormat(bool $isJson): void
    {
        $code = 'require $argv[1]; $l = new Atom\Log\T4LOG(["driver" => "stdout", "stdoutJson" => (bool) $argv[2], "level" => "error"]);'
            . '$l->info("nie"); $l->error("password=tajne123", ["a" => 1]);';
        $command = [\PHP_BINARY, '-r', $code, \dirname(__DIR__, 3) . '/vendor/autoload.php', $isJson ? '1' : '0'];
        $process = \proc_open($command, [1 => ['pipe', 'w']], $pipes);
        self::assertNotFalse($process);
        $output = \trim((string) \stream_get_contents($pipes[1]));
        \fclose($pipes[1]);
        \proc_close($process);

        self::assertStringNotContainsString('tajne123', $output);
        self::assertCount(1, \explode("\n", $output));
        if ($isJson) {
            $entry = \json_decode($output, true);
            self::assertSame(['ERR', 5, 'password=[REDACTED]', ['a' => 1]], [$entry['level'], $entry['priority'], $entry['message'], $entry['context']]);
        } else {
            self::assertStringContainsString(' [ERR] ', $output);
        }
    }

    private function content(T4LOG $log): string
    {
        return (string) \file_get_contents($log->getCurrentLogPath());
    }
}
