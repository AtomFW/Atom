<?php

declare(strict_types=1);

namespace Atom\Modules\Dom;

use Closure;
use Tdom\TDocument;
use Tdom\TElement;

require_once __DIR__ . '/Tdom/tdom.php';

/**
 * HTML parser of Atom: the library Tdom, with looking for an element above and with repairing of HTML.
 *
 *     $dom = new HtmlDocument()->loadHtml($html);
 *     $dom->find('.price', 0)?->text();
 *     $dom->find('a')->attr('rel', 'nofollow');
 *     echo $dom->sanitize()->toHtml();
 *
 * All methods of `Tdom\TDocument`, `TElement` and `TNodeList` are described in `Atom/Modules/Dom/Tdom/tdom-stubs.php`.
 */
final class HtmlDocument extends TDocument
{
    /**
     * Returns the nearest element above that fits, or null. Unlike `closest()` it never returns the start itself.
     *
     * @param TElement|string $start Element, or a selector of it
     * @param string|array<string, string|null>|Closure(TElement): bool|null $matcher Selector, attributes with their values
     *     (null means any value), or a function; without it the parent is returned
     * @param int $startIndex Which of the elements found by the selector is the start
     * @param int|null $maxLevels How many levels up to look
     */
    public function parentMatch(
        TElement|string $start,
        string|array|Closure|null $matcher = null,
        int $startIndex = 0,
        ?int $maxLevels = null,
    ): ?TElement {
        $element = $start instanceof TElement ? $start : self::element($this->find($start, $startIndex));
        $fits = match (true) {
            $matcher === null => static fn(TElement $parent): bool => true,
            $matcher instanceof Closure => $matcher,
            \is_array($matcher) => static fn(TElement $parent): bool => \array_all(
                $matcher,
                static fn(?string $value, string $name): bool => $value === null
                    ? $parent->attr($name) !== null
                    : $parent->attr($name) === $value,
            ),
            default => static fn(TElement $parent): bool => $parent->is($matcher),
        };

        $parent = self::element($element?->parent());
        for ($level = 1; $parent !== null && ($maxLevels === null || $level <= $maxLevels); $level++) {
            if ($fits($parent)) {
                return $parent;
            }
            $parent = self::element($parent->parent());
        }

        return null;
    }

    private static function element(mixed $found): ?TElement
    {
        return $found instanceof TElement ? $found : null;
    }

    /**
     * Repairs HTML, for example closes open tags. It does not remove dangerous code, for that use `sanitize()`.
     *
     * @param array<string, mixed> $options Settings of the PHP extension `tidy`. Without the extension they are not used
     *     and the content of `<body>` is returned.
     */
    public function tidyCleanHtml(string $html, array $options = []): string
    {
        if (!\function_exists('tidy_parse_string')) {
            $content = self::element(new TDocument()->loadHtml($html, overrideEncoding: 'UTF-8')->find('body', 0))?->html();

            return \is_string($content) ? $content : $html;
        }

        $tidy = \tidy_parse_string($html, [
            'clean' => true,
            'show-body-only' => false,
            'wrap' => 0,
            'drop-proprietary-attributes' => false,
            'output-xhtml' => false,
            'indent' => true,
            'indent-spaces' => 2,
            ...$options,
        ], 'UTF8');
        if ($tidy === false) {
            return $html;
        }
        \tidy_clean_repair($tidy);
        $clean = \tidy_get_output($tidy);

        return $clean !== '' ? $clean : $html;
    }
}
