<?php

declare(strict_types=1);

namespace Atom\Modules\SchemaOrg;

use Atom\Config\Settings;

/**
 * Generates Schema.org WebPage JSON-LD metadata safely without undefined property warnings.
 */
final readonly class SchemeGenerate
{
    /**
     * @param array<string, mixed> $option
     */
    public static function autoGenerate(array $option, object $data): string
    {
        $page = Settings::of(\get_object_vars($data));
        $uri = $page->string('uri');
        $imageBase = $page->string('image');
        $iconSuffix = Settings::of($option)->string('iconSvg');
        $lang = $page->string('lang');
        $title = $page->string('title');

        $scheme = SchemaWrapper::webPage()
            ->url($uri)
            ->image($imageBase . $iconSuffix)
            ->inLanguage($lang)
            ->name($title);

        return $scheme->toJsonLd();
    }
}
