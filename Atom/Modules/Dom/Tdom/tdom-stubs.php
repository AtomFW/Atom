<?php
declare(strict_types=1);

/**
 * Tdom - Modern HTML DOM Parser for PHP 8.5+
 * 
 * IDE Helper / Autocomplete Stubs
 * This file provides complete PHPDoc documentation and method signatures for PhpStorm, VS Code, and other IDEs.
 * Do not require this file in production runtime.
 * 
 * @author Timonix <t.ch@timonix.pl>
 * @link   http://tdom.timonix.pl
 */

namespace Tdom;

use Dom\HTMLDocument;
use Dom\XPath;
use Dom\Element;
use Dom\Node;
use Dom\Text;
/**
 * Tdom Library
 * Author: Timonix
 * Website: http://tdom.timonix.pl
 * 
 * All rights reserved. The code is the property of the author.
 * Modification of the source code is strictly prohibited.
 *
 * Class TCssToXPath
 * 
 * Runs CSS and XPath selectors. Common CSS selectors go straight to the CSS engine built into PHP,
 * the others (e.g. ":contains") are converted to XPath using Tdom\Component\CssSelector.
 */
class TCssToXPath
{
    public static bool $enableCache = true;
    /**
     * Converts a CSS selector to an XPath expression.
     * If the selector is already an XPath expression (starts with /, ./ or an opening parenthesis), it returns it as is.
     * Caches converted XPath expressions for maximum performance when $enableCache is true.
     * 
     * @param string $selector CSS or XPath selector
     * @return string|null Returns converted XPath or null if the selector is invalid/unsupported
     */
    public static function convert(string $selector): ?string
    {
    }
    /**
     * Runs a CSS or XPath selector and returns the matching elements in document order, keyed by spl_object_id.
     *
     * @internal
     * @param string $selector CSS or XPath selector
     * @param TDocument $document
     * @param Element|null $context Search only inside this element (null = the whole document)
     * @return array<int, Element>
     * @throws \InvalidArgumentException When the selector is invalid and TDocument::$strictSelectors is enabled
     */
    public static function select(string $selector, TDocument $document, ?Element $context = null): array
    {
    }
    /**
     * Returns only the first match (or an empty array) without looking through the rest of the page.
     * Returns null when the selector needs the full search done by select().
     *
     * @internal
     * @return array<int, Element>|null
     */
    public static function selectFirst(string $selector, TDocument $document, ?Element $context = null): ?array
    {
    }
    /**
     * Returns the nearest element matching the selector, starting from the given one and going up.
     *
     * @internal
     */
    public static function closest(string $selector, TDocument $document, Element $element): ?Element
    {
    }
    /**
     * Enables or disables CSS selector caching.
     */
    public static function enableCache(bool $enable = true): void
    {
    }
    /**
     * Checks whether CSS selector caching is currently enabled.
     */
    public static function isCacheEnabled(): bool
    {
    }
    /**
     * Clears all cached CSS selector to XPath conversions.
     */
    public static function clearCache(): void
    {
    }
}
/**
 * Tdom Library
 * Author: Timonix
 * Website: http://tdom.timonix.pl
 * 
 * All rights reserved. The code is the property of the author.
 * Modification of the source code is strictly prohibited.
 *
 * Class UrlHelper
 *
 * Reads and changes addresses in HTML attributes.
 *
 * @internal
 */
