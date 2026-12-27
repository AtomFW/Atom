<?php

declare(strict_types=1);

namespace Atom\Modules\HtmlCleaner;

use Atom\Modules\Contract\Module;

/**
 * Removes dangerous code from HTML written by visitors: `atom_module(HtmlCleaner::class)->clean($html)`.
 */
final class HtmlCleaner extends Module
{
    private ?HtmlPurifierWrapper $purifier = null;

    public function clean(string $html): string
    {
        return ($this->purifier ??= new HtmlPurifierWrapper())->purify($html);
    }

    /**
     * Cleaner with own rules.
     *
     * @param array<string, mixed> $options Settings of HTML Purifier, such as `HTML.Allowed`
     */
    public function withRules(array $options): HtmlPurifierWrapper
    {
        return new HtmlPurifierWrapper($options);
    }
}
