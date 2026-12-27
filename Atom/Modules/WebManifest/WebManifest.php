<?php

declare(strict_types=1);

namespace Atom\Modules\WebManifest;

use Atom\Atom;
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
        $settings = $app->config->get('app')['webManifest'] ?? [];
        $path = $app->resourcesPath->all()['webManifest'];
        if (empty($settings['on']) || empty($settings['autoSave']) || $app->isMicroserviceMode() || \file_exists($path)) {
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

        return $this->manifest = new WebAppManifest([
            'name' => $config['name'],
            'short_name' => $config['name'],
            'start_url' => $config['uri'],
            'theme_color' => $config['webManifest']['colorTheme'],
            'background_color' => $config['webManifest']['backgroundColor'],
            'description' => $config['head']['description'],
            'lang' => $config['locale'],
        ]);
    }
}
