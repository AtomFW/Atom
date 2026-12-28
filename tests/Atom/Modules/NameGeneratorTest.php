<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Modules\NameGenerator\Name;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NameGeneratorTest extends TestCase
{
    public function testNameHasThePrefixAndTheLength(): void
    {
        foreach (['', 'tok_', 'user:5-', 'v1.2.', 'zdjęcie '] as $prefix) {
            self::assertMatchesRegularExpression('/^' . \preg_quote($prefix, '/') . '[A-Za-z0-9]{12}$/D', new Name()->generate(12, $prefix));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsInPrefixes(): iterable
    {
        yield 'folder above' => ['../../'];
        yield 'folder above on Windows' => ['..\\'];
        yield 'root' => ['/etc/'];
        yield 'folder' => ['a/b'];
        yield 'disk' => ['C:\\'];
        yield 'two dots' => ['a..'];
        yield 'zero byte' => ["a\0"];
        yield 'line break' => ["a\n"];
    }

    #[DataProvider('pathsInPrefixes')]
    public function testPrefixCannotLeadToAnotherFolder(string $prefix): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Name()->generate(16, $prefix);
    }
}
