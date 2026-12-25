<?php

declare(strict_types=1);

namespace Tests\Atom\Config\Env;

use Atom\Config\Env\EnvFile;
use Dotenv\Dotenv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EnvFileTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = \dirname(__DIR__, 4) . '/runtime/temp/env_file_test_' . \bin2hex(\random_bytes(6));
        \mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (\array_diff(\scandir($this->directory) ?: [], ['.', '..']) as $name) {
            \unlink($this->directory . '/' . $name);
        }
        \rmdir($this->directory);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function singleLineChanges(): iterable
    {
        yield 'plain value' => ["A=1\nB=2\nC=3\n", 'x', "A=1\nB=x\nC=3\n"];
        yield 'Windows line endings' => ["A=1\r\nB=2\r\nC=3\r\n", 'x', "A=1\r\nB=x\r\nC=3\r\n"];
        yield 'comment after the value stays' => ["B=2 # why two\n", 'x', "B=x # why two\n"];
        yield 'comment glued to the value stays a comment' => ["B=2#why\n", 'x', "B=x #why\n"];
        yield 'quoted value' => ["B=\"old value\"\n", 'new value', "B='new value'\n"];
        yield 'empty value' => ["B=\nC=3\n", 'x', "B=x\nC=3\n"];
        yield 'export and spaces' => ["export B = 2\n", 'x', "export B = x\n"];
        yield 'byte order mark' => ["\xEF\xBB\xBFB=2\nC=3\n", 'x', "\xEF\xBB\xBFB=x\nC=3\n"];
        yield 'no line break at the end' => ["A=1\nB=2", 'x', "A=1\nB=x"];
        yield 'missing variable goes after the last line' => ["# top\nA=1\r\n\r\n", 'x', "# top\nA=1\nB=x\r\n\r\n"];
        yield 'missing variable in an empty file' => ['', 'x', "B=x\n"];
        yield 'value of a neighbour is never touched' => ["A=\"\${B}\"\nB=2\nBB=3\n", 'x', "A=\"\${B}\"\nB=x\nBB=3\n"];
    }

    #[DataProvider('singleLineChanges')]
    public function testChangesExactlyOneLine(string $before, string $value, string $after): void
    {
        $this->file($before)->with('B', $value)->save();

        self::assertSame($after, \file_get_contents($this->directory . '/.env'));
        self::assertSame(['.', '..', '.env'], \scandir($this->directory), 'No temporary file may be left.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function awkwardValues(): iterable
    {
        foreach (['', 'a b', '#fff', "it's", '"quoted"', "both ' and \"", 'C:\\new\\table', '$HOME', "\$1 'x' \\n", 'zażółć', '»', 'a=b', '  spaces  '] as $value) {
            yield \json_encode($value, \JSON_UNESCAPED_UNICODE) ?: 'value' => [$value];
        }
    }

    #[DataProvider('awkwardValues')]
    public function testWrittenValueIsReadBackByPhpdotenv(string $value): void
    {
        $this->file("A=1\nB=2\nC=3\n")->with('B', $value)->save();

        $loaded = Dotenv::parse((string) \file_get_contents($this->directory . '/.env'));
        self::assertSame(['A' => '1', 'B' => $value, 'C' => '3'], $loaded);
    }

    public function testMultilineValuesAndCommentsAreUnderstoodLikePhpdotenvDoes(): void
    {
        $file = $this->file("# note\nKEY=\"line one\nline two\"\nB=2\n");

        self::assertTrue($file->isValid());
        self::assertSame("line one\nline two", $file->find('KEY')?->value);
        self::assertSame(4, $file->find('B')?->line);
        self::assertStringContainsString("line two\"\nB=x", $this->saved($file->with('B', 'x')));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedFiles(): iterable
    {
        yield 'variable defined twice' => ["B=1\nB=2\n", 'defined more than once'];
        yield 'multi-line value' => ["B=\"one\ntwo\"\n", 'cannot be changed safely'];
        yield 'unreadable line elsewhere' => ["A=two words\nB=1\n", 'cannot be read'];
        yield 'not UTF-8' => ["A=\xB9\nB=1\n", 'cannot be read'];
    }

    #[DataProvider('refusedFiles')]
    public function testUnclearFilesAreNotChanged(string $content, string $reason): void
    {
        $file = $this->file($content);

        try {
            $file->with('B', 'x');
            self::fail('The change should have been refused.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
        }
        self::assertSame($content, \file_get_contents($this->directory . '/.env'));
    }

    public function testValueWithLineBreakCannotAddAnotherVariable(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->file("B=1\n")->with('B', "x\nMCP_ENV_ON=true");
    }

    public function testChangeMadeBySomeoneElseIsNotOverwritten(): void
    {
        $changed = $this->file("B=1\n")->with('B', 'x');
        \file_put_contents($this->directory . '/.env', "B=5\n");

        try {
            $changed->save();
            self::fail('Saving should have been refused.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('changed by someone else', $e->getMessage());
        }
        self::assertSame("B=5\n", \file_get_contents($this->directory . '/.env'));
        self::assertSame(['.', '..', '.env'], \scandir($this->directory));
    }

    public function testBrokenLineIsReportedWithoutItsValue(): void
    {
        $file = $this->file("A=1\nDB_PASSWORD=my secret words\nB=2\n");

        self::assertFalse($file->isValid());
        self::assertSame([['line' => 2, 'key' => 'DB_PASSWORD']], $file->errors());
        self::assertSame('2', $file->find('B')?->value);
    }

    public function testDumpsNeverShowValues(): void
    {
        $file = $this->file("DB_PASSWORD=hidden-value-1\n");

        self::assertStringNotContainsString('hidden-value-1', \print_r($file, true));
        self::assertStringNotContainsString('hidden-value-1', \print_r($file->find('DB_PASSWORD'), true));
    }

    public function testMissingFileIsReported(): void
    {
        $this->expectException(RuntimeException::class);
        EnvFile::load($this->directory . '/.env');
    }

    private function file(string $content): EnvFile
    {
        \file_put_contents($this->directory . '/.env', $content);

        return EnvFile::load($this->directory . '/.env');
    }

    private function saved(EnvFile $file): string
    {
        $file->save();

        return (string) \file_get_contents($this->directory . '/.env');
    }
}
