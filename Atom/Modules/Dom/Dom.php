<?php

declare(strict_types=1);

namespace Atom\Modules\Dom;

use Atom\Modules\Contract\Module;

/**
 * Reading and changing HTML with the library Tdom.
 *
 *     $price = atom_module(Dom::class)->html($page)->find('.price', 0)?->text();
 *
 * The module is off by default, because Tdom has its own license: by setting `MODULE_DOM=true` you accept
 * `Atom/Modules/Dom/Tdom/LICENSE` and agree to follow it.
 */
final class Dom extends Module
{
    public function html(string $html): HtmlDocument
    {
        $document = new HtmlDocument();
        $document->loadHtml($html);

        return $document;
    }
}
