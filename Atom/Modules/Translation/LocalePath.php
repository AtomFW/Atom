<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

/**
 * Language in the address: `/en/cart`. The main language has no prefix, so every page has one address in each language.
 */
final readonly class LocalePath
{
    /**
     * @param list<string> $locales The main one first
     * @param string $base Directory of the application in the address, such as `/shop`; empty in the main directory
     */
    public function __construct(
        private array $locales,
        private string $base = '',
    ) {
    }

    /**
     * @return array{locale: string, path: string}|null Language and the address without it; null without a language
     */
    public function read(string $path): ?array
    {
        if (!\str_starts_with($path, $this->base . '/')) {
            return null;
        }
        [$locale, $rest] = [...\explode('/', \substr($path, \strlen($this->base) + 1), 2), ''];

        return \in_array($locale, $this->locales, true)
            // More slashes at the beginning would mean another domain.
            ? ['locale' => $locale, 'path' => $this->base . '/' . \ltrim($rest, '/\\')]
            : null;
    }

    /**
     * Adds a language to an address written without it.
     */
    public function write(string $path, string $locale): string
    {
        $path = '/' . \ltrim($path, '/\\');
        if ($locale === $this->locales[0] || ($this->base !== '' && $path !== $this->base && !\str_starts_with($path, $this->base . '/'))) {
            return $path;
        }
        $rest = \substr($path, \strlen($this->base));

        return "{$this->base}/{$locale}" . ($rest === '/' ? '' : $rest);
    }
}
