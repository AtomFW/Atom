<?php

declare(strict_types=1);

namespace Tests\Atom\Log;

use Atom\Log\Contract\LogTraceObserverInterface;
use Atom\Log\GlobalErrorEvent;
use Atom\Log\LogTraceEvent;
use Atom\Log\T4LOG;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use WeakReference;

final class T4LogGlobalErrorAndTraceTest extends TestCase
{
    private string $logDir;

    protected function setUp(): void
    {
        $this->logDir = \dirname(__DIR__, 3) . '/runtime/temp/t4log_global_err_' . \uniqid() . '/';
        if (!\is_dir($this->logDir)) {
            \mkdir($this->logDir, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        if (\is_dir($this->logDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->logDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $p = $file->getPathname();
                $file->isDir() ? \rmdir($p) : \unlink($p);
            }
            \rmdir($this->logDir);
        }
    }

    public function testCapturesThrowablePhpErrorAndFatalShutdownAndWritesRedactedLog(): void
    {
        $logger = new T4LOG(['logRootDir' => $this->logDir, 'maxTraceFrames' => 5]);

        /** @var list<GlobalErrorEvent> $capturedErrors */
        $capturedErrors = [];
        $logger->onGlobalError('test_collector', static function (GlobalErrorEvent $ev) use (&$capturedErrors): void {
            $capturedErrors[] = $ev;
        });

        $exEvent = $logger->captureThrowable(
            new RuntimeException('Database connection timed out', 503),
            'http_kernel',
            ['api_key' => 'super-secret-key', 'endpoint' => '/api/orders'],
        );

        self::assertSame(GlobalErrorEvent::KIND_EXCEPTION, $exEvent->kind);
        self::assertSame(RuntimeException::class, $exEvent->exceptionClass);
        self::assertSame('[REDACTED]', $exEvent->context['api_key']);
        self::assertSame('/api/orders', $exEvent->context['endpoint']);
        self::assertLessThanOrEqual(5, \count($exEvent->frames));

        $phpErrEvent = $logger->capturePhpError(
            \E_USER_WARNING,
            'Slow upstream gateway response',
            '/app/Gateway.php',
            42,
            respectErrorReporting: false,
        );
        self::assertNotNull($phpErrEvent);
        self::assertSame(GlobalErrorEvent::KIND_PHP_ERROR, $phpErrEvent->kind);
        self::assertSame('E_USER_WARNING', $phpErrEvent->exceptionClass);

        $fatalPayload = [
            'type' => \E_ERROR,
            'message' => 'Allowed memory size exhausted',
            'file' => '/app/HeavyWorker.php',
            'line' => 99,
        ];
        $fatal1 = $logger->captureFatalShutdown($fatalPayload);
        $fatal2 = $logger->captureFatalShutdown($fatalPayload);

        self::assertNotNull($fatal1);
        self::assertNull($fatal2, 'Duplicate fatal shutdown signature must be deduplicated');
        self::assertSame(GlobalErrorEvent::KIND_FATAL_SHUTDOWN, $fatal1->kind);
        self::assertCount(3, $capturedErrors);

        $entries = \scandir($this->logDir) ?: [];
        $logFiles = \array_values(\array_filter(
            $entries,
            static fn(string $f): bool => \str_ends_with($f, '.log'),
        ));
        self::assertNotEmpty($logFiles);
        $contents = (string) \file_get_contents($this->logDir . $logFiles[0]);
        self::assertStringContainsString('Database connection timed out', $contents);
        self::assertStringContainsString('Slow upstream gateway response', $contents);
        self::assertStringContainsString('Allowed memory size exhausted', $contents);
        self::assertStringNotContainsString('super-secret-key', $contents);
    }

    public function testWeakMapObserverAutoGarbageCollectsWithoutMemoryLeakAndGuardsRecursion(): void
    {
        $logger = new T4LOG(['logRootDir' => $this->logDir, 'maxTraceListeners' => 3]);

        $received = 0;
        $tool = new class ($logger, $received) implements LogTraceObserverInterface {
            private T4LOG $log;
            /** @var int */
            public int $count;

            public function __construct(T4LOG $log, int &$count)
            {
                $this->log = $log;
                $this->count = &$count;
            }

            #[\Override]
            public function onLogTrace(LogTraceEvent $event): void
            {
                $this->count++;
                // Trigger nested log call inside listener — re-entrancy guard must block infinite recursion!
                $this->log->info('Nested log inside observer');
            }

            #[\Override]
            public function onGlobalError(GlobalErrorEvent $event): void
            {
                $this->count += 10;
            }
        };

        $weakToolRef = WeakReference::create($tool);
        $logger->attachTraceObserver($tool, $tool);
        self::assertSame(1, $logger->activeListenerCounts()['weakObservers']);

        $logger->warning('Disk usage above 80%');
        self::assertSame(1, $received);

        $logger->captureThrowable(new RuntimeException('Boom'), 'worker');
        self::assertSame(12, $received);

        // Drop strong reference to `$tool` -> WeakMap observer must be reclaimed by GC automatically!
        unset($tool);
        \gc_collect_cycles();

        self::assertNull($weakToolRef->get());
        self::assertSame(0, $logger->activeListenerCounts()['weakObservers']);

        // Bounded named listener slots never exceed maxTraceListeners (3)
        for ($i = 1; $i <= 10; $i++) {
            $logger->onLogTrace('slot_' . $i, static function (LogTraceEvent $e): void {});
        }
        self::assertSame(3, $logger->activeListenerCounts()['traceListeners']);
    }

    public function testGlobalErrorHandlerRegistrationDoesNotLeakLoggerInstance(): void
    {
        $logger = new T4LOG(['logRootDir' => $this->logDir]);
        $logger->registerGlobalErrorHandler(captureExceptions: true, capturePhpErrors: true, captureFatalShutdown: true);
        self::assertTrue($logger->isGlobalErrorHandlerRegistered());

        $weakRef = WeakReference::create($logger);
        $logger->unregisterGlobalErrorHandler();
        self::assertFalse($logger->isGlobalErrorHandlerRegistered());

        unset($logger);
        \gc_collect_cycles();

        self::assertNull($weakRef->get());
    }
}
