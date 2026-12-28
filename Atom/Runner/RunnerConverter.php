<?php

declare(strict_types=1);

namespace Atom\Runner;

use Atom\Quick\QuickException;
use Atom\Support\ShortText;
use PhpToken;

/**
 * Turns a plain PHP view into a Runner template that shows the same page.
 *
 * What has an equivalent becomes a directive: conditions, loops, printed values, `use` and comments. Anything else stays as PHP
 * code, which a template may contain, so a view is never changed in a way that is only a guess.
 *
 * Printed values keep their escaping: `InputFilter::escapeHtml($a)` becomes `{{ $a }}`, and a value printed without it becomes
 * `{!! $a !!}` with a note, because it may be HTML and may be a hole. With `$isEscaping` such values become `{{ $a }}` too.
 */
final class RunnerConverter
{
    private const array CONTROLS = ['if' => 'endif', 'foreach' => 'endforeach', 'for' => 'endfor', 'while' => 'endwhile', 'switch' => 'endswitch'];

    /** Functions that escape for HTML; the names of classes are left out. */
    private const array ESCAPES = ['htmlspecialchars', 'htmlentities', 'escapehtml'];

    /** The beginning of code that makes HTML itself, so it is printed as it is and needs no note. */
    private const string MAKES_HTML = '~^\(?\s*(?:\$form\b|\\\\?(?:\w+\\\\)*Form::|new\s+\\\\?(?:\w+\\\\)*Form\b|\$this->render|\\\\?(?:nl2br|number_format|count|json_encode|date)\s*\(|\((?:int|float)\))'
        . '|->headTags\(\)$|headTag$|^\\\\?(?:Atom\\\\)*Atom::\$ROOT_URI$~i';

    /** Prints nothing. */
    private const string SEPARATOR = "{!! '' !!}";

    /** @var list<RunnerPiece> */
    private array $pieces = [];

    /** @var list<array{name: string, isKept: bool, isBrace: bool}> Conditions and loops that are open */
    private array $open = [];

    /** Brackets still open in PHP code that is kept as it is. */
    private int $keptDepth = 0;

    private function __construct(
        private readonly string $file,
        private readonly Runner $runner,
        private readonly bool $isEscaping,
        private readonly bool $hasOwnLoop,
    ) {
    }

