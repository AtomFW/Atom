<?php

declare(strict_types=1);

namespace Tests\Atom\Component\Cache;

use Atom\Component\Cache\CacheMinify;
use PHPUnit\Framework\TestCase;

final class CacheMinifyTest extends TestCase
{
    public function testTextsKeepTheirSpacesAndLineBreaks(): void
    {
        $directory = \sys_get_temp_dir() . '/atom-minify-' . \bin2hex(\random_bytes(4));
        \mkdir($directory);
        $settings = ['text' => "two  spaces\n\tand a 'line'", 'list' => [1, null, 2.5, false]];

        try {
            \file_put_contents($directory . '/app.php', '<?php return ' . \var_export($settings, true) . ';');
            $target = CacheMinify::compileConfigDirectory($directory, $directory . '/out/compiled.php');

            self::assertSame(['app' => $settings], require $target);
            self::assertLessThan(\strlen(\var_export(['app' => $settings], true)) + 40, \filesize($target));
        } finally {
            \array_map(\unlink(...), \glob($directory . '/{,out/}*.php', \GLOB_BRACE) ?: []);
            \rmdir($directory . '/out');
            \rmdir($directory);
        }
    }
}
