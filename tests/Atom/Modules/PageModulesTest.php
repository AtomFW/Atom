<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Async\RuntimeDetector;
use Atom\Atom;
use Atom\FileSystem\ResourcesPath;
use Atom\FileSystem\WebResourcesPath;
use Atom\Modules\Dom\Dom;
use Atom\Modules\SchemaOrg\SchemaOrg;
use Atom\Modules\Shrink\Shrink;
use Atom\Modules\WebManifest\WebManifest;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Kernel\TestApplication;

/**
 * Modules that prepare something for pages. The paths of files are common for the whole process, so every test has its own.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageModulesTest extends TestCase
{
    use TestApplication;

    private const array SETTINGS = [
        'name' => 'Shop',
        'uri' => 'https://shop.example/',
        'locale' => 'pl',
        'head' => ['description' => 'Flowers'],
        'webManifest' => ['on' => true, 'autoSave' => true, 'colorTheme' => '#112233', 'backgroundColor' => '#445566'],
        'scheme' => ['on' => true, 'iconSvg' => 'svg/favicon.svg'],
    ];

    public function testManifestIsSavedOnceAndNotReplaced(): void
    {
        $app = $this->startPage(['WebManifest']);
        $path = $app->resourcesPath->all()['webManifest'];
        self::assertFileDoesNotExist($path);

        $app->modul->preparePage($app);
        $manifest = \json_decode((string) \file_get_contents($path), true);
        self::assertSame(['Shop', '#112233', 'pl'], [$manifest['name'], $manifest['theme_color'], $manifest['lang']]);
        self::assertSame('Flowers', atom_module(WebManifest::class)->manifest()->toArray()['description']);

        \file_put_contents($path, '{}');
        $app->modul->preparePage($app);
        self::assertSame('{}', \file_get_contents($path));
    }

    public function testManifestIsNotSavedWhenItIsOff(): void
    {
        $app = $this->startPage(['WebManifest'], ['webManifest' => ['on' => true, 'autoSave' => false]]);

        $app->modul->preparePage($app);

        self::assertFileDoesNotExist($app->resourcesPath->all()['webManifest']);
    }

    public function testPageGetsItsDescriptionForSearchEngines(): void
    {
        $app = $this->startPage(['SchemaOrg']);
        $app->modul->preparePage($app);

        self::assertInstanceOf(SchemaOrg::class, atom_module(SchemaOrg::class));
        self::assertStringContainsString('"@type":"WebPage"', $app->scheme);
        self::assertStringContainsString('Shop', $app->scheme);
    }

    public function testStylesAreMadeSmallerAtTheStartOnlyWhenItIsAllowed(): void
    {
        foreach ([false, true] as $isAllowed) {
            $app = $this->startPage(['Shrink'], ['shrink' => ['on' => true, 'autoMinify' => $isAllowed]]);
            $directory = $app->resourcesPath->all()['resourcesCssDirPath'];
            foreach (['resources/css', 'resources/js', 'storage/assets/css', 'storage/assets/js'] as $path) {
                if (!\is_dir($this->appDirectory . '/' . $path)) {
                    \mkdir($this->appDirectory . '/' . $path, recursive: true);
                }
            }
            \file_put_contents($directory . 'site.css', "body {\n    color: #ffffff;\n}\n");
            $app->modul->preparePage($app);

            $made = \glob($this->appDirectory . '/storage/assets/css/*.css') ?: [];
            self::assertCount($isAllowed ? 1 : 0, $made);
        }
        self::assertSame('body{color:#fff}', \trim((string) \file_get_contents($made[0])));
        self::assertStringContainsString('body{color:#fff}', atom_module(Shrink::class)->minifier()->css($directory . 'site.css'));
    }

    public function testDomReadsHtml(): void
    {
        $this->startPage(['Dom']);

        self::assertSame('12', atom_module(Dom::class)->html('<p class="price">12</p>')->find('.price', 0)?->text());
    }

    /**
     * @param list<string> $modules
     * @param array<string, mixed> $settings Changes of `config/app.php`
     */
    private function startPage(array $modules, array $settings = []): Atom
    {
        $settings = [...self::SETTINGS, ...$settings];
        $app = $this->startApplication(null, ['app' => $settings], $modules);
        $app->runtime = RuntimeDetector::detect([], []);
        $app->resourcesPath = new ResourcesPath(\str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $this->appDirectory), $settings['shrink'] ?? []);
        $app->webResourcesPath = new WebResourcesPath($settings['uri'], $settings['shrink'] ?? []);

        return $app;
    }
}
