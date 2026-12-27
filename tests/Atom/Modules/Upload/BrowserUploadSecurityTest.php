<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Upload;

require_once __DIR__ . '/UploadMocks.php';

use Atom\Modules\Upload\BrowserUploadManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Files sent by a visitor must not run on the server, exceed the declared size or fill the disk.
 */
final class BrowserUploadSecurityTest extends TestCase
{
    private const string PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1f\x15\xc4\x89";

    private string $base;

    protected function setUp(): void
    {
        $this->base = \dirname(__DIR__, 4) . '/runtime/temp/upload_security_' . \bin2hex(\random_bytes(6));
        \mkdir($this->base, 0777, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($this->base);
    }

    #[DataProvider('executableNames')]
    public function testExecutableFilesAreRefusedEvenWithoutAListOfExtensions(string $name): void
    {
        $chunked = $this->manager()->startChunkSession($name, 10, 1);
        self::assertSame('Illegal extension.', $chunked['error'] ?? null);

        $single = $this->manager()->uploadSingle($this->file($name, 'plain text'));
        self::assertSame('Illegal extension.', $single['error'] ?? null);
        self::assertSame([], $this->storedFiles());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function executableNames(): iterable
    {
        foreach (['shell.php', 'shell.PHP', 'a.jpg.phtml', 'x.phar', 'run.sh', 'page.html', 'logo.svg', 'setup.exe', 'user.ini'] as $name) {
            yield $name => [$name];
        }
    }

    public function testApplicationMayAcceptAnExecutableTypeByName(): void
    {
        $result = $this->manager(['allowed_extensions' => ['php']])->uploadSingle($this->file('example.php', '<?php echo 1;'));

        self::assertTrue($result['ok'], \json_encode($result, \JSON_THROW_ON_ERROR));
    }

    public function testScriptHiddenUnderAnotherExtensionIsRefused(): void
    {
        $code = "<?php system(\$_GET['c']);";
        $refused = [
            'photo.jpg' => $code,
            'note.txt' => $code,
            'image.png' => self::PNG . $code,
            'document.pdf' => "%PDF-1.7\n" . $code,
        ];

        foreach ($refused as $name => $content) {
            $result = $this->manager()->uploadSingle($this->file($name, $content));
            self::assertFalse($result['ok'], $name);
        }
        self::assertSame([], $this->storedFiles());

        $accepted = $this->manager()->uploadSingle($this->file('image.png', self::PNG . 'pixels'));
        self::assertTrue($accepted['ok'], \json_encode($accepted, \JSON_THROW_ON_ERROR));
    }

    public function testInnerExtensionThatAServerCouldRunIsRemovedFromTheName(): void
    {
        $manager = $this->manager(['generate_random_names' => false]);
        $result = $manager->uploadSingle($this->file('photo.php.final.txt', 'plain text'));

        self::assertTrue($result['ok']);
        self::assertSame(['photo_php.final.txt'], $this->storedFiles());
    }

    public function testLastChunkCannotExceedTheDeclaredSize(): void
    {
        $manager = $this->manager(['chunk_size' => 1024, 'max_file_size' => 4096]);
        $id = $this->start($manager, 'data.txt', 10, 1);

        self::assertSame('Chunk is larger than the allowed size.', $manager->saveChunk($id, 0, \str_repeat('a', 1025))['error'] ?? null);
        self::assertSame('More data was sent than declared.', $manager->saveChunk($id, 0, \str_repeat('a', 11))['error'] ?? null);
        self::assertTrue($manager->saveChunk($id, 0, \str_repeat('a', 10))['ok']);
        self::assertTrue($manager->finalizeChunk($id)['ok']);
    }

    public function testFileMustHaveTheDeclaredSizeAndPassTheSameChecksAsASingleUpload(): void
    {
        $manager = $this->manager(['chunk_size' => 1024]);

        $short = $this->start($manager, 'data.txt', 10, 1);
        $manager->saveChunk($short, 0, 'abc');
        self::assertSame('The file has a different size than declared.', $manager->finalizeChunk($short)['error'] ?? null);

        $script = '<?php phpinfo();';
        $hidden = $this->start($manager, 'data.txt', \strlen($script), 2);
        $manager->saveChunk($hidden, 0, \substr($script, 0, 3));
        $manager->saveChunk($hidden, 1, \substr($script, 3));
        self::assertFalse($manager->finalizeChunk($hidden)['ok']);
        self::assertSame([], $this->storedFiles());
    }

    public function testImpossibleSessionsAreRefused(): void
    {
        $manager = $this->manager(['chunk_size' => 1024, 'max_file_size' => 4096, 'max_total_size' => 8192]);

        self::assertFalse($manager->startChunkSession('a.txt', 10, 1_000_000)['ok'], 'More chunks than bytes');
        self::assertFalse($manager->startChunkSession('a.txt', 4096, 3)['ok'], 'Chunks cannot hold the file');
        self::assertFalse($manager->startChunkSession('a.txt', 5000, 5)['ok'], 'Larger than one file may be');
        self::assertTrue($manager->startChunkSession('a.txt', 4096, 4)['ok']);
    }

    public function testAbandonedUploadsAreRemovedAndTheirNumberIsLimited(): void
    {
        $manager = $this->manager(['max_open_sessions' => 2, 'session_ttl' => 60]);
        $old = $this->start($manager, 'old.txt', 3, 1);
        $manager->saveChunk($old, 0, 'abc');
        $this->start($manager, 'new.txt', 3, 1);
        \file_put_contents($this->base . '/temp/subscriptions.json', '[]');
        \touch($this->base . '/temp/subscriptions.json', \time() - 3600);

        self::assertStringStartsWith('Too many unfinished uploads.', $manager->startChunkSession('c.txt', 3, 1)['error'] ?? '');

        \touch($this->base . "/temp/{$old}.json", \time() - 3600);
        self::assertTrue($manager->startChunkSession('c.txt', 3, 1)['ok']);
        self::assertFalse($manager->status($old)['ok']);
        self::assertDirectoryDoesNotExist($this->base . "/temp/{$old}");
        self::assertFileExists($this->base . '/temp/subscriptions.json', 'Files of other features stay');
    }

    public function testBrowserDoesNotReceiveServerPaths(): void
    {
        $result = $this->manager()->uploadMultiple($this->file('note.txt', 'text'));
        self::assertStringStartsWith($this->base, $result['data']['files'][0]['path']);

        $public = BrowserUploadManager::withoutServerPaths($result);
        self::assertStringNotContainsString('path', \json_encode($public, \JSON_THROW_ON_ERROR));
        self::assertSame('note.txt', $public['data']['files'][0]['original_name']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function manager(array $config = []): BrowserUploadManager
    {
        return new BrowserUploadManager(['upload_dir' => $this->base . '/uploads', 'temp_dir' => $this->base . '/temp', ...$config]);
    }

    private function start(BrowserUploadManager $manager, string $name, int $size, int $chunks): string
    {
        $result = $manager->startChunkSession($name, $size, $chunks);
        self::assertTrue($result['ok'], \json_encode($result, \JSON_THROW_ON_ERROR));

        return (string) $result['data']['upload_id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function file(string $name, string $content): array
    {
        $path = $this->base . '/' . \bin2hex(\random_bytes(4)) . '.tmp';
        \file_put_contents($path, $content);

        return ['name' => $name, 'type' => 'image/jpeg', 'tmp_name' => $path, 'error' => \UPLOAD_ERR_OK, 'size' => \strlen($content)];
    }

    /**
     * @return list<string>
     */
    private function storedFiles(): array
    {
        return \array_map(\basename(...), \glob($this->base . '/uploads/*') ?: []);
    }
}
