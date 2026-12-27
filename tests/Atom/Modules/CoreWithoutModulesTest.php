<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every module may be turned off or removed, so the core must not name any of them.
 */
final class CoreWithoutModulesTest extends TestCase
{
    public function testCoreDoesNotUseClassesOfModules(): void
    {
        $core = \dirname(__DIR__, 3) . '/Atom';
        $modules = \array_map(\basename(...), \glob($core . '/Modules/*', \GLOB_ONLYDIR) ?: []);
        $names = \implode('|', \array_diff($modules, ['Contract', 'Exception']));
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($core, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = \str_replace('\\', '/', $file->getPathname());
            if ($file->getExtension() !== 'php' || \str_starts_with($path, \str_replace('\\', '/', $core) . '/Modules/')) {
                continue;
            }
            foreach (\token_get_all((string) \file_get_contents($path)) as $token) {
                $isName = \is_array($token) && \in_array($token[0], [\T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true);
                if ($isName && \preg_match("/^\\\\?Atom\\\\Modules\\\\(?:{$names})\\\\/", $token[1]) === 1) {
                    $found[] = "{$path}:{$token[2]} {$token[1]}";
                }
            }
        }

        self::assertNotSame('', $names);
        self::assertSame([], $found);
    }
}
