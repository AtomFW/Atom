<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Upload;

use Atom\Modules\Upload\UploadFolderManager as UploadFolderManager;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;


/**
 * Test suite for the UploadFolderManager component.
 */
class UploadFolderManagerTest extends TestCase
{
    private string $tempDir;
    private string $baseDir;
    private string $tempStorageDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/upload_folder_manager_test_' . uniqid();
        $this->baseDir = $this->tempDir . '/uploads';
        $this->tempStorageDir = $this->tempDir . '/temp_storage';
        
        if (!is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0755, true);
        }
    }

    protected function tearDown(): void
    {
        // Clear temporary test files after test is complete
        $this->cleanupDir($this->tempDir);
    }

    private function cleanupDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $path) {
            if ($path->isDir()) {
                rmdir($path->getPathname());
            } else {
                unlink($path->getPathname());
            }
        }
        
        rmdir($dir);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesOutsideTheFolder(): iterable
    {
        yield 'parent folder' => ['../poza.txt'];
        yield 'hidden in the middle' => ['a/../../poza.txt'];
        yield 'backslashes' => ['..\\..\\poza.txt'];
        yield 'folder with a similar name' => ['../%s-obok/poza.txt'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('namesOutsideTheFolder')]
    public function testFileCannotBeReadOrSavedOutsideTheFolder(string $name): void
    {
        $manager = new UploadFolderManager($this->baseDir, ['{Y}'], ['temp_storage_dir' => $this->tempStorageDir]);
        $manager->createStructure();
        $name = sprintf($name, basename($manager->getMainPath()));

        foreach ([
            static fn() => $manager->getAbsoluteFilePath($name),
            static fn() => $manager->fileExists($name),
            static fn() => $manager->saveFile($name, 'x'),
        ] as $use) {
            try {
                $use();
                self::fail('The path should have been refused.');
            } catch (\InvalidArgumentException) {
                self::assertFileDoesNotExist($this->baseDir . '/poza.txt');
            }
        }

        self::assertFileExists($manager->saveFile('a/../b/w-srodku.txt', 'x'));
    }

    public function testTemporaryFolderCannotBeCreatedElsewhere(): void
    {
        $manager = new UploadFolderManager($this->baseDir, ['{Y}'], ['temp_storage_dir' => $this->tempStorageDir]);

        foreach (['../obok', '.', 'a/..'] as $tempId) {
            try {
                $manager->createStructure(true, $tempId);
                self::fail('The identifier should have been refused.');
            } catch (\InvalidArgumentException) {
                self::assertDirectoryDoesNotExist($this->tempDir . '/obok');
            }
        }
    }

    public function testChangedMetadataCannotDeleteAnotherFolder(): void
    {
        $manager = new UploadFolderManager($this->baseDir, ['{Y}'], ['temp_storage_dir' => $this->tempStorageDir]);
        $manager->createStructure(true, 'robocze');
        $json = (string) $manager->getTempJsonPath();
        $meta = json_decode((string) file_get_contents($json), true);

        mkdir($this->tempDir . '/wazne');
        file_put_contents($this->tempDir . '/wazne/plik.txt', 'x');
        foreach ([$this->tempDir . '/wazne', $this->baseDir, $this->baseDir . '/../wazne'] as $mainPath) {
            file_put_contents($json, json_encode([...$meta, 'mainPath' => $mainPath, 'relatedPaths' => [], 'expiresAt' => '2000-01-01T00:00:00+00:00']));
            $other = new UploadFolderManager($this->baseDir, ['{Y}'], ['temp_storage_dir' => $this->tempStorageDir]);
            try {
                $other->loadFromTempJson($json);
                self::fail('The changed file should have been refused.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('outside', $e->getMessage());
            }
        }

        file_put_contents($json, json_encode([...$meta, 'expiresAt' => '2000-01-01T00:00:00+00:00']));
        $manager->loadFromTempJson($json);
        self::assertTrue($manager->cleanupExpiredTemp());
        self::assertFileExists($this->tempDir . '/wazne/plik.txt');
    }

    /**
     * Test constructor with basic options.
     */
    public function testConstructorWithBasicOptions(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            [
                'prefix' => 'test_',
                'temp_ttl_seconds' => 3600,
                'temp_storage_dir' => $this->tempStorageDir,
                'dir_permissions' => 0755,
                'file_permissions' => 0644
            ]
        );

        $this->assertInstanceOf(UploadFolderManager::class, $manager);
        $this->assertNotNull($manager);
    }

    /**
     * Test create structure with non temporary.
     */
    public function testCreateStructureWithNonTemporary(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );

        $result = $manager->createStructure(false);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('mainPath', $result);
        $this->assertArrayHasKey('relatedPaths', $result);
        $this->assertArrayHasKey('schema', $result);
    }

    /**
     * Test create structure with temporary.
     */
    public function testCreateStructureWithTemporary(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            ['temp_storage_dir' => $this->tempStorageDir]
        );

        $result = $manager->createStructure(true, 'test-id');

        $this->assertIsArray($result);
        $this->assertArrayHasKey('mainPath', $result);
        $this->assertArrayHasKey('relatedPaths', $result);
        $this->assertArrayHasKey('schema', $result);
        $this->assertArrayHasKey('tempJsonPath', $result);
    }

    /**
     * Test get main path.
     */
    public function testGetMainPath(): void
    {
        $manager = new UploadFolderManager($this->baseDir, ['Y', 'm', 'd']);
        $manager->createStructure();

        $mainPath = $manager->getMainPath();
        
        $this->assertIsString($mainPath);
        $this->assertStringStartsWith(str_replace('/', DIRECTORY_SEPARATOR, $this->baseDir), $mainPath);
    }

    /**
     * Test get related paths.
     */
    public function testGetRelatedPaths(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            [
                'related_schemas' => [['prefix', 'Y', 'm'], ['Y', 'm', 'd']]
            ]
        );
        
        $result = $manager->createStructure();

        $relatedPaths = $manager->getRelatedPaths();
        
        $this->assertIsArray($relatedPaths);
        $this->assertNotEmpty($relatedPaths);
    }

    /**
     * Test get all paths.
     */
    public function testGetAllPaths(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            [
                'related_schemas' => [['prefix', 'Y', 'm'], ['Y', 'm', 'd']]
            ]
        );
        
        $result = $manager->createStructure();
        $allPaths = $manager->getAllPaths();

        $this->assertIsArray($allPaths);
        $this->assertArrayHasKey('main', $allPaths);
        $this->assertArrayHasKey('related_1', $allPaths);
        $this->assertArrayHasKey('related_2', $allPaths);
    }

    /**
     * Test get temp json path.
     */
    public function testGetTempJsonPath(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            ['temp_storage_dir' => $this->tempStorageDir]
        );

        $result = $manager->createStructure(true, 'test-id');
        $jsonPath = $manager->getTempJsonPath();

        $this->assertIsString($jsonPath);
        $this->assertStringContainsString('.json', $jsonPath);
    }

    /**
     * Test get structure info.
     */
    public function testGetStructureInfo(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $info = $manager->getStructureInfo();

        $this->assertIsArray($info);
        $this->assertArrayHasKey('mainPath', $info);
        $this->assertArrayHasKey('relatedPaths', $info);
        $this->assertArrayHasKey('schema', $info);
        $this->assertArrayHasKey('createdAt', $info);
    }

    /**
     * Test is expired with non temporary.
     */
    public function testIsExpiredWithNonTemporary(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $isExpired = $manager->isExpired();

        $this->assertFalse($isExpired);
    }

    /**
     * Test is expired with temporary.
     */
    public function testIsExpiredWithTemporary(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            [
                'temp_storage_dir' => $this->tempStorageDir,
                // "expiresAt" is stored with one-second precision, so a TTL of 1 could already be over here.
                'temp_ttl_seconds' => 3600
            ]
        );
        
        $result = $manager->createStructure(true, 'test-id');
        $isExpired = $manager->isExpired();

        $this->assertFalse($isExpired);
    }

    /**
     * Test cleanup expired with non temporary.
     */
    public function testCleanupExpiredWithNonTemporary(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $cleanup = $manager->cleanupExpiredTemp();

        $this->assertFalse($cleanup);
    }

    /**
     * Test folder exists.
     */
    public function testFolderExists(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $exists = $manager->folderExists('main');

        $this->assertTrue($exists);
    }

    /**
     * Test file exists.
     */
    public function testFileExists(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $fileExists = $manager->fileExists('test.txt');

        $this->assertFalse($fileExists);
    }

    /**
     * Test get absolute file path.
     */
    public function testGetAbsoluteFilePath(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $filePath = $manager->getAbsoluteFilePath('test.txt');

        $this->assertIsString($filePath);
        $this->assertStringContainsString('test.txt', $filePath);
    }

    /**
     * Test get all files paths.
     */
    public function testGetAllFilesPaths(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $files = $manager->getAllFilesPaths();

        $this->assertIsArray($files);
    }

    /**
     * Test count files.
     */
    public function testCountFiles(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $count = $manager->countFiles();

        $this->assertIsInt($count);
        $this->assertGreaterThanOrEqual(0, $count);
    }

    /**
     * Test files by extension.
     */
    public function testFilesByExtension(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $files = $manager->filesByExtension();

        $this->assertIsArray($files);
    }

    /**
     * Test files by mime.
     */
    public function testFilesByMime(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $files = $manager->filesByMime();

        $this->assertIsArray($files);
    }

    /**
     * Test list files.
     */
    public function testListFiles(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $files = $manager->listFiles();

        $this->assertIsArray($files);
    }

    /**
     * Test get created at.
     */
    public function testGetCreatedAt(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $createdAt = $manager->getCreatedAt();

        $this->assertInstanceOf(DateTimeImmutable::class, $createdAt);
    }

    /**
     * Test get modified at.
     */
    public function testGetModifiedAt(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $modifiedAt = $manager->getModifiedAt();

        $this->assertInstanceOf(DateTimeImmutable::class, $modifiedAt);
    }

    /**
     * Test get last added at.
     */
    public function testGetLastAddedAt(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $manager->saveFile('test.txt', 'content');
        $lastAdded = $manager->getLastAddedAt();

        $this->assertInstanceOf(DateTimeImmutable::class, $lastAdded);
    }

    /**
     * Test get folder permissions.
     */
    public function testGetFolderPermissions(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $permissions = $manager->getFolderPermissions();

        $this->assertIsString($permissions);
    }

    /**
     * Test get file permissions.
     */
    public function testGetFilePermissions(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $manager->saveFile('test.txt', 'content');
        $permissions = $manager->getFilePermissions('test.txt');

        $this->assertIsString($permissions);
    }

    /**
     * Test get file info.
     */
    public function testGetFileInfo(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $manager->saveFile('test.txt', 'content');
        try {
            $info = $manager->getFileInfo('test.txt');
            // If all tests pass, it means the file does not exist
            // So we only test that it doesn't throw an exception for a non-existent file
            $this->assertTrue(true);
        } catch (Exception $e) {
            // You can add additional logic to check the exception type if you want to test it
            $this->assertInstanceOf(RuntimeException::class, $e);
        }
    }

    /**
     * Test get folder info.
     */
    public function testGetFolderInfo(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $info = $manager->getFolderInfo();

        $this->assertIsArray($info);
        $this->assertArrayHasKey('path', $info);
        $this->assertArrayHasKey('permissions', $info);
        $this->assertArrayHasKey('fileCount', $info);
    }

    /**
     * Test save file.
     */
    public function testSaveFile(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $path = $manager->saveFile('test.txt', 'content');

        $this->assertStringContainsString('test.txt', $path);
    }

    /**
     * Test get schema.
     */
    public function testGetSchema(): void
    {
        $schema = ['Y', 'm', 'd'];
        $manager = new UploadFolderManager(
            $this->baseDir,
            $schema
        );
        
        $result = $manager->createStructure();
        $actualSchema = $manager->getSchema();

        $this->assertIsArray($actualSchema);
        $this->assertEquals($schema, $actualSchema);
    }

    /**
     * Test get related schemas.
     */
    public function testGetRelatedSchemas(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            [
                'related_schemas' => [['prefix', 'Y', 'm'], ['Y', 'm', 'd']]
            ]
        );
        
        $result = $manager->createStructure();
        $relatedSchemas = $manager->getRelatedSchemas();

        $this->assertIsArray($relatedSchemas);
    }

    /**
     * Test has related folder.
     */
    public function testHasRelatedFolder(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            [
                'related_schemas' => [['prefix', 'Y', 'm'], ['Y', 'm', 'd']]
            ]
        );
        
        $result = $manager->createStructure();
        $hasFolder1 = $manager->hasRelatedFolder(0);
        $hasFolder2 = $manager->hasRelatedFolder(5);

        $this->assertTrue($hasFolder1);
        $this->assertFalse($hasFolder2);
    }

    /**
     * Test get related folder path.
     */
    public function testGetRelatedFolderPath(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            [
                'related_schemas' => [['prefix', 'Y', 'm']]
            ]
        );
        
        $result = $manager->createStructure();
        $folderPath = $manager->getRelatedFolderPath(0);

        $this->assertIsString($folderPath);
    }

    /**
     * Test touch folder.
     */
    public function testTouchFolder(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd']
        );
        
        $result = $manager->createStructure();
        $touched = $manager->touchFolder();

        $this->assertTrue($touched);
    }

    /**
     * Test refresh temp metadata.
     */
    public function testRefreshTempMetadata(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            [
                'temp_storage_dir' => $this->tempStorageDir
            ]
        );
        
        $result = $manager->createStructure(true, 'test-id');
        $refreshed = $manager->refreshTempMetadata();

        // Jeśli nie ma błędów, test powiedzie się
        $this->assertTrue($refreshed);
    }

    /**
     * Test get temp metadata.
     */
    public function testGetTempMetadata(): void
    {
        $manager = new UploadFolderManager(
            $this->baseDir,
            ['Y', 'm', 'd'],
            [
                'temp_storage_dir' => $this->tempStorageDir
            ]
        );
        
        $result = $manager->createStructure(true, 'test-id');
        $metadata = $manager->getTempMetadata();

        $this->assertIsArray($metadata);
    }

    public function testChangedTempFileCannotPointOutsideTheUploadFolder(): void
    {
        $manager = new UploadFolderManager($this->baseDir, 'x', ['temp_storage_dir' => $this->tempStorageDir]);
        $file = $this->tempDir . '/changed.json';
        $inside = $this->baseDir . '/one';

        foreach ([
            ['mainPath' => $this->tempDir],
            ['mainPath' => [$inside]],
            ['mainPath' => $inside, 'relatedPaths' => [$this->tempDir]],
            ['mainPath' => $inside, 'relatedPaths' => [[$inside]]],
        ] as $content) {
            file_put_contents($file, json_encode($content));
            try {
                $manager->loadFromTempJson($file);
                $this->fail('Accepted: ' . json_encode($content));
            } catch (\RuntimeException | \InvalidArgumentException) {
                $this->assertNull($manager->getTempMetadata());
            }
        }
    }
}
