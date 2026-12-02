<?php

declare(strict_types=1);

namespace Tests\Atom\Log;

use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Log\LogAnonymizer;
use Atom\Log\T4LOG;
use Atom\Modules\LogStream\LogStream;
use Atom\Modules\LogStream\LogStreamAuth;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class AgentLogAndLogStreamTest extends TestCase
{
    private string $tempDir;
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = \realpath(\dirname(__DIR__, 3)) ?: \dirname(__DIR__, 3);
        $this->tempDir = $this->projectRoot . '/runtime/temp/agent_log_test_' . \bin2hex(\random_bytes(4));
        \mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (\is_dir($this->tempDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $item) {
                $path = $item->getPathname();
                $item->isDir() ? \rmdir($path) : \unlink($path);
            }
            \rmdir($this->tempDir);
        }
    }

    public function testT4LogWritesSeparateAnonymizedRelativePathLogsForAgent(): void
    {
        $logger = new T4LOG([
            'driver' => 'log',
            'logRootDir' => $this->tempDir . '/',
            'projectRoot' => $this->projectRoot,
            'agentLog' => [
                'on' => true,
                'subDir' => 'agent',
                'format' => 'jsonl',
                'relativePaths' => true,
                'anonymizeSensitive' => true,
                'salt' => 'unit-test-salt',
            ],
        ]);

        $projectFile = $this->projectRoot . \DIRECTORY_SEPARATOR . 'Atom' . \DIRECTORY_SEPARATOR . 'Atom.php';
        $logger->error(
            "Failed DSN mysql://admin:SuperSecret123@10.20.30.40:3306/prod for alice@example.com in {$projectFile} with Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.sig999999",
            [
                'ip' => '203.0.113.77',
                'email' => 'alice@example.com',
                'api_key' => 'sk_live_very_secret_987654321',
                'file' => $projectFile,
                'external_bin' => 'C:\\laragon\\bin\\php\\php.exe',
            ],
        );

        $normalPath = $logger->getCurrentLogPath();
        $agentPath = $logger->getCurrentAgentLogPath();

        self::assertFileExists($normalPath);
        self::assertFileExists($agentPath);
        self::assertNotSame($normalPath, $agentPath);

        $agentContent = (string) \file_get_contents($agentPath);
        $lines = \array_values(\array_filter(\explode("\n", \trim($agentContent))));
        self::assertCount(1, $lines);

        $record = \json_decode($lines[0], true);
        self::assertIsArray($record);
        self::assertSame('ERR', $record['level']);
        self::assertSame('Atom/Atom.php', $record['file']);
        self::assertStringStartsWith('ip#', (string) $record['ip']);

        // Ensure zero raw PII / secrets / absolute paths leaked into the agent log
        self::assertStringNotContainsString('SuperSecret123', $agentContent);
        self::assertStringNotContainsString('203.0.113.77', $agentContent);
        self::assertStringNotContainsString('10.20.30.40', $agentContent);
        self::assertStringNotContainsString('alice@example.com', $agentContent);
        self::assertStringNotContainsString('sk_live_very_secret_987654321', $agentContent);
        self::assertStringNotContainsString('C:\\laragon', $agentContent);
        self::assertSame('[REDACTED]', $record['context']['api_key']);
        self::assertSame('[external]/php.exe', $record['context']['external_bin']);
    }

    public function testReadOnlyLogStreamWithEd25519AuthScopeEnforcementAndEncryptedTransfer(): void
    {
        $logger = new T4LOG([
            'driver' => 'log',
            'logRootDir' => $this->tempDir . '/',
            'projectRoot' => $this->projectRoot,
            'agentLog' => ['on' => true, 'subDir' => 'agent', 'format' => 'jsonl'],
        ]);
        $logger->warning('Order timeout in worker', ['orderId' => 501]);
        $logger->error('Redis socket reset', ['attempt' => 2]);

        $edKeys = LogStreamAuth::generateEd25519KeyPair();
        $cryptoKey = LogStreamAuth::generateCryptoKey();

        $streamModule = new LogStream([
            'on' => true,
            'path' => '/_atom/logs/stream',
            'authMode' => 'ed25519',
            'keyId' => 'collector-1',
            'publicKey' => $edKeys['publicKey'],
            'cryptoKey' => $cryptoKey,
            'encryptResponse' => true,
            'logRootDir' => $this->tempDir,
            'projectRoot' => $this->projectRoot,
            'scopes' => [
                'agentLogs' => true,
                'standardLogs' => false, // Explicitly disabled!
                'devLogs' => false,
                'errorSummary' => true,
                'systemDiagnostics' => false,
            ],
        ]);

        // 1. Authorized GET read of enabled `agentLogs` scope with AEAD encrypted wire response
        $query = 'scope=agentLogs&limit=10';
        $headers = LogStreamAuth::createSignedHeadersEd25519(
            'GET',
            '/_atom/logs/stream',
            $query,
            $edKeys['secretKey'],
            'collector-1',
        );

        $req = Request::fromRequest(
            'GET',
            '/_atom/logs/stream',
            query: ['scope' => 'agentLogs', 'limit' => '10'],
            headers: $headers,
            serverParams: ['QUERY_STRING' => $query],
        );
        $res = Response::createIsolated();

        $encryptedBody = $streamModule->handleReadRequest($req, $res);
        self::assertSame('1', $res->getHeader(LogStreamAuth::HEADER_ENCRYPTED));

        $checksum = (string) $res->getHeader(LogStreamAuth::HEADER_CHECKSUM);
        self::assertNotEmpty($checksum);

        $decryptedJson = LogStreamAuth::openResponsePayload($encryptedBody, $checksum, $cryptoKey, 'collector-1');
        $decoded = \json_decode($decryptedJson, true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['readOnly']);
        self::assertSame('agentLogs', $decoded['scope']);
        self::assertSame(2, $decoded['count']);

        // 2. Replay of exact same signed request must be rejected
        try {
            $streamModule->handleReadRequest($req, Response::createIsolated());
            self::fail('Expected replay request to be rejected.');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('nonce', $e->getMessage());
        }

        // 3. Write HTTP method (`POST`) must be rejected (strictly read-only!)
        $postHeaders = LogStreamAuth::createSignedHeadersEd25519('POST', '/_atom/logs/stream', '', $edKeys['secretKey'], 'collector-1');
        $postReq = Request::fromRequest('POST', '/_atom/logs/stream', headers: $postHeaders);
        try {
            $streamModule->handleReadRequest($postReq, Response::createIsolated());
            self::fail('Expected POST request to be forbidden on read-only LogStream.');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('read-only', $e->getMessage());
        }

        // 4. Disabled scope (`standardLogs`) must be rejected even with valid cryptographic signature!
        $disabledQuery = 'scope=standardLogs';
        $disabledHeaders = LogStreamAuth::createSignedHeadersEd25519(
            'GET',
            '/_atom/logs/stream',
            $disabledQuery,
            $edKeys['secretKey'],
            'collector-1',
        );
        $disabledReq = Request::fromRequest(
            'GET',
            '/_atom/logs/stream',
            query: ['scope' => 'standardLogs'],
            headers: $disabledHeaders,
            serverParams: ['QUERY_STRING' => $disabledQuery],
        );

        $this->expectException(ForbiddenException::class);
        $streamModule->handleReadRequest($disabledReq, Response::createIsolated());
    }
}