final class UrlHelper
{
    /** Attributes with one address. */
    public const ATTRIBUTES = ['href', 'src', 'poster', 'action', 'formaction', 'cite', 'data', 'background', 'longdesc'];
    /** Attributes with many addresses, e.g. "a.jpg 1x, b.jpg 2x". */
    public const LIST_ATTRIBUTES = ['srcset', 'imagesrcset'];
    /**
     * Zwraca adres bez zbędnych znaków lub null, gdy jego schemat jest niedozwolony (np. "javascript:").
     * Adres względny jest zawsze dozwolony.
     *
     * @param list<string> $schemes
     */
    public static function safe(string $url, array $schemes, bool $allowDataImage = false): ?string
    {
    }
    /**
     * Zmienia każdy adres w atrybucie srcset. Adres, dla którego funkcja zwróci null, znika z listy.
     *
     * @param callable(string): ?string $change
     */
    public static function mapList(string $value, callable $change): string
    {
    }
    /**
     * Zamienia adresy względne na pełne, w podanym elemencie i wszystkich w środku.
     *
     * @throws \InvalidArgumentException When $pageUrl is not a full address
     */
    public static function makeAbsolute(HTMLDocument|Element $root, string $pageUrl): void
    {
    }
}
/**
 * Tdom Library
 * Author: Timonix
 * Website: http://tdom.timonix.pl
 * 
 * All rights reserved. The code is the property of the author.
 * Modification of the source code is strictly prohibited.
 *
 * Class EncodingDetector
 *
 * Guesses the encoding of a page that does not declare it. Each encoding is tried on a sample of the text,
 * and the one that gives letters typical of a real language wins.
 */
final class EncodingDetector
{
    /**
     * Returns the most likely encoding, or null when the page is in UTF-8 or nothing fits.
     */
    public static function detect(string $html): ?string
    {
    }
    /**
     * Returns the standard name of an encoding, or null when the HTML parser does not know it.
     *
     * @internal
     */
    public static function canonicalName(string $name): ?string
    {
    }
}
/**
 * Tdom Library
 * Author: Timonix
 * Website: http://tdom.timonix.pl
 * 
 * All rights reserved. The code is the property of the author.
 * Modification of the source code is strictly prohibited.
 *
 * Class HtmlSanitizer
 *
 * Makes third-party HTML safe to display: only the listed tags, attributes and link schemes are left.
 */
