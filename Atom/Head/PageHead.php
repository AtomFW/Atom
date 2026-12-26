<?php

declare(strict_types=1);

namespace Atom\Head;

use Atom\Filter\InputFilter;
use InvalidArgumentException;

/**
 * Tags of `<head>` that belong to one page: puts its title, description and the rest into the tags of the whole site.
 */
final class PageHead
{
    /** What a page may set, in the order used in templates. */
    public const array KEYS = [
        'title' => 'Title in the browser and in search results',
        'description' => 'Text under the title in search results',
        'keywords' => 'Words separated by commas',
        'author' => 'Author of the page',
        'robots' => 'Rules for search engines, such as "noindex"',
        'canonical' => 'Main address of the page',
        'image' => 'Picture shown when somebody shares the page',
        'type' => 'Kind of the page for social media, such as "article"',
    ];

    /** @var list<string> Values that are addresses */
    public const array ADDRESSES = ['canonical', 'image'];

    /** Tags made from every value: `name` of a tag <meta>, `property` of a tag <meta>, or `link`. */
    private const array TAGS = [
        'title' => [['property', 'og:title']],
        'description' => [['name', 'description'], ['property', 'og:description']],
        'keywords' => [['name', 'keywords']],
        'author' => [['name', 'author']],
        'robots' => [['name', 'robots']],
        'canonical' => [['link', 'canonical'], ['property', 'og:url']],
        'image' => [['property', 'og:image']],
        'type' => [['property', 'og:type']],
    ];

    /**
     * @param array<string, mixed> $values
     * @throws InvalidArgumentException When there is no such tag
     */
    public static function assertKeys(array $values): void
    {
        foreach (\array_keys($values) as $key) {
            if (!isset(self::KEYS[$key])) {
                throw new InvalidArgumentException("A page has no \"{$key}\" in its head. It has: " . \implode(', ', \array_keys(self::KEYS)) . '.');
            }
        }
    }

    /**
     * @param string $tags Tags of the whole site made by `HeadGenerate`, or an empty text when there are none
     * @param array<string, string> $values Values under the names from `KEYS`, not escaped
     */
    public static function apply(string $tags, array $values): string
    {
        self::assertKeys($values);

        // In one pass, because a value typed by a visitor may look like a placeholder. Without a value the tags keep only
        // the text of the whole site, so the separator goes away as well.
        $names = \array_flip(HeadGenerate::PLACEHOLDERS);
        $pattern = '/(' . \implode('|', \array_map(static fn(string $one): string => \preg_quote($one, '/'), HeadGenerate::PLACEHOLDERS)) . ')( \S+ )?/';
        $filled = [];
        $tags = (string) \preg_replace_callback($pattern, static function (array $found) use ($names, $values, &$filled): string {
            $key = $names[$found[1]];
            $filled[$key] = true;

            return isset($values[$key]) ? InputFilter::escapeHtml($values[$key]) . ($found[2] ?? '') : '';
        }, $tags);
        $values = \array_diff_key($values, $filled);

        if (isset($values['title'])) {
            $tags = self::put($tags, '~<title\b[^>]*>.*?</title>~s', '<title>' . InputFilter::escapeHtml($values['title']) . '</title>');
        }
        foreach ($values as $key => $value) {
            foreach (self::TAGS[$key] as [$kind, $name]) {
                $isLink = $kind === 'link';
                // Tags for social media are added only to a site that has them.
                if ($kind === 'property' && !\str_contains($tags, 'property="og:') && !\in_array($key, ['image', 'type'], true)) {
                    continue;
                }
                $tags = self::put(
                    $tags,
                    $isLink ? "~<link rel=\"{$name}\"[^>]*>~" : "~<meta {$kind}=\"{$name}\"[^>]*>~",
                    ($isLink ? "<link rel=\"{$name}\" href=\"" : "<meta {$kind}=\"{$name}\" content=\"") . InputFilter::escapeHtml($value) . '">',
                );
            }
        }
        if (isset($values['image'])) {
            // They describe the picture of the whole site.
            $tags = (string) \preg_replace('~<meta property="og:image:(?:width|height)"[^>]*>\n?~', '', $tags);
        }

        return $tags;
    }

    /**
     * Replaces a tag, or adds it when it is missing.
     */
    private static function put(string $tags, string $pattern, string $tag): string
    {
        $count = 0;
        $result = (string) \preg_replace_callback($pattern, static fn(): string => $tag, $tags, 1, $count);

        return $count > 0 ? $result : \rtrim($tags) . "\n" . $tag;
    }
}
