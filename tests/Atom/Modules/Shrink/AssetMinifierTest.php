<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Shrink;

use Atom\Exception\IO\FileNotFoundException;
use Atom\Log\T4LOG;
use Atom\Modules\Shrink\AssetMinifier;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Test suite for the AssetMinifier component.
 */
class AssetMinifierTest extends TestCase
{
    private T4LOG|MockObject $logger;
    private array $options = [
        'assetsCssDirPath' => '/path/to/assets/css',
        'assetsJsDirPath' => '/path/to/assets/js',
        'resourcesCssDirPath' => '/path/to/resources/css',
        'resourcesJsDirPath' => '/path/to/resources/js',
        'assetsCssRootMainPath' => '/path/to/assets/css/',
        'assetsJsRootMainPath' => '/path/to/assets/js/',
        'cssSingleFileName' => 'style',
        'jsSingleFileName' => 'script',
        'onlyRootDir' => false,
        'singleFile' => false,
        'rootCssDir' => '/css',
        'rootDir' => '/js'
    ];
    
    private AssetMinifier $shrink;
    private string $fixturesDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixturesDir = dirname(__DIR__, 3) . '/runtime/temp/shrink_test_' . uniqid();
        if (!is_dir($this->fixturesDir)) {
            mkdir($this->fixturesDir, 0777, true);
        }