final class HtmlSanitizer
{
    /** Tags and their attributes left by default; "*" lists attributes allowed in every tag. */
    public const DEFAULT_ALLOWED = ['*' => ['title', 'lang', 'dir'], 'a' => ['href'], 'img' => ['src', 'alt', 'width', 'height', 'loading'], 'blockquote' => ['cite'], 'q' => ['cite'], 'del' => ['cite', 'datetime'], 'ins' => ['cite', 'datetime'], 'time' => ['datetime'], 'ol' => ['start', 'reversed', 'type'], 'li' => ['value'], 'col' => ['span'], 'colgroup' => ['span'], 'td' => ['colspan', 'rowspan'], 'th' => ['colspan', 'rowspan', 'scope'], 'details' => ['open'], 'abbr', 'address', 'article', 'aside', 'b', 'bdi', 'bdo', 'big', 'br', 'caption', 'center', 'cite', 'code', 'dd', 'dfn', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup', 'hr', 'i', 'kbd', 'main', 'mark', 'nav', 'p', 'pre', 'rp', 'rt', 'ruby', 's', 'samp', 'section', 'small', 'span', 'strike', 'strong', 'sub', 'summary', 'sup', 'table', 'tbody', 'tfoot', 'thead', 'tr', 'tt', 'u', 'ul', 'var', 'wbr'];
    /** @var list<string> Schemes allowed in links and images. Relative addresses are always allowed. */
    public static array $linkSchemes = ['http', 'https', 'mailto', 'tel'];
    /**
     * Returns a safe version of an HTML fragment.
     *
     * @param array<int|string, string|list<string>>|null $allowed E.g. ['p', 'b', 'a' => ['href']]; null = DEFAULT_ALLOWED
     */
    public static function clean(string $html, ?array $allowed = null): string
    {
    }
    /**
     * Cleans the whole document or an element with everything inside. The element itself stays, even if its tag is not allowed.
     *
     * @internal Use TDocument::sanitize() or TElement::sanitize(), which also clear cached results
     * @param array<int|string, string|list<string>>|null $allowed
     */
    public static function sanitize(HTMLDocument|Element $root, ?array $allowed = null): void
    {
    }
}
/**
 * Converts HTML DOM nodes to Markdown format.
 *
 * Text such as "<img onerror=...>" stays plain text after the Markdown is rendered back to HTML,
 * and links with a scheme outside $linkSchemes (e.g. "javascript:") are reduced to their text.
 */
class MarkdownConverter
{
    /** Whether elements invisible on the page (hidden, display:none, visibility:hidden, <template>) are left out. */
    public static bool $skipHidden = true;
    /** @var list<string> Schemes allowed in links. Relative addresses are always allowed. */
    public static array $linkSchemes = ['http', 'https', 'mailto', 'tel', 'sms', 'ftp', 'ftps', 'sftp', 'geo', 'magnet'];
    public static function convert(Node $node): string
    {
    }
}
/**
 * Tdom Library
 * Author: Timonix
 * Website: http://tdom.timonix.pl
 * 
 * All rights reserved. The code is the property of the author.
 * Modification of the source code is strictly prohibited.
 *
 * Class HtmlSerializer
 * 
 * Writes a document or an element as HTML5.
 * 
 * Elementy w Tdom nie mają przestrzeni nazw (dzięki temu działa XPath "//div"), a natywny saveHtml()
 * zapisuje takie elementy jak XML: "<br></br>", a w skryptach "&lt;" zamiast "<". Po ponownym wczytaniu
 * byłyby z tego dwa <br> i niedziałający skrypt, dlatego poprawiamy tu gotowy tekst.
 * 
 * @internal
 */
final class HtmlSerializer
{
    /**
     * Returns the document or the element (with its own tag) as HTML.
     */
    public static function serialize(HTMLDocument|Element $node, string $charset = 'UTF-8'): string
    {
    }
    /**
     * Returns the content of the element, without its own tag.
     */
    public static function inner(Element $element): string
    {
    }
}
/**
 * Tdom Library
 * Author: Timonix
 * Website: http://tdom.timonix.pl
 * 
 * All rights reserved. The code is the property of the author.
 * Modification of the source code is strictly prohibited.
 *
 * Class TNodeList
 * 
 * Represents a collection of TElement objects.
 * Mimics jQuery collection, allowing array-like access and iteration.
 */
class TNodeList implements \IteratorAggregate, \Countable, \ArrayAccess
{
    /**
     * @param TElement[] $elements
     */
    public function __construct(array $elements = [])
    {
    }
    /**
     * Gets the first element in the collection.
     * 
     * @return TElement|null
     */
    public function first(): ?TElement
    {
    }
    /**
     * Gets the last element in the collection.
     * 
     * @return TElement|null
     */
    public function last(): ?TElement
    {
    }
    /**
     * Iterates over each element and applies a callback.
     * 
     * @param callable $callback function(TElement $element, int $index)
     * @return $this
     */
    public function each(callable $callback): self
    {
    }
    /**
     * Returns the results of a callback called for each element.
     * 
     * @param callable $callback function(TElement $element, int $index)
     * @return list<mixed>
     */
    public function map(callable $callback): array
    {
    }
    /**
     * Returns only the elements that match a selector or for which the callback returns true.
     * 
     * @param string|callable $condition CSS or XPath selector, or function(TElement $element, int $index): bool
     * @return self
     */
    public function filter(string|callable $condition): self
    {
    }
    /**
     * Returns the elements without the ones that match. The opposite of filter().
     * 
     * @param string|callable|TElement $condition Selector, function(TElement $element, int $index): bool, or an element to leave out
     * @return self
     */
    public function not(string|callable|TElement $condition): self
    {
    }
    /**
     * Returns a list with only the element at the given position; a negative one counts from the end.
     * 
     * @param int $index
     * @return self Empty when there is no such element
     */
    public function eq(int $index): self
    {
    }
    /**
     * Returns elements from position $start up to, but not including, $end. Negative positions count from the end.
     * 
     * @param int $start
     * @param int|null $end Position, not a length as in array_slice(); null = to the end
     * @return self
     */
    public function slice(int $start, ?int $end = null): self
    {
    }
    /**
     * Returns the parents of all elements, each of them only once.
     * 
     * @param string|null $selector Only the matching ones
     * @return self
     */
    public function parent(?string $selector = null): self
    {
    }
    /**
     * Finds elements inside every element of the collection, each of them only once.
     * 
     * @param string $selector CSS or XPath selector
     * @return self
     */
    public function find(string $selector): self
    {
    }
    /**
     * Gets an attribute of the first element or sets it on all elements.
     * 
     * @param string $name
     * @param string|null $value
     * @return string|null|$this
     */
    public function attr(string $name, ?string $value = null)
    {
    }
    /**
     * Removes an attribute from all elements.
     * 
     * @return $this
     */
    public function removeAttr(string $name): self
    {
    }
    /**
     * Adds a class to all elements.
     * 
     * @param string $className One or more classes separated by spaces
     * @return $this
     */
    public function addClass(string $className): self
    {
    }
    /**
     * Removes a class from all elements.
     * 
     * @param string $className One or more classes separated by spaces
     * @return $this
     */
    public function removeClass(string $className): self
    {
    }
    /**
     * Gets the text of all elements.
     * 
     * @param string $separator Text put between the elements
     * @return string
     */
    public function text(string $separator = ''): string
    {
    }
    /**
     * Removes all elements from the document.
     * 
     * @return $this
     */
    public function remove(): self
    {
    }
    public function getIterator(): \Traversable
    {
    }
    public function count(): int
    {
    }
    public function offsetExists(mixed $offset): bool
    {
    }
    public function offsetGet(mixed $offset): mixed
    {
    }
    public function offsetSet(mixed $offset, mixed $value): void
    {
    }
    public function offsetUnset(mixed $offset): void
    {
    }
}
/**
 * Tdom Library
 * Author: Timonix
 * Website: http://tdom.timonix.pl
 * 
 * All rights reserved. The code is the property of the author.
 * Modification of the source code is strictly prohibited.
 *
 * Class TElement
 * 
 * Represents an HTML element node.
 * Provides a jQuery-like API and property access.
 */
class TElement
{
    /**
     * @param Element $node The native DOM element
     * @param TDocument $document The parent document wrapper
     */
    public function __construct(Element $node, TDocument $document)
    {
    }
    /**
     * Gets the native node.
     * 
     * @return Element
     */
    public function getNode(): Element
    {
    }
    /**
     * Finds elements within this element using a CSS or XPath selector.
     * The element itself is never part of the result.
     * 
     * @param string $selector
     * @return TNodeList
     */
    public function finder(string $selector): TNodeList
    {
    }
    /**
     * Alias for finder() supporting index parameter.
     * 
     * @param string $selector
     * @param int|null $idx
     * @return TNodeList|TElement|null
     */
    public function find(string $selector, ?int $idx = null)
    {
    }
    /**
     * Traverses up the DOM tree to find the first ancestor matching the selector.
     * Includes the current element itself in the search.
     * 
     * @param string $selector
     * @return TElement|null
     */
    public function closest(string $selector): ?TElement
    {
    }
    /**
     * Checks whether this element matches a CSS or XPath selector.
     * 
     * @param string $selector
     * @return bool
     */
    public function is(string $selector): bool
    {
    }
    /**
     * Gets or sets an attribute.
     * 
     * @param string $name
     * @param string|null $value
     * @return string|null|$this
     */
    public function attr(string $name, ?string $value = null)
    {
    }
    /**
     * Removes an attribute.
     * 
     * @param string $name
     * @return $this
     */
    public function removeAttr(string $name): self
    {
    }
    /**
     * Gets or sets a data-* attribute. The name may be written as in JavaScript: data('userId') is data-user-id.
     * 
     * @param string|null $name Null returns all of them, e.g. ['userId' => '5']
     * @param string|null $value
     * @return array<string, string>|string|null|$this
     */
    public function data(?string $name = null, ?string $value = null)
    {
    }
    /**
     * Checks if the element has a specific class.
     * 
     * @param string $className
     * @return bool
     */
    public function hasClass(string $className): bool
    {
    }
    /**
     * Adds a class to the element.
     * 
     * @param string $className One or more classes separated by spaces
     * @return $this
     */
    public function addClass(string $className): self
    {
    }
    /**
     * Removes a class from the element.
     * 
     * @param string $className One or more classes separated by spaces
     * @return $this
     */
    public function removeClass(string $className): self
    {
    }
    /**
     * Gets or sets the value of form elements (input, select, textarea).
     * For <select> it is the value of the chosen option (the first one when multiple are selected).
     * 
     * @param string|null $value
     * @return string|null|$this
     */
    public function val(?string $value = null)
    {
    }
    /**
     * Gets the plain text content of the element.
     * 
     * @return string
     */
    public function text(): string
    {
    }
    /**
     * Gets or sets the inner HTML.
     * 
     * @param string|null $html
     * @return string|$this
     */
    public function html(?string $html = null)
    {
    }
    /**
     * DOM Traversal
     */
    /**
     * Gets the parent element.
     * 
     * @return TElement|null
     */
    public function parent(): ?TElement
    {
    }
    /**
     * Gets the children elements.
     * 
     * @param int $idx Index of the child to return. If -1, returns a TNodeList of all children.
     * @return TNodeList|TElement|null
     */
    public function children(int $idx = -1)
    {
    }
    /**
     * Gets the next sibling element.
     * 
     * @return TElement|null
     */
    public function next(): ?TElement
    {
    }
    /**
     * Gets the previous sibling element.
     * 
     * @return TElement|null
     */
    public function prev(): ?TElement
    {
    }
    /**
     * Gets all following siblings.
     * 
     * @param string|null $selector Only the matching ones
     * @return TNodeList
     */
    public function nextAll(?string $selector = null): TNodeList
    {
    }
    /**
     * Gets all preceding siblings, the nearest one first.
     * 
     * @param string|null $selector Only the matching ones
     * @return TNodeList
     */
    public function prevAll(?string $selector = null): TNodeList
    {
    }
    /**
     * Gets all sibling elements.
     * 
     * @return TNodeList
     */
    public function siblings(): TNodeList
    {
    }
    /**
     * Appends HTML or an element to the end of this element's children.
     * 
     * @param string|TElement $el
     * @return self
     */
    public function append(string|TElement $el): self
    {
    }
    /**
     * Prepends HTML or an element to the beginning of this element's children.
     * 
     * @param string|TElement $el
     * @return self
     */
    public function prepend(string|TElement $el): self
    {
    }
    /**
     * Inserts HTML or an element immediately after this element.
     * 
     * @param string|TElement $el
     * @return self
     */
    public function after(string|TElement $el): self
    {
    }
    /**
     * Inserts HTML or an element immediately before this element.
     * 
     * @param string|TElement $el
     * @return self
     */
    public function before(string|TElement $el): self
    {
    }
    /**
     * Puts HTML or another element in place of this element.
     * 
     * @param string|TElement $el
     * @return self This element, no longer in the document
     */
    public function replaceWith(string|TElement $el): self
    {
    }
    /**
     * Wraps this element in the given HTML, e.g. '<div class="box"></div>'. With nested tags it goes into the innermost one.
     * 
     * @param string|TElement $wrapper HTML or an element to copy
     * @return self
     */
    public function wrap(string|TElement $wrapper): self
    {
    }
    /**
     * Returns a copy of this element with everything inside. The copy is not in the document until you insert it.
     * 
     * @return TElement
     */
    public function clone(): TElement
    {
    }
    /**
     * Removes the content of this element.
     * 
     * @return self
     */
    public function empty(): self
    {
    }
    /**
     * Removes this element from the DOM tree.
     * 
     * @return void
     */
    public function remove(): void
    {
    }
    /**
     * Magic property getters.
     */
    public function __get(string $name)
    {
    }
    public function __set(string $name, $value)
    {
    }
    public function __isset(string $name): bool
    {
    }
    /**
     * Clears internal references.
     * 
     * @return void
     */
    public function clear(): void
    {
    }
    /**
     * Dumps the HTML tree structure of this element.
     * 
     * @param bool $show_attr
     * @return void
     */
    public function dump(bool $show_attr = true): void
    {
    }
    /**
     * Leaves only safe tags, attributes and links inside this element. The element itself stays, without unsafe attributes.
     * 
     * @param array<int|string, string|list<string>>|null $allowed E.g. ['p', 'b', 'a' => ['href']]; null = HtmlSanitizer::DEFAULT_ALLOWED
     * @return self
     */
    public function sanitize(?array $allowed = null): self
    {
    }
    /**
     * Changes relative addresses in this element to full ones. See TDocument::absoluteUrls().
     * 
     * @param string $pageUrl Address the page was downloaded from
     * @return self
     */
    public function absoluteUrls(string $pageUrl): self
    {
    }
    /**
     * Converts the element's content to Markdown format.
     * 
     * @return string
     */
    public function toMarkdown(): string
    {
    }
}
/**
 * Tdom Library
 * Author: Timonix
 * Website: http://tdom.timonix.pl
 * 
 * All rights reserved. The code is the property of the author.
 * Modification of the source code is strictly prohibited.
 *
 * Class TDocument
 * 
 * Main entry point for the Tdom library.
 * Wraps PHP 8.5+ Dom\HTMLDocument and provides easy traversal and loading methods.
 */
class TDocument
{
    public const HEAD_NOSCRIPT_NONE = 'none';
    public const HEAD_NOSCRIPT_EXTRACT = 'extract';
    public const HEAD_NOSCRIPT_REMOVE = 'remove';
    /**
     * Strategia obsługi znaczników <noscript> w sekcji <head>:
     * - HEAD_NOSCRIPT_REMOVE: domyślnie usuwa <noscript> z sekcji <head> (zabezpieczając wciągnięte i wypchnięte title/meta/link)
     * - HEAD_NOSCRIPT_EXTRACT: wyciąga <title> oraz <meta> wciągnięte do <noscript> w <head> jako rodzeństwo
     * - HEAD_NOSCRIPT_NONE: wyłączone (zachowanie natywne parsera HTML5)
     */
    public static string $headNoscriptPolicy = self::HEAD_NOSCRIPT_REMOVE;
    /**
     * Czy polityka ma działać wyłącznie w środowisku Linux.
     * Domyślnie false (bezpieczne sprawdzenie działa na każdym systemie operacyjnym).
     */
    public static bool $headNoscriptLinuxOnly = false;
    /**
     * Czy błędny lub nieobsługiwany selektor ma zgłaszać \InvalidArgumentException.
     * Domyślnie false: taki selektor po prostu niczego nie znajduje.
     */
    public static bool $strictSelectors = false;
    /**
     * Czy zgadywać kodowanie strony, która go nie podaje i nie jest w UTF-8 (patrz EncodingDetector).
     */
    public static bool $detectEncoding = true;
    public static bool $enableQueryCache = true;
    public function __construct()
    {
    }
    /**
     * Loads HTML string into the document.
     * Uses PHP 8.5 native HTML5 parsing which automatically fixes and normalizes HTML.
     * 
     * @param string $html
     * @param int $options Libxml options (default ignores warnings/errors for malformed HTML)
     * @param string|null $overrideEncoding Explicit encoding override (e.g. 'Shift_JIS', 'ISO-8859-1')
     * @return $this
     */
    public function loadHtml(string $html, int $options = LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS, ?string $overrideEncoding = null): self
    {
    }
    /**
     * Loads HTML from a file.
     * 
     * @param string $path
     * @param int $options
     * @param string|null $overrideEncoding Explicit encoding override (e.g. 'Shift_JIS', 'ISO-8859-1')
     * @return $this
     */
    public function loadFile(string $path, int $options = LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS, ?string $overrideEncoding = null): self
    {
    }
    /**
     * Returns the detected or overridden character encoding of the document.
     * 
     * @return string|null
     */
    public function getEncoding(): ?string
    {
    }
    /**
     * Enables or disables the query result cache for this document.
     */
    public function enableQueryCache(bool $enable = true): self
    {
    }
    /**
     * Checks if the query result cache is currently active.
     */
    public function isQueryCacheEnabled(): bool
    {
    }
    /**
     * Invalidates all cached query results and closest selector matches.
     * Called automatically when the DOM tree or element attributes/classes are modified.
     * Call it yourself after changing nodes obtained from getNativeDocument() or TElement::getNode().
     */
    public function invalidateQueryCache(): void
    {
    }
    /**
     * Clears query results cache. Alias for invalidateQueryCache().
     */
    public function clearQueryCache(): self
    {
    }
    /**
     * Returns the number of cached query selectors.
     */
    public function getQueryCacheCount(): int
    {
    }
    /**
     * Retrieves cached query elements if available.
     * 
     * @internal
     * @param string $selector
     * @param Element|null $context Element searched in (null = the whole document)
     * @return array<int, TElement>|null
     */
    public function getCachedQueryResult(string $selector, ?Element $context = null): ?array
    {
    }
    /**
     * Stores query result in cache.
     * 
     * @internal
     * @param string $selector
     * @param array<int, TElement> $elements
     * @param Element|null $context Element searched in (null = the whole document)
     */
    public function saveToQueryCache(string $selector, array $elements, ?Element $context = null): void
    {
    }
    /**
     * Returns the cached XPath instance for this document, creating it if needed.
     * 
     * @return XPath
     */
    public function getXPath(): XPath
    {
    }
    /**
     * Finds elements in the entire document matching the selector.
     * 
     * @param string $selector CSS or XPath selector
     * @return TNodeList
     */
    public function finder(string $selector): TNodeList
    {
    }
    /**
     * Alias for finder() supporting index parameter.
     * Utilizes Level 4 Query Cache to return results instantly on repeated selector queries.
     * 
     * @param string $selector
     * @param int|null $idx
     * @return TNodeList|TElement|null
     */
    public function find(string $selector, ?int $idx = null)
    {
    }
    /**
     * Wspólne szukanie dla TDocument::find() i TElement::find().
     * 
     * @internal
     * @param Element|null $context Element searched in (null = the whole document)
     * @param string $selector
     * @param int|null $idx
     * @return TNodeList|TElement|null
     */
    public function findIn(?Element $context, string $selector, ?int $idx = null): TNodeList|TElement|null
    {
    }
    /**
     * Returns the native HTMLDocument instance.
     * 
     * @return HTMLDocument
     */
    public function getNativeDocument(): HTMLDocument
    {
    }
    /**
     * Gets a cached set of elements matching a selector, keyed by spl_object_id.
     * Used internally by closest() for selectors that describe more than one element, e.g. "div > p".
     * 
     * @param string $selector
     * @return array<int, Element>
     */
    public function getSelectorMatches(string $selector): array
    {
    }
    /**
     * Clears the internal document to free memory.
     * Note: In Tdom this is mostly for compatibility, as PHP 8.5 C++ DOM handles memory efficiently without circular leaks.
     * 
     * @return void
     */
    public function clear(): void
    {
    }
    /**
     * Enables or disables CSS selector and XPath caching.
     */
    public static function enableCache(bool $enable = true): void
    {
    }
    /**
     * Checks whether caching is currently enabled.
     */
    public static function isCacheEnabled(): bool
    {
    }
    /**
     * Clears all cached CSS selector expressions.
     */
    public static function clearCache(): void
    {
    }
    /**
     * Dumps the HTML tree structure for debugging.
     * 
     * @param bool $show_attr
     * @return void
     */
    public function dump(bool $show_attr = true): void
    {
    }
    /**
     * Returns the whole document as HTML, in the encoding of the document.
     * Use it instead of getNativeDocument()->saveHtml(), which writes "<br></br>" and escapes the content of scripts.
     * 
     * @return string
     */
    public function toHtml(): string
    {
    }
    /**
     * Leaves only safe tags, attributes and links, so that third-party HTML can be displayed on a page.
     * In <head> only the title and the charset are left.
     * 
     * @param array<int|string, string|list<string>>|null $allowed E.g. ['p', 'b', 'a' => ['href']]; null = HtmlSanitizer::DEFAULT_ALLOWED
     * @return $this
     */
    public function sanitize(?array $allowed = null): self
    {
    }
    /**
     * Changes relative addresses of links, images etc. to full ones. Links to a place on the same page ("#x") stay as they are.
     * 
     * @param string $pageUrl Address the page was downloaded from
     * @return $this
     * @throws \InvalidArgumentException When $pageUrl is not a full address
     */
    public function absoluteUrls(string $pageUrl): self
    {
    }
    /**
     * Converts the document to Markdown format.
     * 
     * @return string
     */
    public function toMarkdown(): string
    {
    }
    /**
     * Usuwa znaczniki <noscript> z sekcji <head> na poziomie surowego ciągu HTML przed parsowaniem.
     * Zapobiega to przedwczesnemu zamknięciu sekcji <head> przez parser HTML5 (PHP 8.5+)
     * w przypadku, gdy <noscript> w sekcji nagłówka zawiera tekst lub elementy blokowe (specyfikacja WHATWG HTML5).
     * Ewentualne dozwolone w specyfikacji HTML5 znaczniki nagłówkowe (<link>, <meta>, <style>, <title>)
     * znajdujące się wewnątrz <noscript> są bezpiecznie rozpakowywane i zachowywane w <head>.
     * Znaczniki <noscript> znajdujące się w sekcji <body> pozostają nienaruszone.
     *
     * @param string $html
     * @return string
     */
    public static function filterHeadNoscriptPreParse(string $html): string
    {
    }
    /**
     * Przywraca znaczniki <title> oraz wiodące <meta>, które z powodu błędnej zawartości w <head>
     * (np. tekstu lub tagów blokowych) zostały przez parser HTML5 wypchnięte
     * do sekcji <body> wskutek przedwczesnego zamknięcia <head>.
     * 
     * @return $this
     */
    public function rescueDisplacedHeadElementsFromBody(): self
    {
    }
    /**
     * Wyciąga znaczniki <title> oraz <meta>, które
     * zostały umieszczone wewnątrz <noscript> w sekcji <head>, i przenosi je jako rodzeństwo za <noscript>.
     * Pozostałe tagi (np. <link>, <style>) wewnątrz <noscript> pozostają nienaruszone.
     * 
     * @return $this
     */
    public function extractHeadNoscriptDisplacedTags(): self
    {
    }
    /**
     * Usuwa wszystkie elementy <noscript> z sekcji <head>.
     * Przed usunięciem zabezpiecza i wyciąga ewentualnie wciągnięte znaczniki <title>, <meta>, <link> oraz <style>.
     * 
     * @return $this
     */
    public function removeHeadNoscript(): self
    {
    }
}
