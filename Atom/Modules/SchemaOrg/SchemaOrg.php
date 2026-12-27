<?php

declare(strict_types=1);

namespace Atom\Modules\SchemaOrg;

use Atom\Atom;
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
        $config = $app->config->get('app');
        if (empty($config['scheme']['on'])) {
            return;
        }

        $app->scheme = SchemeGenerate::autoGenerate($config['scheme'], (object) [
            'title' => $config['name'],
            'uri' => $config['uri'],
            'lang' => $config['locale'],
            'image' => $app->webResourcesPath->all()['resources'],
        ]);
    }
}
