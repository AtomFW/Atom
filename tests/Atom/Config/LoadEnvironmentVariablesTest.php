<?php

declare(strict_types=1);

namespace Tests\Atom\Config;

use PHPUnit\Framework\TestCase;
use Atom\Config\LoadEnvironmentVariables;

/**
 * Test suite for the LoadEnvironmentVariables component.
 */
class LoadEnvironmentVariablesTest extends TestCase
{
    /**
     * Test check environment file exists returns false when file does not exist.
     */
    public function test_checkEnvironmentFileExistsReturnsFalseWhenFileDoesNotExist()
    {
        $result = $this->invokeMethod('checkEnvironmentFileExists', [__DIR__ . '/nonexistent.env']);
        $this->assertFalse($result);
    }

    /**
     * Test check environment file exists returns false when file is not readable.
     */
    public function test_checkEnvironmentFileExistsReturnsFalseWhenFileIsNotReadable()
    {
        $tempDir = dirname(__DIR__, 3) . '/runtime/temp/load_env_not_a_file_' . uniqid() . '.env';
        mkdir($tempDir, 0777, true);
        $result = $this->invokeMethod('checkEnvironmentFileExists', [$tempDir]);
        rmdir($tempDir);
        $this->assertFalse($result);
    }

    /**
     * Test check environment file exists returns true when file exists and is readable.
     */
    public function test_checkEnvironmentFileExistsReturnsTrueWhenFileExistsAndIsReadable()
    {
        $tempFile = dirname(__DIR__, 3) . '/runtime/temp/load_env_test_' . uniqid() . '.env';
        if (!is_dir(dirname($tempFile))) {
            mkdir(dirname($tempFile), 0777, true);
        }
        file_put_contents($tempFile, 'TEST=test');
        
        $result = $this->invokeMethod('checkEnvironmentFileExists', [$tempFile]);
        
        unlink($tempFile);
        
        $this->assertTrue($result);
    }

    /**
     * Test set environment path with empty path.
     */
    public function test_setEnvironmentPathWithEmptyPath()
    {
        $result = $this->invokeMethod('setEnvironmentPath', [null, __DIR__]);
        $this->assertNotNull($result);
    }

    /**
     * Test set environment path with path without env extension.
     */
    public function test_setEnvironmentPathWithPathWithoutEnvExtension()
    {
        $path = __DIR__ . '/test_file';
        $result = $this->invokeMethod('setEnvironmentPath', [$path, __DIR__]);
        $this->assertEquals($path . '.env', $result);
    }

    /**
     * Test set environment path with path ending with env.
     */
    public function test_setEnvironmentPathWithPathEndingWithEnv()
    {
        $path = __DIR__ . '/test_file.env';
        $result = $this->invokeMethod('setEnvironmentPath', [$path, __DIR__]);
        $this->assertEquals($path, $result);
    }

    /**
     * Test set environment path with trailing slash.
     */
    public function test_setEnvironmentPathWithTrailingSlash()
    {
        $path = __DIR__;
        $result = $this->invokeMethod('setEnvironmentPath', [$path, __DIR__]);
        // Should add the default .env extension
        $this->assertSame($path . '.env', $result);
    }

    public function test_loadHydratesProcessEnvironmentVariablesWithPrecedenceOverDotenv(): void
    {
        $tempFile = \dirname(__DIR__, 3) . '/runtime/temp/load_env_override_' . \uniqid() . '.env';
        if (!\is_dir(\dirname($tempFile))) {
            \mkdir(\dirname($tempFile), 0777, true);
        }
        \file_put_contents($tempFile, "ATOM_TEST_PROC_DB=from_dotenv\nATOM_TEST_ONLY_FILE=from_file\n");

        \putenv('ATOM_TEST_PROC_DB=from_process_env');
        unset($_ENV['ATOM_TEST_PROC_DB'], $_ENV['ATOM_TEST_ONLY_FILE']);

        try {
            $this->invokeMethod('load', [$tempFile]);

            $this->assertSame('from_process_env', $_ENV['ATOM_TEST_PROC_DB'] ?? null);
            $this->assertSame('from_file', $_ENV['ATOM_TEST_ONLY_FILE'] ?? null);
        } finally {
            \putenv('ATOM_TEST_PROC_DB');
            unset($_ENV['ATOM_TEST_PROC_DB'], $_ENV['ATOM_TEST_ONLY_FILE']);
            if (\is_file($tempFile)) {
                \unlink($tempFile);
            }
        }
    }

    /**
     * Helper method to invoke protected methods
     */
    private function invokeMethod($methodName, array $parameters = [])
    {
        $reflection = new \ReflectionClass(LoadEnvironmentVariables::class);
        $method = $reflection->getMethod($methodName);
        return $method->invoke(null, ...$parameters);
    }
}
