<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Terminal\CommandInput;
use Atom\Terminal\Terminal;
use InvalidArgumentException;

/**
 * Commands `translation:*`.
 */
final readonly class TranslationCommands
{
    public function __construct(private Translation $module)
    {
    }

    public function register(Terminal $terminal): Terminal
    {
        return $terminal
            ->withCommand('translation:check', $this->check(...), 'Find missing texts and mistakes in translations')
            ->withCommand('translation:set', $this->set(...), 'Change a text in the database: <language> <key> <text or JSON with forms>')
            ->withCommand('translation:reset', $this->reset(...), 'Go back to the text from the files: <language> <key>')
            ->withCommand('translation:export', $this->export(...), 'Write texts to a file for a translator: <language> <file.csv, .json or .tlang> [--missing] [--groups=]')
            ->withCommand('translation:import', $this->import(...), 'Read texts from a translator: <language> <file> [--preview] [--to=files or database]')
            ->withCommand('translation:usage', $this->usage(...), 'Find texts missing in the files and texts that no code uses')
            ->withCommand('translation:content', $this->content(...), 'Find content of a table still to be translated: <table> <columns> <language>');
    }

    /**
     * @param list<string> $words
     */
    private function export(array $words, Terminal $terminal): int
    {
        $input = CommandInput::read('translation:export', $words, '<language> <file>', ['missing?', 'groups']);
        $file = $input->argument('file');
        $content = new TranslationExchange($this->module->forTerminal(self::root()))->export(
            $input->argument('language'),
            \strtolower(\pathinfo($file, \PATHINFO_EXTENSION)),
            $input->names('groups'),
            $input->has('missing'),
        );
        if (\file_put_contents($file, $content) !== \strlen($content)) {
            throw new InvalidArgumentException("The file {$file} cannot be written.");
        }
        $terminal->success("Written: {$file}.");

        return 0;
    }

    /**
     * Writes nothing when any text is wrong.
     *
     * @param list<string> $words
     */
    private function import(array $words, Terminal $terminal): int
    {
        $input = CommandInput::read('translation:import', $words, '<language> <file>', ['preview?', 'to']);
        $file = $input->argument('file');
        $to = $input->option('to') ?? 'files';
        if (!\is_file($file) || !\in_array($to, ['files', 'database'], true)) {
            throw new InvalidArgumentException(\is_file($file) ? '--to must be files or database.' : "There is no file {$file}.");
        }
        $locale = $input->argument('language');
        $translator = $this->module->forTerminal(self::root(), $to === 'database' ? $terminal->database() : null);
        if ($to === 'database' && !$translator->settings->usesDatabase) {
            throw new InvalidArgumentException('The application does not use changed texts. Set TRANSLATION_DATABASE=true first.');
        }
        $exchange = new TranslationExchange($translator);
        ['texts' => $texts, 'problems' => $problems] = $exchange->read($locale, (string) \file_get_contents($file));
        foreach ($problems as $problem) {
            $terminal->warn(CommandInput::clean($problem));
        }
        if ($problems !== []) {
            $terminal->warn('Nothing was changed. Correct the file and try again.');

            return 1;
        }
        if ($input->has('preview')) {
            foreach ($texts as $key => $text) {
                $terminal->writeln("{$key}: " . CommandInput::clean(\is_array($text) ? \implode(' | ', $text) : $text));
            }
            $terminal->success(\count($texts) . ' texts would change.');

            return 0;
        }
        if ($to === 'database') {
            $terminal->database()->transactional(static function () use ($translator, $locale, $texts): void {
                foreach ($texts as $key => $text) {
                    $translator->change($locale, $key, $text);
                }
            });
        } else {
            foreach ($exchange->write($locale, $texts) as $changed) {
                $terminal->writeln($changed);
            }
        }
        $terminal->success('Changed texts: ' . \count($texts) . '.');

        return 0;
    }

    /**
     * Ends with the code 1 when the code asks for a text that does not exist.
     *
     * @param list<string> $words
     */
    private function usage(array $words, Terminal $terminal): int
    {
        CommandInput::read('translation:usage', $words);
        $root = self::root();
        $translator = $this->module->forTerminal($root);
        $usage = new TranslationUsage($translator->settings->directory);
        foreach ($translator->settings->scan as $directory) {
            $usage->readDirectory(\rtrim($root, '/\\') . "/{$directory}");
        }

        $catalog = $translator->catalog;
        $sources = \array_unique(\array_merge(...\array_map($translator->chain(...), $translator->locales())));
        $known = [];
        foreach ($sources as $source) {
            foreach ($catalog->groups($source) as $group) {
                $known += $catalog->group($source, $group);
            }
        }
        $missing = \array_diff_key($usage->asked(), $known);
        foreach ($missing as $key => $place) {
            $terminal->warn("The code asks for \"{$key}\", which does not exist: {$place}");
        }

        // The framework itself uses the groups atom and allowed.
        $unused = \array_filter(
            \array_keys($known),
            static fn(string $key): bool => \preg_match('/^(?:atom|allowed)\./', $key) !== 1 && !$usage->isUsed($key),
        );
        \sort($unused);
        foreach ($unused as $key) {
            $terminal->writeln("No code uses \"{$key}\".");
        }
        if ($unused !== []) {
            $terminal->writeln('Check before deleting: a key made entirely from variables cannot be seen.');
        }
        if ($missing === []) {
            $terminal->success('Every text the code asks for exists. Texts that no code uses: ' . \count($unused) . '.');
        }

        return $missing === [] ? 0 : 1;
    }

    /**
     * @param list<string> $words
     */
    private function content(array $words, Terminal $terminal): int
    {
        $input = CommandInput::read('translation:content', $words, '<table> <columns> <language>', ['key', 'limit']);
        $contents = new ContentTranslations($terminal->database(), $this->module->forTerminal(self::root()));
        $limit = $input->number('limit', 1, 10_000) ?? 100;
        $rows = [];
        foreach (
            $contents->toDo(
                $input->argument('table'),
                \explode(',', $input->argument('columns')),
                $input->argument('language'),
                $input->option('key') ?? 'id',
            ) as $found
        ) {
            $rows[] = [CommandInput::clean($found['id']), $found['field'], $found['is_missing'] ? 'missing' : 'the original has changed'];
            if (\count($rows) >= $limit) {
                break;
            }
        }
        if ($rows === []) {
            $terminal->success('Everything is translated.');

            return 0;
        }
        $terminal->table(['Row', 'Column', 'State'], $rows);

        return 1;
    }

    /**
     * Compares every language with all texts of all languages.
     *
     * @param list<string> $words
     */
    private function check(array $words, Terminal $terminal): int
    {
        if ($words !== []) {
            throw new InvalidArgumentException('Usage: translation:check');
        }
        $translator = $this->module->forTerminal(self::root());
        $problems = self::problems($translator);
        foreach ($problems as $problem) {
            $terminal->warn($problem);
        }
        if ($problems === []) {
            $terminal->success('Translations are complete: ' . \implode(', ', $translator->locales()) . '.');
        }

        return $problems === [] ? 0 : 1;
    }

    /**
     * @return list<string>
     */
    public static function problems(Translator $translator): array
    {
        $catalog = $translator->catalog;
        $locales = $translator->locales();
        $texts = [];
        foreach ($locales as $locale) {
            $texts[$locale] = [];
            // Texts common to all countries of a language may be in the directory without the country.
            foreach (\array_unique([$locale, Locale::base($locale)]) as $source) {
                foreach ($catalog->groups($source) as $group) {
                    $texts[$locale] += $catalog->group($source, $group);
                }
            }
        }

        $problems = [];
        $all = \array_merge(...\array_values(\array_reverse($texts)));
        \ksort($all);
        if ($all === []) {
            return ["There are no texts in {$translator->settings->directory}."];
        }
        foreach ($all as $key => $original) {
            foreach ($locales as $locale) {
                $text = $texts[$locale][$key] ?? null;
                if ($text === null) {
                    $problems[] = "{$locale}: \"{$key}\" is missing.";
                    continue;
                }
                if (\is_array($text) !== \is_array($original)) {
                    $problems[] = "{$locale}: \"{$key}\" has forms for numbers only in some languages.";
                    continue;
                }
                $missing = \is_array($text) ? \array_diff(PluralRules::categoriesOf($locale), \array_keys($text)) : [];
                if ($missing !== []) {
                    $problems[] = "{$locale}: \"{$key}\" has no form for: " . \implode(', ', $missing) . '.';
                }
                // A form such as "one item" may leave out the number.
                $isDifferent = \array_diff(TranslationText::placeholders($text), [TranslationText::COUNT])
                    !== \array_diff(TranslationText::placeholders($original), [TranslationText::COUNT]);
                if ($isDifferent) {
                    $problems[] = "{$locale}: \"{$key}\" uses other names in braces than another language.";
                }
            }
        }

        return $problems;
    }

    /**
     * @param list<string> $words
     */
    private function set(array $words, Terminal $terminal): int
    {
        if (\count($words) !== 3) {
            throw new InvalidArgumentException('Usage: translation:set <language> <key> <text or JSON with forms>');
        }
        [$locale, $key, $text] = $words;
        $translator = $this->module->forTerminal(self::root(), $terminal->database());
        if (!$translator->settings->usesDatabase) {
            throw new InvalidArgumentException('The application does not use changed texts. Set TRANSLATION_DATABASE=true first.');
        }
        $forms = \str_starts_with($text, '{"') ? \json_decode($text, true, 3) : null;
        $changed = \is_array($forms)
            ? TranslationText::forms($forms) ?? throw new InvalidArgumentException('Every form for numbers must be a text.')
            : $text;
        $translator->change($locale, $key, $changed);
        $terminal->success('Changed. Other processes will see it after the time set in cacheSeconds.');

        return 0;
    }

    /**
     * @param list<string> $words
     */
    private function reset(array $words, Terminal $terminal): int
    {
        if (\count($words) !== 2) {
            throw new InvalidArgumentException('Usage: translation:reset <language> <key>');
        }
        if (!$this->module->forTerminal(self::root(), $terminal->database())->reset(...$words)) {
            $terminal->warn('This text was not changed in the database.');

            return 1;
        }
        $terminal->success('The text from the files is used again.');

        return 0;
    }

    private static function root(): string
    {
        $root = Atom::$ROOT_DIR !== '' ? Atom::$ROOT_DIR : \dirname(__DIR__, 3);
        if (!Config::isLoaded('translation')) {
            Config::autoLoad($root, false);
        }

        return $root;
    }
}
