<?php

declare(strict_types=1);

namespace Tests\Atom\Async;

use Atom\Async\Async;
use Atom\Async\AsyncEventQueue;
use Atom\Async\ResponseExecutionStrategy;
use Atom\Async\RuntimeDetector;
use Atom\Async\RuntimeEngine;
use Atom\Log\GlobalErrorEvent;
use Atom\Log\T4LOG;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Time\Duration;

final class RuntimeDetectorAndQueueTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = \dirname(__DIR__, 3) . '/runtime/temp/runtime_queue_test_' . \uniqid();
        \mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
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

    public function testDetectsFpmFastCgiFinishVsImmediateFastCgiAndSwooleConfig(): void
    {
        // 1. PHP-FPM (`fpm-fcgi`) WITH `fastcgi_finish_request` -> can return response and continue!
        $fpm = RuntimeDetector::detect(
            appConfig: ['stateless' => ['runtimeEngine' => 'fpm']],
            asyncConfig: [],
            sapiOverride: 'fpm-fcgi',
            availableFunctionsOverride: ['fastcgi_finish_request'],
            loadedExtensionsOverride: [],
            inCoroutineOverride: false,
        );
        self::assertSame(RuntimeEngine::FpmFastCgi, $fpm->engine);
        self::assertSame(ResponseExecutionStrategy::ReturnThenContinue, $fpm->strategy);
        self::assertTrue($fpm->isFpmMode());
        self::assertTrue($fpm->isFastCgiMode());
        self::assertFalse($fpm->isFastCgiImmediateOnly());
        self::assertTrue($fpm->canReturnResponseAndContinue());
        self::assertFalse($fpm->mustExecuteImmediately());

        // 2. Plain FastCGI (`cgi-fcgi`) WITHOUT `fastcgi_finish_request` -> must execute immediately!
        $plainCgi = RuntimeDetector::detect(
            appConfig: ['stateless' => ['runtimeEngine' => 'fpm']],
            asyncConfig: [],
            sapiOverride: 'cgi-fcgi',
            availableFunctionsOverride: [],
            loadedExtensionsOverride: [],
            inCoroutineOverride: false,
        );
        self::assertSame(RuntimeEngine::FastCgi, $plainCgi->engine);
        self::assertSame(ResponseExecutionStrategy::ImmediateOnly, $plainCgi->strategy);
        self::assertTrue($plainCgi->isFastCgiMode());
        self::assertTrue($plainCgi->isFastCgiImmediateOnly());
        self::assertTrue($plainCgi->mustExecuteImmediately());
        self::assertFalse($plainCgi->canReturnResponseAndContinue());

        // 3. Config set to `openswoole` (even before extension/coroutine starts) -> automatically marked as OpenSwoole & ReturnThenContinue!
        $openSwooleCfg = RuntimeDetector::detect(
            appConfig: ['stateless' => ['runtimeEngine' => 'openswoole', 'openswoole' => ['on' => true]]],
            asyncConfig: ['default' => 'openswoole'],
            sapiOverride: 'cli',
            availableFunctionsOverride: [],
            loadedExtensionsOverride: [],
            inCoroutineOverride: false,
        );
        self::assertSame(RuntimeEngine::OpenSwoole, $openSwooleCfg->engine);
        self::assertTrue($openSwooleCfg->isSwooleConfigured());
        self::assertTrue($openSwooleCfg->isOpenSwooleConfigured());
        self::assertTrue($openSwooleCfg->isSwooleMode());
        self::assertTrue($openSwooleCfg->isOpenSwooleMode());
        self::assertTrue($openSwooleCfg->canReturnResponseAndContinue());

        // 4. Config set to `swoole` (`SWOOLE_ON=true`) -> automatically marked as Swoole & ReturnThenContinue!
        $swooleCfg = RuntimeDetector::detect(
            appConfig: ['stateless' => ['swoole' => ['on' => true]]],
            asyncConfig: [],
            sapiOverride: 'cli',
            availableFunctionsOverride: [],
            loadedExtensionsOverride: [],
            inCoroutineOverride: false,
        );
        self::assertSame(RuntimeEngine::Swoole, $swooleCfg->engine);
        self::assertTrue($swooleCfg->isSwooleConfigured());
        self::assertFalse($swooleCfg->isOpenSwooleConfigured());
        self::assertTrue($swooleCfg->isSwooleMode());
        self::assertTrue($swooleCfg->canReturnResponseAndContinue());
    }

    public function testAsyncEventQueueExecutesTimedBeforeResponseAndAfterResponseInOrder(): void
    {
        $async = new Async();
        $fpmRuntime = RuntimeDetector::detect(
            appConfig: ['stateless' => ['runtimeEngine' => 'fpm']],
            asyncConfig: [],
            sapiOverride: 'fpm-fcgi',
            availableFunctionsOverride: ['fastcgi_finish_request'],
            loadedExtensionsOverride: [],
            inCoroutineOverride: false,
        );
        $logger = new T4LOG(['logRootDir' => $this->tempDir . '/']);
        $queue = new AsyncEventQueue($async, $fpmRuntime, $logger);

        $timeline = [];

        $timedEvent = $queue->atTime(static function () use (&$timeline): string {
            $timeline[] = 'timed_done';
            return 'computed_payload';
        }, Duration::fromMilliseconds(5), 'compute_discount');

        $queue->beforeResponse(static function () use (&$timeline): string {
            $timeline[] = 'before_response';
            return 'headers_ready';
        }, name: 'prepare_headers');

        $queue->afterResponse(static function () use (&$timeline): string {
            $timeline[] = 'after_response_audit';
            return 'audit_saved';
        }, name: 'save_audit');

        $value = $async->run(static fn(): string => $timedEvent->await());
        self::assertSame('computed_payload', $value);

        // Flushing BeforeResponse runs `before_response` while keeping `after_response` pending!
        $queue->flushBeforeResponse();
        self::assertSame(['timed_done', 'before_response'], $timeline);
        self::assertSame(1, $queue->pendingCount());

        // Simulate response sent to user -> now flush AfterResponse!
        $queue->flushAfterResponse();
        self::assertSame(['timed_done', 'before_response', 'after_response_audit'], $timeline);
        self::assertSame(0, $queue->pendingCount());
    }

    public function testImmediateOnlyRuntimePromotesAfterResponseAndIsolatesErrors(): void
    {
        $async = new Async();
        $cliImmediate = RuntimeDetector::detect(
            appConfig: ['stateless' => ['runtimeEngine' => 'cli']],
            asyncConfig: [],
            sapiOverride: 'cli',
            availableFunctionsOverride: [],
            loadedExtensionsOverride: [],
            inCoroutineOverride: false,
        );
        $logger = new T4LOG(['logRootDir' => $this->tempDir . '/']);
        $captured = [];
        $logger->onGlobalError('queue_err', static function (GlobalErrorEvent $ev) use (&$captured): void {
            $captured[] = $ev;
        });

        $queue = new AsyncEventQueue($async, $cliImmediate, $logger);
        $completedSibling = false;

        $queue->afterResponse(static function (): never {
            throw new RuntimeException('Failing background webhook');
        }, name: 'webhook_fail');

        $queue->afterResponse(static function () use (&$completedSibling): string {
            $completedSibling = true;
            return 'ok';
        }, name: 'metrics_flush');

        // Because runtime is `ImmediateOnly`, `flushBeforeResponse()` promotes and executes `AfterResponse` tasks safely
        $queue->flushBeforeResponse();

        self::assertTrue($completedSibling);
        self::assertSame(0, $queue->pendingCount());
        self::assertCount(1, $captured);
        self::assertStringContainsString('Failing background webhook', $captured[0]->message);
    }
}
