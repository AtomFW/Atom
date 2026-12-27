<?php

declare(strict_types=1);

namespace Atom\Modules\SchemaOrg;

use Atom\Atom;
use Atom\Config\Settings;
use Atom\Modules\Contract\Module;
use Atom\Modules\Contract\PageModuleInterface;
use Override;

/**
 * Data about the page for search engines (JSON-LD with the words of schema.org).
 *
 *     Atom::$app->scheme = atom_module(SchemaOrg::class)->schema(); // SchemaWrapper
 *
 * A general description of the website is added to every page. Settings are in the section `scheme` of `config/app.php`.
 */
final class SchemaOrg extends Module implements PageModuleInterface
{
    #[Override]
    public function preparePage(Atom $app): void
    {
        $config = Settings::of($app->config->get('app'));
        $scheme = $config->section('scheme');
        if (!$scheme->bool('on')) {
            return;
        }

        $app->scheme = SchemeGenerate::autoGenerate($scheme->all(), (object) [
            'title' => $config->string('name'),
            'uri' => $config->string('uri'),
            'lang' => $config->string('locale'),
            'image' => $app->webResourcesPath->all()['resources'],
        ]);
    }
}
