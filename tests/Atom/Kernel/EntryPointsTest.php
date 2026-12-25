<?php

declare(strict_types=1);

namespace Tests\Atom\Kernel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The terminal and the cron script must not work when a web server runs them by mistake.
 */
final class EntryPointsTest extends TestCase
{
    #[DataProvider('scripts')]
    public function testScriptAnswersWithNotFoundToABrowser(string $script): void
    {
        $cgi = \dirname(\PHP_BINARY) . '/php-cgi' . (\PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        if (!\is_file($cgi)) {
            self::markTestSkipped('php-cgi is needed to run a script the way a web server does.');
        }

        $file = \dirname(__DIR__, 3) . '/' . $script;
        $process = \proc_open([$cgi, '-n'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, env_vars: [
            'SYSTEMROOT' => (string) \getenv('SYSTEMROOT'),
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => 'GET',
            'REMOTE_ADDR' => '192.0.2.1',
            'SCRIPT_FILENAME' => $file,
            'QUERY_STRING' => $script . '+about',
        ]);
        self::assertIsResource($process);
        \fclose($pipes[0]);
        $answer = (string) \stream_get_contents($pipes[1]);
        \array_map(\fclose(...), [$pipes[1], $pipes[2]]);
        \proc_close($process);

        [$headers, $body] = [...\explode("\r\n\r\n", $answer, 2), ''];
        self::assertStringContainsString('Status: 404', $headers, $answer);
        self::assertSame('', $body);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function scripts(): iterable
    {
        yield 'terminal' => ['atom.php'];
        yield 'cron' => ['cron.php'];
    }
}