    /**
     * @param string $file Shown in messages
     * @throws RunnerException When the view cannot be changed into a template
     */
    public static function convert(string $source, string $file, bool $isEscaping = false, Runner $runner = new Runner()): RunnerConversion
    {
        try {
            $tokens = PhpToken::tokenize($source, \TOKEN_PARSE);
        } catch (\ParseError $e) {
            throw new RunnerException($e->getMessage(), $file, $e->getLine(), $e);
        }
        $converter = new self($file, $runner, $isEscaping, \array_any($tokens, static fn(PhpToken $one): bool => $one->is(\T_VARIABLE) && $one->text === '$loop'));
        $converter->read(\array_values($tokens));

        return $converter->finish();
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function read(array $tokens): void
    {
        $code = [];
        $opening = null;
        foreach ($tokens as $token) {
            if ($opening === null) {
                if ($token->is(\T_INLINE_HTML)) {
                    $this->pieces[] = new RunnerPiece($token->line, [[$this->html($token->text), '']], isHtml: true);
                } else {
                    [$opening, $code] = [$token, []];
                }
                continue;
            }
            if ($token->is(\T_CLOSE_TAG)) {
                $this->readCode($opening, $code, \substr($token->text, 2));
                $opening = null;
                continue;
            }
            $code[] = $token;
        }
        if ($opening !== null) {
            $this->readCode($opening, $code, '');
        }
    }

    /**
     * Joins the pieces. A value that the compiler refuses in its place is written in the next possible way.
     */
    private function finish(): RunnerConversion
    {
        while (true) {
            $text = $this->text();
            try {
                RunnerCompiler::compile($text, $this->file, $this->runner);

                return new RunnerConversion($text, $this->notes());
            } catch (RunnerException | QuickException $e) {
                $line = $e instanceof RunnerException
                    ? $e->getLine()
                    : (\preg_match('/ on line (\d+) cannot be filled in/', $e->getMessage(), $found) === 1 ? (int) $found[1] : 0);
                if (!$this->writeOtherwise($line, $e->getMessage())) {
                    throw $e instanceof RunnerException ? $e : new RunnerException($e->getMessage(), previous: $e);
                }
            }
        }
    }

    private function text(): string
    {
        $text = \implode('', \array_map(static fn(RunnerPiece $piece): string => $piece->alias === '' ? $piece->text() : '', $this->pieces));
        foreach ($this->pieces as $piece) {
            // Names such as InputFilter are often needed only by the code that has just disappeared.
            $piece->isLeftOut = $piece->alias !== '' && \preg_match('/(?<![\w\\\\$>])' . \preg_quote($piece->alias, '/') . '\b/', $text) !== 1;
        }

        // The place of code that only imported names is empty now.
        return \ltrim(\implode('', $this->texts()), "\r\n");
    }

    private function writeOtherwise(int $line, string $message): bool
    {
        $texts = $this->texts();
        $at = 1 - \substr_count(\implode('', $texts), "\n") + \substr_count($this->text(), "\n");
        $candidates = [];
        foreach ($this->pieces as $number => $piece) {
            $last = $at + \substr_count($texts[$number], "\n");
            if ($line >= $at && $line <= $last && $piece->hasNext()) {
                $candidates[] = $piece;
            }
            $at = $last;
        }
        $refused = \array_find($candidates, static fn(RunnerPiece $piece): bool => \str_contains($message, \trim($piece->text()))) ?? \array_first($candidates);
        $refused?->next();

        return $refused !== null;
    }

    /**
     * Texts of the pieces, with a separator where a directive would run together with a word: `a@endif` and `b`.
     *
     * @return list<string>
     */
    private function texts(): array
    {
        $texts = [];
        $before = '';
        $isWordEnd = false;
        foreach ($this->pieces as $piece) {
            $text = $piece->isLeftOut ? '' : $piece->text();
            if ($text === '') {
                $texts[] = '';
                continue;
            }
            $isDirective = !$piece->isHtml && \str_starts_with($text, '@');
            $needsSpace = ($isWordEnd && \preg_match('/^(?:[\w(]|[.\-]\w|@\{)/', $text) === 1)
                || ($isDirective && \preg_match('/\w$/', $before) === 1 && !$isWordEnd && \preg_match('/^@(?:csrf|php\n)/', $text) === 1);
            $texts[] = $needsSpace ? self::SEPARATOR . $text : $text;
            $isWordEnd = $isDirective && \preg_match('/^@\w+$/', $text) === 1 || ($isDirective && \str_ends_with($text, '@endphp'));
            $before = $text;
        }

        return $texts;
    }

    /**
     * @return list<array{line: int, note: string}>
     */
    private function notes(): array
    {
        $notes = [];
        foreach ($this->pieces as $piece) {
            if ($piece->note() !== '') {
                $notes[] = ['line' => $piece->line, 'note' => $piece->note()];
            }
        }

        return $notes;
    }

    private function add(int $line, string $text): void
    {
        $this->pieces[] = new RunnerPiece($line, [[$text, '']]);
    }

    // ---- HTML --------------------------------------------------------------------------------------------------------

    /**
     * Protects texts that mean something only in a template, such as `@if` or `<x-card>`.
     */
    private function html(string $html): string
    {
        $names = [...$this->runner->directives(), ...$this->runner->conditions(), ...\array_map(static fn(string $name): string => "end{$name}", $this->runner->conditions())];
        $isDirective = static fn(string $name): bool => RunnerCompiler::isBuiltIn($name) || \in_array($name, $names, true);

        return (string) \preg_replace_callback(
            '~\{\{--|(?<!\{)(?<!@)\{\{(?!\{)(?=[^{}\r\n]*(?:\$|->|::|\(|\'|"))|(?<=\w)@([A-Za-z]\w*)(?![.\-]\w)|(?<!\w)@([A-Za-z]\w*)|</?x-(?=[A-Za-z])~',
            static fn(array $found): string => match (true) {
                $found[0] === '{{--' => "{!! '{' . '{--' !!}",
                $found[0] === '{{' => '{{',
                \str_starts_with($found[0], '<') => "{!! '" . \substr($found[0], 0, -2) . "' !!}x-",
                ($found[1] ?? '') !== '' => $isDirective($found[1]) ? "{!! '@' !!}{$found[1]}" : $found[0],
                default => $isDirective($found[2] ?? '') ? '@' . $found[0] : $found[0],
            },
            $html,
        );
    }

    // ---- PHP code ----------------------------------------------------------------------------------------------------

    /**
     * @param list<PhpToken> $code Between the tags
     * @param string $lineEnd The line break behind `?>`, which PHP does not print
     */
    private function readCode(PhpToken $opening, array $code, string $lineEnd): void
    {
        if (\str_contains(self::join($code), '{{--')) {
            throw new RunnerException('The PHP code has {{--, which starts a comment of a template. Change it by hand.', $this->file, $opening->line);
        }
        if ($opening->is(\T_OPEN_TAG_WITH_ECHO)) {
            if ($this->keptDepth > 0) {
                $this->add($opening->line, '<?=' . self::join($code) . '?>' . $lineEnd);
                return;
            }
            $this->printed($code, $opening->line);
            $this->add($opening->line, $lineEnd);
            return;
        }

        $before = \count($this->pieces);
        $at = 0;
        if ($this->keptDepth > 0) {
            $at = $this->endOfKept($code);
            $this->keep(\array_slice($code, 0, $at), $opening->line);
        }
        $ordinary = [];
        while ($at < \count($code)) {
            $token = $code[$at];
            if ($token->is(\T_WHITESPACE)) {
                if ($ordinary !== []) {
                    $ordinary[] = $token;
                }
                $at++;
                continue;
            }
            $converted = \count($this->pieces);
            $end = $this->readStatement($code, $at);
            if ($end === null) {
                $end = $this->endOfStatement($code, $at);
                if ($end === null) {
                    // A function or a class with HTML inside; everything up to its end stays as it is.
                    $rest = \array_slice($code, $at);
                    $this->run($ordinary, $converted);
                    $this->keep($rest, $token->line);
                    $this->keptDepth = self::depth($rest);
                    $ordinary = [];
                    break;
                }
                \array_push($ordinary, ...\array_slice($code, $at, $end - $at));
                $at = $end;
                continue;
            }
            $this->run($ordinary, $converted);
            $ordinary = [];
            $at = $end;
        }
        $this->run($ordinary, \count($this->pieces));

        // A template keeps the line break after a value, but not after a directive, the same as PHP.
        $last = \array_last($this->pieces);
        if ($last === null || \count($this->pieces) === $before) {
            return;
        }
        if ($last->alias !== '' || \str_starts_with($last->text(), '<?php use ')) {
            $last->append($lineEnd);
            return;
        }
        $this->add($opening->line, $lineEnd);
    }

    /**
     * Converts one statement and returns the position behind it, or null when it has no equivalent.
     *
     * @param list<PhpToken> $code
     */
    private function readStatement(array $code, int $at): ?int
    {
        $token = $code[$at];
        $name = \strtolower($token->text);

        return match (true) {
            $token->is([\T_COMMENT, \T_DOC_COMMENT]) => $this->readComment($code, $at),
            $token->is([\T_IF, \T_FOREACH, \T_FOR, \T_WHILE, \T_SWITCH]) => $this->readOpening($code, $at, $name),
            $token->is([\T_ENDIF, \T_ENDFOREACH, \T_ENDFOR, \T_ENDWHILE, \T_ENDSWITCH]) => $this->readEnd($code, $at, $name),
            $token->is([\T_ELSE, \T_ELSEIF]) => $this->readElse($code, $at, $at),
            $token->text === '}' => $this->readBrace($code, $at),
            $token->is([\T_CASE, \T_DEFAULT]) => $this->readCase($code, $at, $name),
            $token->is([\T_BREAK, \T_CONTINUE]) => $this->readJump($code, $at, $name),
            $token->is([\T_ECHO, \T_PRINT]) => $this->readEcho($code, $at),
            $token->is(\T_USE) => $this->readUse($code, $at),
            $token->is(\T_DECLARE) => $this->endOfStatement($code, $at),
            $token->is(\T_NAMESPACE) => throw new RunnerException('A view with a namespace cannot become a template.', $this->file, $token->line),
            $token->text === ';' => $at + 1,
            default => null,
        };
    }

    /**
     * @param list<PhpToken> $code
     */
    private function readComment(array $code, int $at): int
    {
        $text = \trim((string) \preg_replace('~^(?:/\*+|//|\#)|\*/$~', '', \trim($code[$at]->text)));
        $lines = \array_map(static fn(string $line): string => \ltrim(\trim($line), '* '), \explode("\n", $text));
        if (!\str_contains($text, '--}}') && \trim($text) !== '') {
            $isLast = !isset($code[self::skip($code, $at + 1)]);
            $this->add($code[$at]->line, '{{-- ' . \implode("\n    ", $lines) . ' --}}' . ($isLast ? '' : "\n"));
        }

        return $at + 1;
    }

    /**
     * `if (...):` and `if (...) {` whose end is in another part of the file. A complete one is ordinary code.
     *
     * @param list<PhpToken> $code
     */
    private function readOpening(array $code, int $at, string $name): ?int
    {
        [$inside, $next] = self::inBrackets($code, $at + 1) ?? [null, 0];
        $sign = $code[$next]->text ?? '';
        if ($inside === null || ($sign !== ':' && $sign !== '{') || $this->endOfStatement($code, $at) !== null) {
            return null;
        }

        $written = \trim(self::join($inside));
        // In a template $loop belongs to the loop, and its list cannot be changed through a reference.
        $isKept = !self::isReadable($inside)
            || ($name === 'foreach' && ($this->hasOwnLoop || \preg_match('/\bas\b.*&/s', $written) === 1 || \preg_match('/\bas\s*(?:list\b|\[)/i', $written) === 1));
        $this->open[] = ['name' => $name, 'isKept' => $isKept, 'isBrace' => $sign === '{'];
        $this->add($code[$at]->line, $isKept ? "<?php {$name} ({$written}){$sign} ?>" : "@{$name}({$written})");

        return $next + 1;
    }

    /**
     * @param list<PhpToken> $code
     */
    private function readEnd(array $code, int $at, string $name): int
    {
        $open = \array_pop($this->open);
        $this->add($code[$at]->line, ($open['isKept'] ?? true) ? "<?php {$name}; ?>" : "@{$name}");

        return self::behind($code, $at + 1, ';');
    }

    /**
     * `}` alone, or together with `else` or `elseif` behind it.
     *
     * @param list<PhpToken> $code
     */
    private function readBrace(array $code, int $at): int
    {
        $next = self::skip($code, $at + 1);
        if (isset($code[$next]) && $code[$next]->is([\T_ELSE, \T_ELSEIF])) {
            return $this->readElse($code, $next, $at);
        }

        $open = \array_pop($this->open);
        if ($open === null) {
            throw new RunnerException('The view closes a bracket that cannot be matched. Change it by hand.', $this->file, $code[$at]->line);
        }
        $this->add($code[$at]->line, $open['isKept'] ? '<?php } ?>' : '@' . self::CONTROLS[$open['name']]);

        return $at + 1;
    }

    /**
     * @param list<PhpToken> $code
     */
    private function readElse(array $code, int $at, int $start): int
    {
        $open = \array_last($this->open);
        $after = self::skip($code, $at + 1);
        $isElseIf = $code[$at]->is(\T_ELSEIF) || (isset($code[$after]) && $code[$after]->is(\T_IF));
        $inside = [];
        $next = $after;
        if ($isElseIf) {
            [$inside, $next] = self::inBrackets($code, $code[$at]->is(\T_ELSEIF) ? $at + 1 : $after + 1) ?? [[], 0];
        }
        $sign = $code[$next]->text ?? '';
        if ($open === null || ($sign !== ':' && $sign !== '{') || ($sign === '{') !== $open['isBrace']) {
            throw new RunnerException('This else cannot be matched with its if. Change it by hand.', $this->file, $code[$at]->line);
        }
        // Behind a complete branch there is nothing open any more.
        $end = $sign === '{' ? self::closing($code, $next) : null;
        $isKept = $open['isKept'] || !self::isReadable($inside);
        if ($end !== null || ($isKept && !$open['isKept'])) {
            throw new RunnerException('This else is too complicated to change. Change it by hand.', $this->file, $code[$at]->line);
        }

        $written = \trim(self::join($inside));
        $this->add($code[$at]->line, match (true) {
            $isKept => '<?php ' . self::join(\array_slice($code, $start, $next + 1 - $start)) . ' ?>',
            $isElseIf => "@elseif({$written})",
            default => '@else',
        });

        return $next + 1;
    }

    /**
     * @param list<PhpToken> $code
     */
    private function readCase(array $code, int $at, string $name): ?int
    {
        $open = \array_last($this->open);
        if ($open === null || $open['name'] !== 'switch') {
            return null;
        }
        $end = self::find($code, $at + 1, ':');
        if ($end === null) {
            throw new RunnerException("The {$name} of this switch has no colon. Change it by hand.", $this->file, $code[$at]->line);
        }
        $value = \trim(self::join(\array_slice($code, $at + 1, $end - $at - 1)));
        $this->add($code[$at]->line, match (true) {
            $open['isKept'] => "<?php {$name} {$value}: ?>",
            $name === 'case' => "@case({$value})",
            default => '@default',
        });

        return $end + 1;
    }

    /**
     * @param list<PhpToken> $code
     */
    private function readJump(array $code, int $at, string $name): ?int
    {
        $loops = \array_values(\array_filter($this->open, static fn(array $one): bool => $one['name'] !== 'if'));
        $last = \array_last($loops);
        $next = self::skip($code, $at + 1);
        $levels = isset($code[$next]) && $code[$next]->is(\T_LNUMBER) ? $code[$next]->text : '';
        if ($last === null) {
            return null;
        }
        // In PHP `continue` directly inside `switch` works like `break`, while a template goes to the next element of the loop.
        $written = $last['name'] === 'switch' && $levels === '' ? 'break' : $name;
        $isKept = \array_any($loops, static fn(array $one): bool => $one['isKept']);
        $this->add($code[$at]->line, $isKept ? "<?php {$name} {$levels}; ?>" : "@{$written}" . ($levels === '' ? '' : "({$levels})"));

        return self::behind($code, $levels === '' ? $at + 1 : $next + 1, ';');
    }

    /**
     * @param list<PhpToken> $code
     */
    private function readUse(array $code, int $at): int
    {
        $end = self::find($code, $at + 1, ';') ?? \count($code);
        $written = \trim(self::join(\array_slice($code, $at + 1, $end - $at - 1)));
        if (\preg_match('/^\\\\?((?:\w+\\\\)*(\w+))(?:\s+as\s+(\w+))?$/i', $written, $found) !== 1) {
            $this->add($code[$at]->line, "<?php use {$written}; ?>");
            \array_last($this->pieces)?->append("\n");

            return \min($end + 1, \count($code));
        }
        $alias = $found[3] ?? $found[2];
        $piece = new RunnerPiece($code[$at]->line, [["@use('{$found[1]}'" . (isset($found[3]) ? ", '{$found[3]}'" : '') . ')', '']], $alias);
        $piece->append("\n");
        $this->pieces[] = $piece;

        return \min($end + 1, \count($code));
    }

    /**
     * Code without an equivalent: `@php(...)` for one short statement, otherwise `@php ... @endphp`.
     *
     * @param list<PhpToken> $code
     * @param int $before The number of the piece before which it stands
     */
    private function run(array $code, int $before): void
    {
        $text = \trim(self::join($code));
        if ($text === '') {
            return;
        }
        $isKept = \str_contains($text, '@endphp') || \str_contains($text, '<?') || \str_contains($text, '?>')
            // Only in real PHP tags these mean the place of the template.
            || \array_any($code, static fn(PhpToken $one): bool => $one->is([\T_DIR, \T_FILE, \T_LINE]));
        $first = $code[0];
        $isShort = !\str_contains($text, "\n") && self::isReadable($code) && !\str_contains(\rtrim($text, '; '), ';')
            && !$first->is([\T_IF, \T_FOREACH, \T_FOR, \T_WHILE, \T_SWITCH, \T_DO, \T_TRY, \T_FUNCTION, \T_CLASS, \T_RETURN, \T_STATIC, \T_GLOBAL]);
        $lines = \array_any($code, static fn(PhpToken $one): bool => $one->is([\T_START_HEREDOC, \T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE]) && \str_contains($one->text, "\n"))
            ? $text
            : self::indented($text);
        $written = match (true) {
            $isKept => "<?php {$text} ?>",
            $isShort => '@php(' . \rtrim($text, "; \t") . ')',
            default => "@php\n{$lines}\n@endphp",
        };
        \array_splice($this->pieces, $before, 0, [new RunnerPiece($first->line, [[$written, '']])]);
    }

    /**
     * Moves all lines so that the code starts four spaces from the edge.
     */
    private static function indented(string $code): string
    {
        $lines = \explode("\n", $code);
        $edges = [];
        foreach (\array_slice($lines, 1) as $line) {
            if (\trim($line) !== '') {
                $edges[] = \strspn($line, " \t");
            }
        }
        $edge = $edges === [] ? 0 : \min($edges);
        foreach ($lines as $number => $line) {
            $lines[$number] = \trim($line) === '' ? \ltrim($line, " \t") : '    ' . ($number === 0 ? $line : \substr($line, $edge));
        }

        return \implode("\n", $lines);
    }

    /**
     * @param list<PhpToken> $code
     */
    private function keep(array $code, int $line): void
    {
        if (\trim(self::join($code)) !== '') {
            $this->add($line, '<?php ' . \trim(self::join($code)) . ' ?>');
        }
    }

    // ---- Printed values ----------------------------------------------------------------------------------------------

    /**
     * @param list<PhpToken> $code
     */
    private function readEcho(array $code, int $at): ?int
    {
        $end = self::find($code, $at + 1, ';') ?? \count($code);
        if ($end === \count($code) && self::depth(\array_slice($code, $at)) !== 0) {
            return null;
        }
        $this->printed(\array_slice($code, $at + 1, $end - $at - 1), $code[$at]->line);

        return \min($end + 1, \count($code));
    }

    /**
     * @param list<PhpToken> $code Values after `echo`, separated by commas
     */
    private function printed(array $code, int $line): void
    {
        for ($at = 0; $at < \count($code); $at = $end + 1) {
            $end = self::find($code, $at, ',') ?? \count($code);
            $value = \array_slice($code, $at, $end - $at);
            $comments = \array_filter($value, static fn(PhpToken $one): bool => $one->is([\T_COMMENT, \T_DOC_COMMENT]));
            $written = \trim(self::join(\array_udiff($value, $comments, static fn(PhpToken $a, PhpToken $b): int => $a->pos <=> $b->pos)), "; \t\r\n");
            if ($written !== '') {
                $this->pieces[] = new RunnerPiece($line, $this->waysToPrint($value, $written));
            }
        }
    }

    /**
     * @param list<PhpToken> $value
     * @return non-empty-list<array{string, string}> Possible ways, the best first, each with its note
     */
    private function waysToPrint(array $value, string $code): array
    {
        $kept = "<?php echo {$code}; ?>";
        $hasMark = \array_any(['{{', '}}', '{!!', '!!}'], static fn(string $mark): bool => \str_contains($code, $mark));
        if ($hasMark || !self::isReadable($value, isPrinted: true)) {
            return [[$kept, '']];
        }

        $escaped = self::insideEscape($value);
        if ($escaped !== null) {
            return [
                ["{{ {$escaped} }}", ''],
                ["{{url: {$escaped}}}", 'now lets only safe addresses through: ' . self::shown($escaped)],
                [$kept, 'stays as PHP, because {{ }} is not safe in this place: ' . self::shown($code)],
            ];
        }
        $raw = ["{!! {$code} !!}", ''];
        if (\preg_match('/^\\\\?(?:\w+\\\\)*Form::csrfField\(\)$/', $code) === 1) {
            return [['@csrf', ''], $raw];
        }
        $json = self::insideJson($value);
        if ($json !== null) {
            return [["{{js: {$json}}}", ''], $raw];
        }
        if (\preg_match(self::MAKES_HTML, $code) === 1 || self::isOnlyFixedText($value)) {
            return [$raw, [$kept, '']];
        }
        $note = [$raw[0], 'is printed without escaping: ' . self::shown($code)];

        return $this->isEscaping
            ? [["{{ {$code} }}", ''], ["{{url: {$code}}}", 'now lets only safe addresses through: ' . self::shown($code)], $note]
            : [$note, [$kept, $note[1]]];
    }

    /**
     * Code inside `htmlspecialchars(...)` or `InputFilter::escapeHtml(...)` when nothing else is printed.
     *
     * @param list<PhpToken> $value
     */
    private static function insideEscape(array $value): ?string
    {
        [$name, $arguments] = self::call($value) ?? ['', []];
        $first = $arguments[0] ?? '';
        $flags = \implode(' ', \array_slice($arguments, 1));
        $isEscape = \in_array(\strtolower((string) \preg_replace('/^.*(?:::|\\\\)/', '', $name)), self::ESCAPES, true);

        return $isEscape && $first !== '' && \preg_match('/^\w+\s*:(?!:)|^\.\.\./', $first) !== 1
            // Other flags or no double encoding would give another result.
            && \preg_match('/^(?:[\s|\\\\]|ENT_(?:QUOTES|COMPAT|SUBSTITUTE|HTML5|HTML401)|[\'"]UTF-8[\'"])*$/i', $flags) === 1
            && self::isPhpValue($first) ? $first : null;
    }

    /**
     * @param list<PhpToken> $value
     */
    private static function insideJson(array $value): ?string
    {
        [$name, $arguments] = self::call($value) ?? ['', []];

        return \strtolower(\ltrim($name, '\\')) === 'json_encode' && isset($arguments[0]) && \count($arguments) < 3
            && \preg_match('/^(?:[\s|\\\\]|JSON_(?:HEX_\w+|UNESCAPED_\w+|THROW_ON_ERROR|INVALID_UTF8_\w+))*$/', $arguments[1] ?? '') === 1
            && self::isPhpValue($arguments[0]) ? $arguments[0] : null;
    }

    /**
     * Splits a value that is one call: `Filter::name(a, b)`.
     *
     * @param list<PhpToken> $value
     * @return array{string, list<string>}|null
     */
    private static function call(array $value): ?array
    {
        $value = \array_values(\array_filter($value, static fn(PhpToken $one): bool => !$one->isIgnorable()));
        $open = self::first($value, '(');
        if ($open === null || $open === 0 || self::closing($value, $open) !== \count($value) - 1) {
            return null;
        }
        $name = self::join(\array_slice($value, 0, $open));

        return \preg_match('/^\\\\?[\w\\\\]+(?:::\w+)?$/', $name) === 1
            ? [$name, RunnerReader::arguments(self::spaced(\array_slice($value, $open + 1, -1)))]
            : null;
    }

    /**
     * `$isOpen ? 'open' : ''` can print only what the author wrote.
     *
     * @param list<PhpToken> $value
     */
    private static function isOnlyFixedText(array $value): bool
    {
        $question = self::find($value, 0, '?');
        $printed = $question === null ? $value : \array_slice($value, $question + 1);

        return \array_all(
            $printed,
            static fn(PhpToken $one): bool => $one->isIgnorable() || $one->is([\T_CONSTANT_ENCAPSED_STRING, \T_LNUMBER, \T_DNUMBER, ':', '.', '(', ')']),
        );
    }

    /**
     * Tells whether a template takes the text for PHP code and not for a Quick key.
     */
    private static function isPhpValue(string $code): bool
    {
        return \preg_match('/\$|->|::|^(?:[(\[\'"!]|\\\\?[A-Za-z_][\w\\\\]*\s*\()/', $code) === 1 && !\str_starts_with($code, '$attributes');
    }

    /**
     * Tells whether the code may stand inside a directive, which must find its end.
     *
     * @param list<PhpToken> $code
     */
    private static function isReadable(array $code, bool $isPrinted = false): bool
    {
        $isSimple = !\array_any($code, static fn(PhpToken $one): bool => $one->is([
            \T_COMMENT, \T_DOC_COMMENT, \T_START_HEREDOC, \T_DIR, \T_FILE, \T_LINE, \T_INCLUDE, \T_INCLUDE_ONCE, \T_REQUIRE, \T_REQUIRE_ONCE,
        ]));
        if (!$isSimple || !$isPrinted) {
            return $isSimple;
        }
        // PHP prints true as 1 and false as nothing, a template as the words chosen in config/quick.php.
        $depth = 0;
        $isAnswer = $isChoice = false;
        foreach ($code as $token) {
            $depth += \in_array($token->text, ['(', '[', '{'], true) ? 1 : (\in_array($token->text, [')', ']', '}'], true) ? -1 : 0);
            $isChoice = $isChoice || ($depth === 0 && $token->is(['?', \T_COALESCE]));
            $isAnswer = $isAnswer || ($depth === 0 && $token->is([
                '!', '<', '>', \T_BOOLEAN_AND, \T_BOOLEAN_OR, \T_LOGICAL_AND, \T_LOGICAL_OR, \T_LOGICAL_XOR, \T_IS_EQUAL, \T_IS_NOT_EQUAL,
                \T_IS_IDENTICAL, \T_IS_NOT_IDENTICAL, \T_IS_SMALLER_OR_EQUAL, \T_IS_GREATER_OR_EQUAL, \T_INSTANCEOF, \T_ISSET, \T_EMPTY, \T_BOOL_CAST,
            ]));
        }

        return (!$isAnswer || $isChoice) && self::isPhpValue(\trim(self::join($code)));
    }

    private static function shown(string $code): string
    {
        return ShortText::of((string) \preg_replace('/\s+/', ' ', $code), 80);
    }

    // ---- Tokens ------------------------------------------------------------------------------------------------------

    /**
     * Finds the end of a whole statement, with its `else` and with everything in its brackets, or null when a part is missing.
     *
     * @param list<PhpToken> $code
     */
    private function endOfStatement(array $code, int $at): ?int
    {
        $at = self::skip($code, $at);
        if (!isset($code[$at])) {
            return null;
        }
        $token = $code[$at];
        if ($token->text === '{') {
            $end = self::closing($code, $at);

            return $end === null ? null : $end + 1;
        }
        if ($token->is([\T_IF, \T_ELSEIF, \T_FOREACH, \T_FOR, \T_WHILE, \T_SWITCH, \T_DECLARE])) {
            [, $next] = self::inBrackets($code, $at + 1) ?? [null, null];
            if ($next === null || !isset($code[$next])) {
                return null;
            }
            if ($code[$next]->text === ':') {
                $closing = 'end' . \strtolower($token->text);
                $end = \array_find_key($code, static fn(PhpToken $one, int $key): bool => $key > $next && \strtolower($one->text) === $closing);

                return $end === null || self::isNested($code, $next, $end, $token) ? null : self::behind($code, $end + 1, ';');
            }
            $end = $code[$next]->text === ';' ? $next + 1 : $this->endOfStatement($code, $next);
            if ($end === null || !$token->is([\T_IF, \T_ELSEIF])) {
                return $end;
            }
            $else = self::skip($code, $end);
            if (!isset($code[$else]) || !$code[$else]->is([\T_ELSE, \T_ELSEIF])) {
                return $end;
            }

            return $this->endOfStatement($code, $code[$else]->is(\T_ELSE) ? $else + 1 : $else);
        }

        // Up to the semicolon, or to the closing bracket of a function, a class or `try`.
        $isBlock = $token->is([\T_FUNCTION, \T_CLASS, \T_ABSTRACT, \T_FINAL, \T_INTERFACE, \T_TRAIT, \T_ENUM, \T_TRY, \T_DO]);
        for ($depth = 0; $at < \count($code); $at++) {
            $text = $code[$at]->text;
            if (self::opens($code[$at])) {
                $depth++;
            } elseif (\in_array($text, [')', ']', '}'], true)) {
                if (--$depth < 0) {
                    return $at;
                }
                $next = self::skip($code, $at + 1);
                $isContinued = isset($code[$next]) && $code[$next]->is([\T_CATCH, \T_FINALLY, \T_WHILE]);
                if ($depth === 0 && $isBlock && $text === '}' && !$isContinued) {
                    return $at + 1;
                }
            } elseif ($depth === 0 && $text === ';') {
                return $at + 1;
            }
        }

        return $depth === 0 ? $at : null;
    }

    /**
     * The first `endif` may belong to an inner `if`; such code is rare enough to be left as it is.
     *
     * @param list<PhpToken> $code
     */
    private static function isNested(array $code, int $start, int $end, PhpToken $opening): bool
    {
        return \array_any(\array_slice($code, $start, $end - $start), static fn(PhpToken $one): bool => $one->is($opening->id));
    }

    /**
     * Position behind the code that was kept, once all its brackets are closed.
     *
     * @param list<PhpToken> $code
     */
    private function endOfKept(array $code): int
    {
        foreach ($code as $at => $token) {
            $this->keptDepth += self::opens($token) ? 1 : (\in_array($token->text, [')', ']', '}'], true) ? -1 : 0);
            if ($this->keptDepth === 0) {
                $next = self::skip($code, $at + 1);

                return isset($code[$next]) && \in_array($code[$next]->text, [';', ',', '->', '('], true)
                    ? (self::find($code, $next, ';') ?? \count($code) - 1) + 1
                    : $at + 1;
            }
        }

        return \count($code);
    }

    /**
     * @param list<PhpToken> $code
     */
    private static function depth(array $code): int
    {
        return \array_sum(\array_map(
            static fn(PhpToken $one): int => self::opens($one) ? 1 : (\in_array($one->text, [')', ']', '}'], true) ? -1 : 0),
            $code,
        ));
    }

    private static function opens(PhpToken $token): bool
    {
        return \in_array($token->text, ['(', '[', '{', '${', '#['], true);
    }

    /**
     * @param list<PhpToken> $code
     * @return array{list<PhpToken>, int}|null What is inside the brackets, and the next position with a token that matters
     */
    private static function inBrackets(array $code, int $at): ?array
    {
        $open = self::skip($code, $at);
        $end = ($code[$open]->text ?? '') === '(' ? self::closing($code, $open) : null;

        return $end === null ? null : [\array_slice($code, $open + 1, $end - $open - 1), self::skip($code, $end + 1)];
    }

    /**
     * @param list<PhpToken> $code
     */
    private static function closing(array $code, int $open): ?int
    {
        $depth = 0;
        for ($at = $open; $at < \count($code); $at++) {
            $depth += self::opens($code[$at]) ? 1 : (\in_array($code[$at]->text, [')', ']', '}'], true) ? -1 : 0);
            if ($depth === 0) {
                return $at;
            }
        }

        return null;
    }

    /**
     * Finds a sign that is not inside brackets.
     *
     * @param list<PhpToken> $code
     */
    private static function find(array $code, int $at, string $sign): ?int
    {
        for ($depth = 0; $at < \count($code); $at++) {
            if ($depth === 0 && $code[$at]->text === $sign) {
                return $at;
            }
            $depth += self::opens($code[$at]) ? 1 : (\in_array($code[$at]->text, [')', ']', '}'], true) ? -1 : 0);
        }

        return null;
    }

    /**
     * @param list<PhpToken> $code
     */
    private static function first(array $code, string $sign): ?int
    {
        return \array_find_key($code, static fn(PhpToken $one): bool => $one->text === $sign);
    }

    /**
     * @param list<PhpToken> $code
     */
    private static function skip(array $code, int $at): int
    {
        while (isset($code[$at]) && $code[$at]->isIgnorable()) {
            $at++;
        }

        return $at;
    }

    /**
     * @param list<PhpToken> $code
     */
    private static function behind(array $code, int $at, string $sign): int
    {
        $next = self::skip($code, $at);

        return ($code[$next]->text ?? '') === $sign ? $next + 1 : $at;
    }

    /**
     * @param array<PhpToken> $code
     */
    private static function join(array $code): string
    {
        return \implode('', \array_map(static fn(PhpToken $one): string => $one->text, $code));
    }

    /**
     * Joins tokens left without their spaces; words must not run together.
     *
     * @param list<PhpToken> $code
     */
    private static function spaced(array $code): string
    {
        $text = '';
        $end = null;
        foreach ($code as $token) {
            $text .= ($end !== null && $token->pos > $end ? ' ' : '') . $token->text;
            $end = $token->pos + \strlen($token->text);
        }

        return $text;
    }
}
