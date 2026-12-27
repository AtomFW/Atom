<?php

declare(strict_types=1);

namespace Atom\Modules\Shrink;

use Atom\Atom;
use Atom\Modules\Contract\Module;
use Atom\Modules\Contract\PageModuleInterface;
use Atom\Terminal\Terminal;
use Override;

/**
 * Smaller CSS and JavaScript files.
 *
 *     php atom.php minify
 *     $css = atom_module(Shrink::class)->minifier()->css($path);
 *
 * With `APP_SHRINK_AUTO_MINIFY=true` the files are made again at every start of the application.
 */
final class Shrink extends Module implements PageModuleInterface
{
    private ?AssetMinifier $minifier = null;

    #[Override]
    public function preparePage(Atom $app): void
    {
        $settings = self::settings($app);
        if (!Atom::resolveFlag($settings['autoMinify'] ?? false)) {
            return;
        }

        $paths = $app->resourcesPath->all();
        $minifier = $this->minifier($app);
        $minifier->autoScanCssDir($paths['resourcesCssDirPath']);
        $minifier->autoScanJsDir($paths['resourcesJsDirPath']);
        $minifier->save();
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        $command = new MinifyCommand();

        return $terminal
            ->withCommand('minify', $command->run(...), 'Automatically scan and minify CSS and JS assets with progress bar')
            ->withCommand('shrink', $command->run(...), 'Alias for minify');
    }

    public function minifier(?Atom $app = null): AssetMinifier
    {
        $app ??= Atom::$app;

        return $this->minifier ??= new AssetMinifier($app->log, [...$app->resourcesPath->all(), ...self::settings($app)]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function settings(Atom $app): array
    {
        $settings = $app->config->get('app')['shrink'] ?? [];

        return \is_array($settings) ? $settings : [];
    }
}
