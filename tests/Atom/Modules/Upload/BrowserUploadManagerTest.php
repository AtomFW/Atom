<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Upload;

require_once __DIR__ . '/UploadMocks.php';

use Atom\Modules\Upload\BrowserUploadManager;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Test suite for the BrowserUploadManager component.
 */
class BrowserUploadManagerTest extends TestCase
{
    private string $baseTempDir;
    private string $tempDir;
    private string $uploadDir;
    private array $config;

    protected function setUp(): void
    {
        parent::setUp();
        
        $this->baseTempDir = dirname(__DIR__, 4) . '/runtime/temp/browser_upload_test_' . uniqid();
        $this->tempDir = $this->baseTempDir . '/tmp';
        $this->uploadDir = $this->baseTempDir . '/uploads';
        
        // Create directories if they don't exist
        if (!is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0775, true);
        }
        if (!is_dir($this->uploadDir)) {
            mkdir($this->uploadDir, 0775, true);
        }
        
        $this->config = [
            'upload_dir' => $this->uploadDir,
            'temp_dir' => $this->tempDir,
            'max_file_size' => 10485760, // 10MB
            'max_total_size' => 52428800, // 50MB
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'txt'],
            'allowed_mime_types' => ['image/jpeg', 'image/png', 'image/gif', 'application/pdf', 'text/plain'],
            'allow_multiple' => true,
            'max_files' => 10,
            'allow_chunked' => true,
            'chunk_size' => 102400, // 100KB
            'allow_pause_resume' => true,
            'allow_cancel' => true,
            'overwrite_existing' => false,
            'generate_random_names' => true,
        ];
    }

    protected function tearDown(): void
    {
        if (!isset($this->tempDir)) {
            parent::tearDown();
            return;
        }
        // Clean up temporary directory
        $this->cleanDirectory($this->baseTempDir);
        if (is_dir($this->baseTempDir)) { rmdir($this->baseTempDir); }
        
        parent::tearDown();
    }
    
    private function cleanDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        
        foreach ($files as $file) {
            $path = $file->getRealPath();
            if (is_writable($path)) {
                is_dir($path) ? rmdir($path) : unlink($path);
            }
        }
    }

    /**
     * Test constructor initializes correctly.
     */
    public function test_constructor_initializes_correctly(): void
    {
        $manager = new BrowserUploadManager($this->config);
        
        $this->assertEquals($this->uploadDir, (new \ReflectionClass($manager))->getProperty('uploadDir')->getValue($manager));
        $this->assertEquals($this->tempDir, (new \ReflectionClass($manager))->getProperty('tempDir')->getValue($manager));
    }

    /**
     * Test upload single success.
     */
    public function test_upload_single_success(): void
    {
        // Create a temporary file for testing
        $testFile = $this->baseTempDir . '/test.txt';
        file_put_contents($testFile, 'Test content');
        
        $files = [
            'name' => [$testFile],
            'type' => ['text/plain'],
            'tmp_name' => [$testFile],
            'error' => [UPLOAD_ERR_OK],
            'size' => [12]
        ];
        
        $manager = new BrowserUploadManager($this->config);
        $result = $manager->uploadSingle($files);
        
        $this->assertTrue($result['ok']);
        $this->assertArrayHasKey('data', $result);
        $this->assertArrayHasKey('path', $result['data']['files'][0]);
    }

    /**
     * Test upload multiple success.
     */
    public function test_upload_multiple_success(): void
    {
        // Create two temporary files for testing
        $testFile1 = $this->baseTempDir . '/test1.txt';
        $testFile2 = $this->baseTempDir . '/test2.txt';
        file_put_contents($testFile1, 'Test content 1');
        file_put_contents($testFile2, 'Test content 2');
        
        $files = [
            'name' => [$testFile1, $testFile2],
            'type' => ['text/plain', 'text/plain'],
            'tmp_name' => [$testFile1, $testFile2],
            'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK],
            'size' => [13, 13]
        ];
        
        $manager = new BrowserUploadManager($this->config);
        $result = $manager->uploadMultiple($files);
        
        $this->assertTrue($result['ok']);
        $this->assertArrayHasKey('data', $result);
        $this->assertArrayHasKey('files', $result['data']);
    }

    /**
     * Test upload from field success.
     */
    public function test_upload_from_field_success(): void
    {
        // Create a temporary file for testing
        $testFile = $this->baseTempDir . '/test.txt';
        file_put_contents($testFile, 'Test content');
        
        $_FILES = [
            'file' => [
                'name' => ['test.txt'],
                'type' => ['text/plain'],
                'tmp_name' => [$testFile],
                'error' => [UPLOAD_ERR_OK],
                'size' => [12]
            ]
        ];
        
        $manager = new BrowserUploadManager($this->config);
        $result = $manager->uploadFromField('file');
        
        $this->assertTrue($result['ok']);
    }

    /**
     * Test upload multiple from field success.
     */
    public function test_upload_multiple_from_field_success(): void
    {
        // Create a temporary file for testing
        $testFile1 = $this->baseTempDir . '/test1.txt';
        $testFile2 = $this->baseTempDir . '/test2.txt';
        file_put_contents($testFile1, 'Test content 1');
        file_put_contents($testFile2, 'Test content 2');
        
        $_FILES = [
            'files' => [
                'name' => [$testFile1, $testFile2],
                'type' => ['text/plain', 'text/plain'],
                'tmp_name' => [$testFile1, $testFile2],
                'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK],
                'size' => [13, 13]
            ]
        ];
        
        $manager = new BrowserUploadManager($this->config);
        $result = $manager->uploadMultipleFromField('files');
        
        $this->assertTrue($result['ok']);
    }

    /**
     * Test start chunk session success.
     */
    public function test_start_chunk_session_success(): void
    {
        $manager = new BrowserUploadManager($this->config);
        $result = $manager->startChunkSession('test.txt', 1024, 2);
        
        $this->assertTrue($result['ok']);
        $this->assertArrayHasKey('upload_id', $result['data']);
    }

    /**
     * Test save chunk from request failure.
     */
    public function test_save_chunk_from_request_failure(): void
    {
        $manager = new BrowserUploadManager($this->config);
        $result = $manager->saveChunkFromRequest('nonexistent');
        
        $this->assertFalse($result['ok']);
    }

    /**
     * Test finalize chunk missing chunks.
     */
    public function test_finalize_chunk_missing_chunks(): void
    {
        $manager = new BrowserUploadManager($this->config);
        $result = $manager->finalizeChunk('nonexistent');
        
        $this->assertFalse($result['ok']);
    }

    /**
     * Test pause unpause disabled.
     */
    public function test_pause_unpause_disabled(): void
    {
        $config = array_merge($this->config, ['allow_pause_resume' => false]);
        $manager = new BrowserUploadManager($config);
        
        $result = $manager->pause('nonexistent');
        $this->assertFalse($result['ok']);
        
        $result = $manager->resume('nonexistent');
        $this->assertFalse($result['ok']);
    }

    /**
     * Test cancel disabled.
     */
    public function test_cancel_disabled(): void
    {
        $config = array_merge($this->config, ['allow_cancel' => false]);
        $manager = new BrowserUploadManager($config);
        
        $result = $manager->cancel('nonexistent');
        $this->assertFalse($result['ok']);
    }

    /**
     * Test status nonexistent session.
     */
    public function test_status_nonexistent_session(): void
    {
        $manager = new BrowserUploadManager($this->config);
        $result = $manager->status('nonexistent');
        
        $this->assertFalse($result['ok']);
    }

    /**
     * Test human bytes formatting.
     */
    public function test_human_bytes_formatting(): void
    {
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('humanBytes');
        
        $this->assertEquals('1 KB', $method->invoke($manager, 1024));
        $this->assertEquals('1 KB', $method->invoke($manager, 1024));
        $this->assertEquals('1 MB', $method->invoke($manager, pow(1024, 2)));
    }

    /**
     * Test process standard upload empty files.
     */
    public function test_process_standard_upload_empty_files(): void
    {
        $files = [];
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('processStandardUpload');
        
        $result = $method->invoke($manager, $files, [], false);
        $this->assertTrue($result['ok']);
    }

    /**
     * Test move uploaded file success.
     */
    public function test_move_uploaded_file_success(): void
    {
        // Create a temporary file for testing
        $testFile = $this->baseTempDir . '/test.txt';
        file_put_contents($testFile, 'Test content');
        
        $file = [
            'name' => 'test.txt',
            'type' => 'text/plain',
            'tmp_name' => $testFile,
            'error' => UPLOAD_ERR_OK,
            'size' => 12
        ];
        
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('moveUploadedFile');
        
        $result = $method->invoke($manager, $file, []);
        $this->assertTrue($result['ok']);
    }

    /**
     * Test validate uploaded file failure.
     */
    public function test_validate_uploaded_file_failure(): void
    {
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('validateUploadedFile');
        
        $file = [
            'name' => '',
            'type' => '',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_NO_FILE,
            'size' => 0
        ];
        
        $result = $method->invoke($manager, $file, []);
        $this->assertFalse($result['ok']);
    }

    /**
     * Test sanitize filename.
     */
    public function test_sanitize_filename(): void
    {
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('sanitizeFilename');
        
        $this->assertEquals('test_file.txt', $method->invoke($manager, 'test!file.txt'));
        $this->assertEquals('test_file.txt', $method->invoke($manager, ' test file.txt '));
    }

    /**
     * Test build final path with random names.
     */
    public function test_build_final_path_with_random_names(): void
    {
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('buildFinalPath');
        
        $path = $method->invoke($manager, 'test.txt');
        $this->assertStringStartsWith($this->uploadDir, $path);
    }

    /**
     * Test build final path without random names.
     */
    public function test_build_final_path_without_random_names(): void
    {
        $config = array_merge($this->config, ['generate_random_names' => false]);
        $manager = new BrowserUploadManager($config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('buildFinalPath');
        
        $path = $method->invoke($manager, 'test.txt');
        $this->assertStringStartsWith($this->uploadDir, $path);
    }

    /**
     * Test get progress from session.
     */
    public function test_get_progress_from_session(): void
    {
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('getProgressFromSession');
        
        $session = [
            'total_chunks' => 5,
            'received_chunks' => [0, 1, 2]
        ];
        
        $progress = $method->invoke($manager, $session);
        $this->assertEquals(60, $progress); // (3/5) * 100
    }

    /**
     * Test normalize files array.
     */
    public function test_normalize_files_array(): void
    {
        $files = [
            'name' => ['test.txt', 'test2.txt'],
            'type' => ['text/plain', 'text/plain'],
            'tmp_name' => ['/tmp/test1.txt', '/tmp/test2.txt'],
            'error' => [0, 0],
            'size' => [100, 200]
        ];
        
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('normalizeFilesArray');
        
        $result = $method->invoke($manager, $files);
        $this->assertCount(2, $result);
    }

    /**
     * Test normalize files single.
     */
    public function test_normalize_files_single(): void
    {
        $files = [
            'name' => 'test.txt',
            'type' => 'text/plain',
            'tmp_name' => '/tmp/test.txt',
            'error' => 0,
            'size' => 100
        ];
        
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('normalizeFilesArray');
        
        $result = $method->invoke($manager, ['name' => ['test.txt']]);
        $this->assertCount(1, $result);
    }

    /**
     * Test fail method.
     */
    public function test_fail_method(): void
    {
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('fail');
        
        $result = $method->invoke($manager, 'Test error message');
        $this->assertFalse($result['ok']);
        $this->assertEquals('Test error message', $result['error']);
    }

    /**
     * Test ok method.
     */
    public function test_ok_method(): void
    {
        $manager = new BrowserUploadManager($this->config);
        
        // Use reflection to access private method
        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('ok');
        
        $result = $method->invoke($manager, ['test' => 'data']);
        $this->assertTrue($result['ok']);
        $this->assertEquals(['test' => 'data'], $result['data']);
    }

    public function test_wrong_form_values_are_refused_or_replaced(): void
    {
        $manager = new BrowserUploadManager($this->config);
        $path = $this->tempDir . '/source.txt';
        file_put_contents($path, 'text');
        $file = ['name' => 'notes.txt', 'type' => 'text/plain', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => 4];

        // A list is not the chunk number 1
        $chunk = $manager->saveChunkFromRequest('id', ['chunk_index' => ['0']], ['file' => $file]);
        $this->assertSame('No chunk_index.', $chunk['error']);

        // Fields named files[a][b] give lists instead of names
        $nested = $manager->uploadMultiple(['name' => [['a.txt']], 'tmp_name' => [[$path]], 'error' => [[0]], 'size' => [[4]]]);
        $this->assertSame('No file selected.', $nested['error']);

        $saved = $manager->uploadSingle($file, ['title' => ['a list']]);
        $this->assertTrue($saved['ok']);
        $this->assertSame('notes', $saved['data']['files'][0]['title']);
    }
}
