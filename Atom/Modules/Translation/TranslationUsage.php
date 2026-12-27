<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use FilesystemIterator;
use InvalidArgumentException;
use PhpToken;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Looks in the code for keys of texts: `t('cart.title')`, `{{t:cart.title}}`, and any other text that looks like a key.
 * A key put together from parts, such as `"status.{$name}"`, counts as a use of all texts with this beginning.
 */
final class TranslationUsage
{
    private const string KEY = '[A-Za-z][A-Za-z0-9_-]{0,63}(?:\.[A-Za-z0-9_-]+)+';
    private const string BEGINNING = '[A-Za-z][A-Za-z0-9_-]{0,63}(?:\.[A-Za-z0-9_-]+)*\.';
    private const array EXTENSIONS = ['php', 'js', 'mjs', 'ts', 'vue', 'html', 'htm', 'twig', 'tsr'];
    private const array SKIPPED = ['vendor', 'node_modules', 'runtime'];
    private const int MAX_BYTES = 2_000_000;

    /** @var array<string, true> Everything that may be a key */
    private array $mentioned = [];

    /** @var array<string, true> */
    private array $beginnings = [];

    /** @var array<string, string> Key certainly asked for => first place */
    private array $asked = [];

    /**
     * @param string $skipped Directory with the texts themselves
     */
    public function __construct(private readonly string $skipped)
    {
    }

    public function readDirectory(string $directory): void
    {
        if (!\is_dir($directory)) {
            throw new InvalidArgumentException("There is no directory {$directory}. Change \"scan\" in config/translation.php.");
        }
        $texts = \realpath($this->skipped);
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            static fn(SplFileInfo $file): bool => $file->isDir()
                ? !\in_array($file->getFilename(), self::SKIPPED, true) && ($texts === false || $file->getRealPath() !== $texts)
                : \in_array(\strtolower($file->getExtension()), self::EXTENSIONS, true) && $file->getSize() <= self::MAX_BYTES,
        ));
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo) {
                $this->readFile($file->getPathname());
            }
        }
    }

    public function readFile(string $file): void
    {
        $code = (string) \file_get_contents($file);
        if (\str_ends_with(\strtolower($file), '.php')) {
            $this->readPhp($code, $file);
        } else {
            $this->readOther($code, $file, 1);
        }
    }

    public function isUsed(string $key): bool
    {
        return isset($this->mentioned[$key])
            || \array_any($this->beginnings, static fn(bool $yes, string $beginning): bool => \str_starts_with($key, $beginning));
    }

    /**
     * @return array<string, string> Key asked for in the code => file with a line
     */
    public function asked(): array
    {
        return $this->asked;
    }

    private function readPhp(string $code, string $file): void
    {
        $tokens = \array_values(\array_filter(
            PhpToken::tokenize($code),
            static fn(PhpToken $token): bool => !$token->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT]),
        ));
        foreach ($tokens as $i => $token) {
            if ($token->is(\T_INLINE_HTML)) {
                $this->readOther($token->text, $file, $token->line);
            } elseif ($token->is(\T_ENCAPSED_AND_WHITESPACE)) {
                if (($tokens[$i - 1] ?? null)?->is(['"', \T_START_HEREDOC]) === true) {
                    $this->noteBeginning($token->text);
                }
                $this->readTemplates($token->text, $file, $token->line);
            } elseif ($token->is(\T_CONSTANT_ENCAPSED_STRING)) {
                $text = \stripslashes(\substr($token->text, 1, -1));
                if (\preg_match('/^' . self::KEY . '$/D', $text) === 1) {
                    $this->mentioned[$text] = true;
                    if (self::isCall($tokens, $i)) {
                        $this->asked[$text] ??= "{$file}:{$token->line}";
                    }
                } elseif (($tokens[$i + 1] ?? null)?->is('.') === true) {
                    $this->noteBeginning($text);
                }
                $this->readTemplates($text, $file, $token->line);
            }
        }
    }

    /**
     * Tells whether the text is the first argument of `t()` or of a method of the translator.
     *
     * @param list<PhpToken> $tokens
     */
    private static function isCall(array $tokens, int $i): bool
    {
        // A text that is only a part, as in t('cart.' . $name), is not a whole key.
        if (($tokens[$i - 1] ?? null)?->is('(') !== true || ($tokens[$i + 1] ?? null)?->is([',', ')']) !== true) {
            return false;
        }
        $name = $tokens[$i - 2] ?? null;
        $isMethod = ($tokens[$i - 3] ?? null)?->is([\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR]) === true;

        return $isMethod
            ? $name?->text === 'text' && ($tokens[$i - 4] ?? null)?->is([\T_STRING, \T_VARIABLE]) === true
                && \str_ends_with(\strtolower($tokens[$i - 4]->text), 'translator')
            : $name !== null && \in_array($name->text, ['t', '\\t'], true) && ($tokens[$i - 3] ?? null)?->is([\T_FUNCTION, \T_DOUBLE_COLON]) !== true;
    }

    private function readOther(string $code, string $file, int $line): void
    {
        // Examples in comments are not uses; the lines stay, so places are right.
        $code = (string) \preg_replace_callback(
            '~/\*.*?\*/|^\s*//[^\n]*~sm',
            static fn(array $comment): string => \str_repeat("\n", \substr_count($comment[0], "\n")),
            $code,
        );
        \preg_match_all('/[\'"`](' . self::KEY . ')[\'"`]/', $code, $keys);
        foreach ($keys[1] as $key) {
            $this->mentioned[$key] = true;
        }
        \preg_match_all('/[\'"`](' . self::BEGINNING . ')(?:[\'"]\s*\+|\$\{)/', $code, $beginnings);
        foreach ($beginnings[1] as $beginning) {
            $this->beginnings[$beginning] = true;
        }
        $this->noteAsked('/(?<![\w$])t\(\s*[\'"`](' . self::KEY . ')[\'"`]\s*[,)]/', $code, $file, $line);
        $this->readTemplates($code, $file, $line);
    }

    private function readTemplates(string $code, string $file, int $line): void
    {
        $this->noteAsked('/\{\{\s*(?:\w+:)*?t:(' . self::KEY . ')/', $code, $file, $line);
    }

    private function noteAsked(string $pattern, string $code, string $file, int $line): void
    {
        \preg_match_all($pattern, $code, $found, \PREG_OFFSET_CAPTURE);
        foreach ($found[1] as [$key, $offset]) {
            $this->mentioned[$key] = true;
            $this->asked[$key] ??= $file . ':' . ($line + \substr_count($code, "\n", 0, $offset));
        }
    }

    private function noteBeginning(string $text): void
    {
        if (\preg_match('/^' . self::BEGINNING . '$/D', $text) === 1) {
            $this->beginnings[$text] = true;
        }
    }
}
