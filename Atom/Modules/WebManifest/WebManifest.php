<?php

declare(strict_types=1);

namespace Atom\Modules\WebManifest;

use Atom\Atom;
use Atom\Config\Settings;
use Atom\Modules\Contract\Module;
use Atom\Modules\Contract\PageModuleInterface;
use Override;

/**
 * File `manifest.json`, thanks to which the browser can install the page as an application.
 *
 *     atom_module(WebManifest::class)->manifest()->toArray();
 *
 * Settings are in the section `webManifest` of `config/app.php`. With `autoSave` a missing file is created at the start.
 */
final class WebManifest extends Module implements PageModuleInterface
{
    private ?WebAppManifest $manifest = null;

    #[Override]
    public function preparePage(Atom $app): void
    {
        $settings = Settings::of($app->config->get('app'))->section('webManifest');
        $path = $app->resourcesPath->all()['webManifest'];
        if (!$settings->bool('on') || !$settings->bool('autoSave') || $app->isMicroserviceMode() || \file_exists($path)) {
            return;
        }

        $manifest = $this->manifest($app);
        if ($app->runtime->canReturnResponseAndContinue()) {
            $app->afterResponse(static fn() => $manifest->saveToFile($path), name: 'web_manifest.save');
        } else {
            $manifest->saveToFile($path);
        }
    }

    public function manifest(?Atom $app = null): WebAppManifest
    {
        if ($this->manifest !== null) {
            return $this->manifest;
        }

        $config = ($app ?? Atom::$app)->config->get('app');
        $look = Settings::of($config)->section('webManifest')->all();
        $head = Settings::of($config)->section('head')->all();

        return $this->manifest = new WebAppManifest([
            'name' => $config['name'],
            'short_name' => $config['name'],
            'start_url' => $config['uri'],
            'theme_color' => $look['colorTheme'] ?? null,
            'background_color' => $look['backgroundColor'] ?? null,
            'description' => $head['description'] ?? null,
            'lang' => $config['locale'],
        ]);
    }
}