        $this->logger = $this->createMock(T4LOG::class);
        $this->shrink = new AssetMinifier($this->logger, [...$this->options, 'resources' => $this->fixturesDir . '/']);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixturesDir) && is_dir($this->fixturesDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->fixturesDir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $path = $file->getRealPath();
                if ($path !== false) {
                    is_dir($path) ? rmdir($path) : unlink($path);
                }
            }
            rmdir($this->fixturesDir);
        }

        parent::tearDown();
    }

    /**
     * Test add css file exists.
     */
    public function testAddCssFileExists(): void
    {
        $path = $this->fixturesDir . '/test.css';
        
        // Create a temporary file for testing
        $fileContent = 'body { color: red; }';
        file_put_contents($path, $fileContent);
        
        $this->expectNotToPerformAssertions();
        $this->shrink->addCss($path);
        
        // Cleanup
        unlink($path);
    }

    /**
     * Test add css file not found.
     */
    public function testAddCssFileNotFound(): void
    {
        $path = $this->fixturesDir . '/nonexistent.css';
        
        $this->expectException(FileNotFoundException::class);
        $this->shrink->addCss($path);
    }

    /**
     * Test css file exists.
     */
    public function testCssFileExists(): void
    {
        $path = $this->fixturesDir . '/test.css';
        $fileContent = 'body { color: red; }';
        file_put_contents($path, $fileContent);
        
        $result = $this->shrink->css($path);
        
        $this->assertIsString($result);
        $this->assertNotEmpty($result);
        
        // Cleanup
        unlink($path);
    }

    /**
     * Test css file not found.
     */
    public function testCssFileNotFound(): void
    {
        $path = $this->fixturesDir . '/nonexistent.css';
        
        $this->expectException(FileNotFoundException::class);
        $this->shrink->css($path);
    }

    /**
     * Test css with save file exists.
     */
    public function testCssWithSaveFileExists(): void
    {
        $path = $this->fixturesDir . '/test.css';
        $targetPath = $this->fixturesDir . '/test.min.css';
        
        $fileContent = 'body { color: red; }';
        file_put_contents($path, $fileContent);
        
        // Create a temporary target directory if it doesn't exist
        $targetDir = dirname($targetPath);
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }
        
        file_put_contents($targetPath, '');
        $result = $this->shrink->cssWithSave($path, $targetPath);
        file_put_contents($targetPath, '');
        
        $this->assertIsString($result);
        $this->assertNotEmpty($result);
        
        // Cleanup
        unlink($path);
        unlink($targetPath);
    }

    /**
     * Test css with save file not found.
     */
    public function testCssWithSaveFileNotFound(): void
    {
        $path = $this->fixturesDir . '/nonexistent.css';
        $targetPath = $this->fixturesDir . '/test.min.css';
        
        $this->expectException(FileNotFoundException::class);
        $this->shrink->cssWithSave($path, $targetPath);
    }

    /**
     * Test css with save target dir not found.
     */
    public function testCssWithSaveTargetDirNotFound(): void
    {
        $path = $this->fixturesDir . '/test.css';
        $targetPath = $this->fixturesDir . '/nonexistent/test.min.css';
        
        $fileContent = 'body { color: red; }';
        file_put_contents($path, $fileContent);
        
        $this->expectException(FileNotFoundException::class);
        $this->shrink->cssWithSave($path, $targetPath);
        
        // Cleanup
        unlink($path);
    }

    /**
     * Test auto scan css dir.
     */
    public function testAutoScanCssDir(): void
    {
        $dirPath = $this->fixturesDir;
        
        $this->expectNotToPerformAssertions();
        $this->shrink->autoScanCssDir($dirPath);
        
        // We can't test the internal state easily, but we know no files were added due to
        // how directory structure is set up. But if files existed, they should be added.
    }

    /**
     * Test add js file exists.
     */
    public function testAddJsFileExists(): void
    {
        $path = $this->fixturesDir . '/test.js';
        
        // Create a temporary file for testing
        $fileContent = 'console.log("Hello world");';
        file_put_contents($path, $fileContent);
        
        $this->expectNotToPerformAssertions();
        $this->shrink->addJs($path);
        
        // Cleanup
        unlink($path);
    }

    /**
     * Test add js file not found.
     */
    public function testAddJsFileNotFound(): void
    {
        $path = $this->fixturesDir . '/nonexistent.js';
        
        $this->expectException(FileNotFoundException::class);
        $this->shrink->addJs($path);
    }

    /**
     * Test js file exists.
     */
    public function testJsFileExists(): void
    {
        $path = $this->fixturesDir . '/test.js';
        $fileContent = 'console.log("Hello world");';
        file_put_contents($path, $fileContent);
        
        $result = $this->shrink->js($path);
        
        $this->assertIsString($result);
        $this->assertNotEmpty($result);
        
        // Cleanup
        unlink($path);
    }

    /**
     * Test js file not found.
     */
    public function testJsFileNotFound(): void
    {
        $path = $this->fixturesDir . '/nonexistent.js';
        
        $this->expectException(FileNotFoundException::class);
        $this->shrink->js($path);
    }

    /**
     * Test js with save file exists.
     */
    public function testJsWithSaveFileExists(): void
    {
        $path = $this->fixturesDir . '/test.js';
        $targetPath = $this->fixturesDir . '/test.min.js';
        
        $fileContent = 'console.log("Hello world");';
        file_put_contents($path, $fileContent);
        
        // Create a temporary target directory if it doesn't exist
        $targetDir = dirname($targetPath);
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }
        
        file_put_contents($targetPath, '');
        $result = $this->shrink->jsWithSave($path, $targetPath);
        file_put_contents($targetPath, '');
        
        $this->assertIsString($result);
        $this->assertNotEmpty($result);
        
        // Cleanup
        unlink($path);
        unlink($targetPath);
    }

    /**
     * Test js with save file not found.
     */
    public function testJsWithSaveFileNotFound(): void
    {
        $path = $this->fixturesDir . '/nonexistent.js';
        $targetPath = $this->fixturesDir . '/test.min.js';
        
        $this->expectException(FileNotFoundException::class);
        $this->shrink->jsWithSave($path, $targetPath);
    }

    /**
     * Test js with save target dir not found.
     */
    public function testJsWithSaveTargetDirNotFound(): void
    {
        $path = $this->fixturesDir . '/test.js';
        $targetPath = $this->fixturesDir . '/nonexistent/test.min.js';
        
        $fileContent = 'console.log("Hello world");';
        file_put_contents($path, $fileContent);
        
        $this->expectException(FileNotFoundException::class);
        $this->shrink->jsWithSave($path, $targetPath);
        
        // Cleanup
        unlink($path);
    }

    /**
     * Test auto scan js dir.
     */
    public function testAutoScanJsDir(): void
    {
        $dirPath = $this->fixturesDir;
        $this->expectNotToPerformAssertions();
        $this->shrink->autoScanJsDir($dirPath);
        
        // We can't test the internal state easily, but we know no files were added due to
        // how directory structure is set up. But if files existed, they should be added.
    }

    /**
     * Test save.
     */
    public function testSave(): void
    {
        // Test save method with empty paths (will throw exceptions)
        $this->expectException(\Exception::class);
        $this->shrink->save();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignFiles(): iterable
    {
        yield 'secrets' => ['.env'];
        yield 'stylesheet outside the folder' => ['outside.css'];
        yield 'folder with a similar name' => ['assets-other/a.css'];
        yield 'way back' => ['assets/../outside.css'];
        yield 'not a stylesheet' => ['assets/notes.txt'];
        yield 'secrets in the folder' => ['assets/.env'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignFiles')]
    public function testOnlyStylesheetsInTheAllowedFolderAreReadAndWritten(string $file): void
    {
        foreach (['assets', 'assets-other'] as $directory) {
            mkdir("{$this->fixturesDir}/{$directory}");
        }
        file_put_contents("{$this->fixturesDir}/{$file}", 'SECRET=1');
        file_put_contents("{$this->fixturesDir}/assets/good.css", 'a { color: red; }');
        $shrink = new AssetMinifier($this->logger, ['resources' => $this->fixturesDir . '/assets/']);
        $path = "{$this->fixturesDir}/{$file}";
        $good = "{$this->fixturesDir}/assets/good.css";

        self::assertSame('a{color:red}', $shrink->css($good));
        $attempts = [
            fn() => $shrink->css($path),
            fn() => $shrink->js($path),
            fn() => $shrink->addCss($path),
            fn() => $shrink->join('css', [$path], $good),
            fn() => $shrink->join('css', [$good], $path),
            fn() => $shrink->cssWithSave($good, $path),
        ];
        foreach ($attempts as $number => $attempt) {
            try {
                $attempt();
                self::fail("Attempt {$number} was not refused.");
            } catch (FileNotFoundException) {
                self::assertSame('SECRET=1', file_get_contents($path));
            }
        }
    }

    public function testFolderOutsideIsNotScanned(): void
    {
        $shrink = new AssetMinifier($this->logger, ['resources' => $this->fixturesDir . '/assets/']);
        mkdir($this->fixturesDir . '/assets');
        $shrink->autoScanCssDir($this->fixturesDir . '/assets');

        $this->expectException(FileNotFoundException::class);
        $shrink->autoScanCssDir($this->fixturesDir);
    }

    public function testWithoutConfiguredFoldersNothingIsRead(): void
    {
        file_put_contents($this->fixturesDir . '/test.css', 'a { color: red; }');

        $this->expectException(FileNotFoundException::class);
        (new AssetMinifier($this->logger, []))->css($this->fixturesDir . '/test.css');
    }

    public function testStylesheetCannotBringInAnotherFile(): void
    {
        $secret = $this->fixturesDir . '/secret.txt';
        file_put_contents($secret, 'SECRET=1');
        // The library opens a content that is a path, and `@import` from the root of the disk.
        $rooted = (string) preg_replace('~^[A-Za-z]:~', '', str_replace('\\', '/', $secret));
        foreach ([$secret, "@import \"{$rooted}\";"] as $number => $content) {
            file_put_contents("{$this->fixturesDir}/{$number}.css", $content);
            self::assertStringNotContainsString('SECRET', $this->shrink->css("{$this->fixturesDir}/{$number}.css"));
        }
    }

    /**
     * Test destruct.
     */
    public function testDestruct(): void
    {
        $path = $this->fixturesDir . '/test.js';
        $fileContent = 'console.log("Hello world");';
        file_put_contents($path, $fileContent);
        
        $this->expectNotToPerformAssertions();
        $this->shrink->addJs($path);
        // This would normally be called when object is destroyed
        // We're not actually testing destruction but verifying no errors happen
        
        // Cleanup
        unlink($path);
    }
}
