<?php

declare(strict_types=1);

namespace Atom\Runner;

use Atom\Form\Form;
use Atom\Quick\Quick;
use Atom\Quick\QuickContext;
use Atom\Quick\QuickException;
use Atom\Support\ShortText;
use Atom\Support\ViewCache;
use ParseError;
use PhpToken;
use RuntimeException;

/**
 * Turns a Runner template into PHP code. Every line stays on its line, so errors show the right place of the template.
 *
 * A template is written by the author of the application and is code, just like a PHP file. Never make one from texts
 * typed by visitors.
 */
final class RunnerCompiler
{
    /** Raise it when prepared copies of templates change, so that old ones are not used. */
    private const string FORMAT = '2';

    /**
     * Built-in directives. `(` needs arguments, `?` may have them, an empty text takes none.
     */
    private const array DIRECTIVES = [
        // Conditions
        'if' => '(', 'elseif' => '(', 'else' => '', 'endif' => '', 'unless' => '(', 'endunless' => '',
        'isset' => '(', 'endisset' => '', 'empty' => '?', 'endempty' => '',
        'switch' => '(', 'case' => '(', 'default' => '', 'endswitch' => '',
        'auth' => '', 'endauth' => '', 'guest' => '', 'endguest' => '',
        'can' => '(', 'endcan' => '', 'cannot' => '(', 'endcannot' => '', 'canany' => '(', 'endcanany' => '',
        'env' => '(', 'endenv' => '', 'production' => '', 'endproduction' => '',
        'error' => '(', 'enderror' => '', 'flash' => '(', 'endflash' => '',
        'hasSection' => '(', 'sectionMissing' => '(', 'once' => '', 'endonce' => '',
        // Loops
        'foreach' => '(', 'endforeach' => '', 'forelse' => '(', 'endforelse' => '',
        'for' => '(', 'endfor' => '', 'while' => '(', 'endwhile' => '', 'break' => '?', 'continue' => '?',
        // Layouts
        'extends' => '(', 'section' => '(', 'endsection' => '', 'show' => '', 'parent' => '', 'yield' => '(',
        'push' => '(', 'endpush' => '', 'pushOnce' => '(', 'endPushOnce' => '', 'prepend' => '(', 'endprepend' => '', 'stack' => '(',
        // Parts and components
        'include' => '(', 'includeIf' => '(', 'includeWhen' => '(', 'includeUnless' => '(', 'includeFirst' => '(', 'each' => '(',
        'component' => '(', 'endcomponent' => '', 'slot' => '(', 'endslot' => '', 'props' => '(', 'attributes' => '?',
        // Forms
        'csrf' => '', 'field' => '(', 'allowed' => '(', 'class' => '(',
        'checked' => '(', 'selected' => '(', 'disabled' => '(', 'readonly' => '(', 'required' => '(',
        // Values
        't' => '(', 'json' => '(', 'number' => '(', 'percent' => '(', 'money' => '(', 'date' => '(', 'time' => '(', 'dateTime' => '(', 'ago' => '(',
        // Other
        'head' => '?', 'php' => '?', 'endphp' => '', 'use' => '(', 'verbatim' => '', 'endverbatim' => '', 'dump' => '(',
    ];

    /** Directives that cannot be a word of an ordinary text, so a missing bracket is a mistake. */
    private const array NEVER_TEXT = ['if', 'elseif', 'unless', 'foreach', 'forelse', 'for', 'while', 'switch', 'section', 'extends', 'yield', 'include'];

    private const string PLACE = '~\{\{|\{!!|@(?=[@{A-Za-z])|</?x[-:](?=[A-Za-z])~';
    private const string ATTRIBUTE_NAME = '[A-Za-z_:@][\w:.\-@]*';
    private const string COMPONENTS = 'Components/';

    private string $code = '';
    private QuickContext $context;

    /** @var list<RunnerBlock> */
    private array $blocks = [];

    /** HTML being read, the position in it and its line in the file. */
    private string $html = '';
    private int $at = 0;
    private int $line = 1;
    private int $counter = 0;

    /** Where the last directive ended, so that a letter before `@` is known to be its part and not a text. */
    private int $partEnd = 0;

    /**
     * @param bool $isQuickOn Whether `{{key}}` is replaced; `{{ $variable }}` always is
     */
    private function __construct(
        private readonly string $file,
        private readonly Runner $runner,
        private readonly bool $isQuickOn,
    ) {
        $this->context = new QuickContext();
    }

    public static function isBuiltIn(string $name): bool
    {
        return isset(self::DIRECTIVES[$name]);
    }

    /**
     * Returns the prepared copy of a template.
     *
     * @throws RunnerException|QuickException When there is a mistake in the template
     */
    public static function prepare(string $file, string $cacheDir, Runner $runner, bool $isQuickOn): string
    {
        $own = \implode(',', $runner->directives()) . '|' . \implode(',', $runner->conditions());
        $target = ViewCache::path($file, $cacheDir, self::class, self::FORMAT, $own, $isQuickOn ? 'quick' : '');
        if (!ViewCache::isFresh($target, $file)) {
            $source = \file_get_contents($file);
            if ($source === false) {
                throw new RuntimeException("Failed to read view file: {$file}");
            }
            ViewCache::write($target, self::compile($source, $file, $runner, $isQuickOn));
        }

        return $target;
    }

    /**
     * @param string $file Shown in messages
     * @throws RunnerException|QuickException When there is a mistake in the template
     */
    public static function compile(string $source, string $file, Runner $runner = new Runner(), bool $isQuickOn = true): string
    {
        $compiler = new self($file, $runner, $isQuickOn);
        $code = $compiler->read($source);
        try {
            PhpToken::tokenize($code, \TOKEN_PARSE);
        } catch (ParseError $e) {
            throw new RunnerException($e->getMessage(), $file, $e->getLine(), $e);
        }

        return $code;
    }

    private function read(string $source): string
    {
        foreach (PhpToken::tokenize($this->removeComments($source)) as $token) {
            if ($token->id === \T_INLINE_HTML) {
                $this->readHtml($token->text, $token->line);
                continue;
            }
            if ($token->id === \T_OPEN_TAG_WITH_ECHO) {
                $this->context->insertValue();
            }
            $this->code .= match ($token->id) {
                // The copy lies in another directory, but the template must still see its own location.
                \T_DIR => \var_export(\dirname($this->file), true),
                \T_FILE => \var_export($this->file, true),
                default => $token->text,
            };
        }

        $open = \array_last($this->blocks);
        if ($open !== null) {
            throw new RunnerException(self::label($open->name) . ' has no ' . self::label($open->ends[0]) . '.', $this->file, $open->line);
        }

        return $this->code;
    }

    /**
     * Comments go first, because PHP code inside them must not run.
     */
    private function removeComments(string $source): string
    {
        $clean = (string) \preg_replace_callback(
            '/\{\{--.*?--\}\}/s',
            static fn(array $found): string => \str_repeat("\n", \substr_count($found[0], "\n")),
            $source,
        );
        $open = \strpos($clean, '{{--');
        if ($open !== false) {
            throw new RunnerException('The comment {{-- has no --}}.', $this->file, 1 + \substr_count($clean, "\n", 0, $open));
        }

        return $clean;
    }

    // ---- HTML --------------------------------------------------------------------------------------------------------

    private function readHtml(string $html, int $line): void
    {
        [$this->html, $this->at, $this->line, $this->partEnd] = [$html, 0, $line, 0];
        while (\preg_match(self::PLACE, $this->html, $found, \PREG_OFFSET_CAPTURE, $this->at) === 1) {
            $this->copy($found[0][1] - $this->at);
            $isRead = match ($found[0][0]) {
                '{{' => $this->readEcho('}}'),
                '{!!' => $this->readEcho('!!}'),
                '@' => $this->readAt(),
                default => $this->readTag($found[0][0]),
            };
            if (!$isRead) {
                // An ordinary text that only looks like a directive.
                $this->copy(\strlen($found[0][0]));
            }
        }
        $this->copy(\strlen($this->html) - $this->at);
    }

    /**
     * Copies the next characters to the result as ordinary HTML.
     */
    private function copy(int $length): void
    {
        $text = $this->skip($length);
        $this->context->read($text);
        $this->code .= $text;
    }

    /**
     * Moves behind the next characters and returns them.
     */
    private function skip(int $length): string
    {
        $text = \substr($this->html, $this->at, $length);
        $this->at += $length;
        $this->line += \substr_count($text, "\n");

        return $text;
    }

    /**
     * Adds PHP code in place of a part of the template, with the same number of lines.
     */
    private function put(string $php, string $replaced): void
    {
        $lines = \max(0, \substr_count($replaced, "\n") - \substr_count($php, "\n"));
        $this->code .= '<?php ' . $php . \str_repeat("\n", $lines) . ' ?>';
        $this->partEnd = $this->at;
    }

    /**
     * Adds code that prints a value. PHP drops a line break after `?>`, so the code prints it itself.
     */
    private function putEcho(string $expression, string $replaced): void
    {
        $isLineEnd = \preg_match('/\G\r?\n/', $this->html, $found, 0, $this->at) === 1;
        $this->put('echo ' . $expression . ($isLineEnd ? ', "' . \addcslashes($found[0], "\r\n") . '"' : '') . ';', $replaced);
        $this->context->insertValue();
    }

    /**
     * Reads `{{ $expression }}`, `{{key}}` or `{!! ... !!}`.
     */
    private function readEcho(string $closing): bool
    {
        $line = $this->line;
        $opening = $closing === '}}' ? 2 : 3;
        if ($closing === '}}' && ($this->html[$this->at + 2] ?? '') === '{') {
            // {{{key}}} is never touched.
            $end = \strpos($this->html, '}}}', $this->at);
            $this->copy($end === false ? 3 : $end + 3 - $this->at);

            return true;
        }

        $isShort = \preg_match('/\G' . \substr(Quick::PLACEHOLDER, 1, -1) . '/', $this->html, $found, 0, $this->at) === 1;
        [$prefix, $inside] = Quick::splitPrefix($isShort ? ($found[3] ?? $found[2] ?? '') : '');
        if ($isShort && !self::isPhp($inside)) {
            if (!$this->isQuickOn && $inside !== 'content') {
                return false;
            }
            $this->putKey($this->skip(\strlen($found[0])), $prefix, $inside, isset($found[3]), $line);

            return true;
        }

        $end = RunnerReader::find($this->html, $this->at + $opening, $closing);
        if ($end === null) {
            return false;
        }
        [$prefix, $inside] = Quick::splitPrefix(\substr($this->html, $this->at + $opening, $end - $this->at - $opening));
        if (!self::isPhp($inside)) {
            return false;
        }

        $placeholder = $this->skip($end + \strlen($closing) - $this->at);
        $expression = \rtrim($inside, "; \t\r\n");
        if ($prefix === '' && $this->context->isInTag() && \str_starts_with($expression, '$attributes')) {
            $this->putEcho("\$__runner->attributes({$expression})", $placeholder);

            return true;
        }
        if ($closing !== '}}' && $prefix !== '') {
            throw QuickException::because($placeholder, "{$prefix}: works only in {{ }}.")->inFile($this->file, $line);
        }
        $this->checkPlace($placeholder, $prefix, $expression, $closing !== '}}', $line);
        $this->putEcho("\$__runner->write({$expression}, " . $this->flags($placeholder, null, $prefix, $closing !== '}}') . ')', $placeholder);

        return true;
    }

    private function putKey(string $placeholder, string $prefix, string $inside, bool $isRaw, int $line): void
    {
        if ($inside === 'content' && $prefix === '' && !$isRaw) {
            $this->putEcho('$__runner->content(\get_defined_vars())', $placeholder);
            return;
        }
        if ($isRaw && $prefix !== '') {
            throw QuickException::because($placeholder, "{$prefix}: works only in {{ }}.")->inFile($this->file, $line);
        }
        $this->checkPlace($placeholder, $prefix, $inside, $isRaw, $line);
        $flags = $this->flags($placeholder, '\get_defined_vars()', $prefix, $isRaw);
        $this->putEcho('$__runner->fill(' . self::text($inside) . ", {$flags})", $placeholder);
    }

    /**
     * Common arguments of `RunnerPage::write()` and `RunnerPage::fill()`.
     */
    private function flags(string $placeholder, ?string $variables, string $prefix, bool $isRaw): string
    {
        $shown = ShortText::of((string) \preg_replace('/\s+/', ' ', $placeholder), 100);

        return self::text($shown)
            . ($variables === null ? '' : ", {$variables}")
            . ($prefix === '' ? '' : ", '{$prefix}'")
            . ($this->context->isInAttribute() ? ', isInAttribute: true' : '')
            . ($isRaw ? ', isRaw: true' : '');
    }

    private function checkPlace(string $placeholder, string $prefix, string $key, bool $isRaw, int $line): void
    {
        $problem = $isRaw ? null : $this->context->problem($prefix, $key);
        if ($problem !== null) {
            throw QuickException::because($placeholder, $problem)->inFile($this->file, $line);
        }
    }

    /**
     * Tells apart `{{ $user->name }}`, `{{ count($items) }}` and a Quick key such as `{{products.0.name}}`.
     */
    private static function isPhp(string $inside): bool
    {
        if (\preg_match('/\$|->|::/', $inside) === 1) {
            return true;
        }

        return !Quick::isKey($inside) && \preg_match('/^\s*(?:[!(\[\'"]|\\\\?[A-Za-z_][\w\\\\]*\s*\()/', $inside) === 1;
    }

    // ---- Directives --------------------------------------------------------------------------------------------------

    private function readAt(): bool
    {
        // The @ in shop@example.com and shop@{{domain}} is a part of an address.
        if (\preg_match('/\G(?<![\w.\-\x80-\xff])@(?=\{\{|\{!!)/', $this->html, $found, 0, $this->at) === 1) {
            $isRaw = $this->html[$this->at + 2] === '!';
            $end = \strpos($this->html, $isRaw ? '!!}' : '}}', $this->at);
            if ($end === false) {
                return false;
            }
            $this->skip(1);
            $this->code .= $this->skip($end + ($isRaw ? 3 : 2) - $this->at);
            $this->context->insertValue();

            return true;
        }
        if (\preg_match('/\G@(@?)([A-Za-z]\w*)/', $this->html, $found, 0, $this->at) !== 1) {
            return false;
        }

        [$written, $escape, $name] = $found;
        $isAfterWord = $this->at > $this->partEnd && \preg_match('/\w/', $this->html[$this->at - 1]) === 1;
        if ($isAfterWord && !$this->isDirectiveAfterWord($name)) {
            return false;
        }
        $isOwn = \in_array($name, $this->runner->directives(), true);
        $condition = \str_starts_with($name, 'end') ? \substr($name, 3) : $name;
        $isCondition = \in_array($condition, $this->runner->conditions(), true);
        $kind = self::DIRECTIVES[$name] ?? ($isOwn || ($isCondition && $condition === $name) ? '?' : ($isCondition ? '' : null));
        if ($kind === null) {
            return false;
        }
        if ($escape !== '') {
            $this->skip(1);
            $this->copy(\strlen($written) - 1);

            return true;
        }

        return $this->readDirective($name, $kind, \strlen($written), $isOwn, $isCondition);
    }

    /**
     * Tells apart `Hello@endif` and an address such as `ola@if.pl`.
     */
    private function isDirectiveAfterWord(string $name): bool
    {
        $next = $this->at + 1 + \strlen($name);
        $isInside = $this->blocks !== []
            && (\str_starts_with($name, 'end') || \in_array($name, ['else', 'show', 'default', 'break', 'continue', 'empty'], true))
            && \preg_match('/\G[.\-]\w/', $this->html, $found, 0, $next) !== 1;

        return $isInside || \preg_match(\in_array($name, self::NEVER_TEXT, true) ? '/\G\s*\(/' : '/\G\(/', $this->html, $found, 0, $next) === 1;
    }

    private function readDirective(string $name, string $kind, int $length, bool $isOwn, bool $isCondition): bool
    {
        $line = $this->line;
        $next = $this->at + $length;
        $arguments = null;
        // A space before the bracket is allowed only where arguments are required: "@auth (text)" is a directive and a text.
        if ($kind !== '' && \preg_match($kind === '(' ? '/\G\s*\(/' : '/\G\(/', $this->html, $found, 0, $next) === 1) {
            $start = $next + \strlen($found[0]);
            $end = RunnerReader::find($this->html, $start, ')')
                ?? throw new RunnerException("@{$name} has no closing bracket.", $this->file, $line);
            $arguments = \trim(\substr($this->html, $start, $end - $start));
            $length = $end + 1 - $this->at;
        }
        if ($kind === '(' && ($arguments ?? '') === '') {
            // Libraries such as Alpine have attributes like @error="...".
            $isAttribute = \preg_match('/\G[=.:\-]/', $this->html, $found, 0, $next) === 1;
            if (!$isAttribute && ($arguments !== null || \in_array($name, self::NEVER_TEXT, true))) {
                throw new RunnerException("@{$name} needs a value in brackets.", $this->file, $line);
            }

            return false;
        }
        if ($this->isOnlyText($name, $arguments)) {
            return false;
        }

        $written = $this->skip($length);
        if ($name === 'verbatim' || ($name === 'php' && $arguments === null)) {
            $this->readRaw($name, $written, $line);

            return true;
        }

        $arguments ??= '';
        if ($isOwn) {
            $this->assertPlace("@{$name}", $line);
            $value = "\$__runner->custom('{$name}'" . ($arguments === '' ? '' : ", {$arguments}") . ')';
            $this->putEcho("\$__runner->write({$value}, " . $this->flags("@{$name}", null, '', false) . ')', $written);
        } elseif ($isCondition) {
            if (\str_starts_with($name, 'end') && !\in_array($name, $this->runner->conditions(), true)) {
                $this->close($name, $line);
                $this->put('endif;', $written);
            } else {
                $this->open($name, ["end{$name}"], $line);
                $this->put("if (\$__runner->condition('{$name}'" . ($arguments === '' ? '' : ", {$arguments}") . ')):', $written);
            }
        } else {
            $this->directive($name, $arguments, $written, $line);
        }

        return true;
    }

    /**
     * Words such as `@default` in a comment of JavaScript, which mean something only inside another directive.
     */
    private function isOnlyText(string $name, ?string $arguments): bool
    {
        return match ($name) {
            'default' => \array_last($this->blocks)?->name !== 'switch',
            'break', 'continue' => !\array_any(
                $this->blocks,
                static fn(RunnerBlock $one): bool => $one->isLoop() || ($name === 'break' && $one->name === 'switch'),
            ),
            'empty' => $arguments === null && \array_last($this->blocks)?->name !== 'forelse',
            default => false,
        };
    }

    /**
     * Reads the text up to the end of `@verbatim` or `@php`.
     */
    private function readRaw(string $name, string $written, int $line): void
    {
        $end = \strpos($this->html, "@end{$name}", $this->at);
        if ($end === false) {
            throw new RunnerException("@{$name} has no @end{$name}.", $this->file, $line);
        }
        if ($name === 'verbatim') {
            $this->copy($end - $this->at);
            $this->skip(\strlen('@endverbatim'));
            $this->partEnd = $this->at;
            return;
        }
        $code = $this->skip($end - $this->at);
        $this->put(\trim($code, " \t"), $written . $code);
        $this->skip(\strlen('@endphp'));
        $this->partEnd = $this->at;
    }

    private function directive(string $name, string $arguments, string $written, int $line): void
    {
        match ($name) {
            'if' => $this->openIf($name, "({$arguments})", $written, $line),
            'unless' => $this->openIf($name, "!({$arguments})", $written, $line),
            'isset' => $this->openIf($name, "isset({$arguments})", $written, $line),
            'empty' => $arguments === '' ? $this->emptyLoop($written, $line) : $this->openIf($name, "empty({$arguments})", $written, $line),
            'auth' => $this->openIf($name, '$__runner->isSignedIn()', $written, $line),
            'guest' => $this->openIf($name, '!$__runner->isSignedIn()', $written, $line),
            'can' => $this->openIf($name, "\\can({$arguments})", $written, $line),
            'cannot' => $this->openIf($name, "!\\can({$arguments})", $written, $line),
            'canany' => $this->openIf($name, "\$__runner->canAny({$arguments})", $written, $line),
            'env' => $this->openIf($name, "\$__runner->isEnvironment({$arguments})", $written, $line),
            'production' => $this->openIf($name, "\$__runner->isEnvironment('production')", $written, $line),
            'hasSection' => $this->openIf($name, "\$__runner->hasSection({$arguments})", $written, $line, 'endif'),
            'sectionMissing' => $this->openIf($name, "!\$__runner->hasSection({$arguments})", $written, $line, 'endif'),
            'once' => $this->openIf($name, '$__runner->once(' . $this->place() . ')', $written, $line),
            'error' => $this->openMessage($name, "\$__runner->error({$arguments}) ?: null", $written, $line),
            'flash' => $this->openMessage($name, "\$__runner->flash({$arguments})", $written, $line),
            'else', 'elseif' => $this->orElse($name, $arguments, $written, $line),
            'endif', 'endunless', 'endisset', 'endempty', 'endauth', 'endguest', 'endcan', 'endcannot', 'endcanany', 'endenv',
            'endproduction', 'endonce' => $this->closeWith($name, 'endif;', $written, $line),
            'enderror', 'endflash' => $this->closeMessage($name, $written, $line),
            'switch' => $this->openSwitch($arguments, $written, $line),
            'case', 'default' => $this->switchCase($name, $arguments, $written, $line),
            'endswitch' => $this->closeWith($name, 'endswitch;', $written, $line),
            'foreach', 'forelse' => $this->openLoop($name, $arguments, $written, $line),
            'endforeach', 'endforelse' => $this->closeLoop($name, $written, $line),
            'for', 'while' => $this->openWith($name, ["end{$name}"], "{$name} ({$arguments}):", $written, $line),
            'endfor', 'endwhile' => $this->closeWith($name, "{$name};", $written, $line),
            'break', 'continue' => $this->put($this->jump($name, $arguments), $written),
            'extends' => $this->put("\$__runner->extends({$arguments});", $written),
            'section' => $this->section($arguments, $written, $line),
            'endsection' => $this->closePart($name, '$__runner->endSection();', $written, $line),
            'show' => $this->show($written, $line),
            'parent' => $this->putEcho('$__runner->parent()', $written),
            'yield', 'stack' => $this->putPart($name, $arguments, $written, $line),
            'push', 'prepend' => $this->openPart($name, ["end{$name}"], '$__runner->startPush();', $written, $line, $arguments),
            'pushOnce' => $this->openPart(
                $name,
                ['endPushOnce'],
                'if ($__runner->once(' . $this->place() . ')): $__runner->startPush();',
                $written,
                $line,
                $arguments,
            ),
            'endpush', 'endprepend', 'endPushOnce' => $this->endPush($name, $written, $line),
            'include', 'includeIf', 'includeWhen', 'includeFirst' => $this->include($name, $arguments, $written, $line),
            'includeUnless' => $this->include('includeWhen', '!' . $this->firstInBrackets($arguments), $written, $line),
            'each' => $this->putPart($name, $arguments, $written, $line),
            'component' => $this->openComponent($arguments, $written, $line),
            'endcomponent' => $this->endComponent($name, $written, $line),
            'slot' => $this->slot($arguments, $written, $line),
            'endslot' => $this->closePart($name, '$__runner->endSlot();', $written, $line),
            'props' => $this->put(
                "foreach (\$__runner->props({$arguments}, \\get_defined_vars()) as \$__name => \$__value) { \$\$__name = \$__value; } unset(\$__name, \$__value);",
                $written,
            ),
            'attributes' => $this->putAttributes(
                '$__runner->attributes($attributes ?? null' . ($arguments === '' ? '' : ", {$arguments}") . ')',
                $name,
                $written,
                $line,
            ),
            'csrf' => $this->putEcho('\\' . Form::class . '::csrfField()', $written),
            'field' => $this->putPart($name, $arguments, $written, $line),
            'allowed' => $this->putEcho("\$__runner->allowedOptions({$arguments})", $written),
            'class' => $this->putAttributes("\$__runner->classes({$arguments})", $name, $written, $line),
            'checked', 'selected', 'disabled', 'readonly', 'required' => $this->putAttributes("({$arguments}) ? '{$name}' : ''", $name, $written, $line),
            't' => $this->putValue("\\t({$arguments})", $name, '', $written, $line),
            'json' => $this->putValue($arguments, $name, 'js', $written, $line),
            'number', 'percent', 'money', 'date', 'time', 'dateTime', 'ago'
                => $this->putValue("\$__runner->format()->{$name}({$arguments})", $name, '', $written, $line),
            'head' => $arguments === ''
                ? $this->putEcho('$__runner->head()', $written)
                : $this->put("\$__runner->setHead({$arguments});", $written),
            'php' => $this->put("{$arguments};", $written),
            'use' => $this->put(self::import($arguments), $written),
            'dump' => $this->putEcho("\$__runner->dump({$arguments})", $written),
            default => throw new RunnerException("@{$name} closes nothing.", $this->file, $line),
        };
    }

    // ---- Conditions and loops ----------------------------------------------------------------------------------------

    /**
     * @param list<string> $ends
     */
    private function open(string $name, array $ends, int $line, string $value = ''): RunnerBlock
    {
        return $this->blocks[] = new RunnerBlock($name, $ends, $line, clone $this->context, $value);
    }

    private function close(string $end, int $line): RunnerBlock
    {
        $open = \array_pop($this->blocks);
        if ($open === null) {
            throw new RunnerException(self::label($end) . ' closes nothing.', $this->file, $line);
        }
        if (!\in_array($end, $open->ends, true)) {
            throw new RunnerException(
                self::label($end) . ' cannot stand here, because ' . self::label($open->name)
                    . " from line {$open->line} needs " . self::label($open->ends[0]) . ' first.',
                $this->file,
                $line,
            );
        }

        return $open;
    }

    /**
     * @param list<string> $ends
     */
    private function openWith(string $name, array $ends, string $php, string $written, int $line): void
    {
        $this->open($name, $ends, $line);
        $this->put($php, $written);
    }

    private function closeWith(string $name, string $php, string $written, int $line): void
    {
        $this->close($name, $line);
        $this->put($php, $written);
    }

    private function openIf(string $name, string $condition, string $written, int $line, string $end = ''): void
    {
        $this->openWith($name, [$end === '' ? "end{$name}" : $end], "if ({$condition}):", $written, $line);
    }

    private function orElse(string $name, string $arguments, string $written, int $line): void
    {
        $open = \array_last($this->blocks);
        $isAllowed = $open !== null && !$open->isLoop() && !$open->hasElse && \array_any(
            $open->ends,
            fn(string $end): bool => \in_array($end, [
                'endif', 'endunless', 'endisset', 'endempty', 'endauth', 'endguest', 'endcan', 'endcannot', 'endcanany',
                'endenv', 'endproduction', 'enderror', 'endflash',
            ], true) || \in_array(\substr($end, 3), $this->runner->conditions(), true),
        );
        if (!$isAllowed) {
            $reason = $open === null ? '.' : ', because ' . self::label($open->name) . " from line {$open->line} is open.";
            throw new RunnerException("@{$name} does not belong to any condition{$reason}", $this->file, $line);
        }
        $open->hasElse = $name === 'else';
        $this->context = clone $open->context;
        $this->put($name === 'else' ? 'else:' : "elseif ({$arguments}):", $written);
    }

    /**
     * Opens a condition with the variable `$message`, whose earlier value comes back at the end.
     */
    private function openMessage(string $name, string $value, string $written, int $line): void
    {
        $kept = '$__message' . ++$this->counter;
        $this->open($name, ["end{$name}"], $line, $kept);
        $this->put("{$kept} = \$message ?? null; if ((\$message = {$value}) !== null):", $written);
    }

    private function closeMessage(string $name, string $written, int $line): void
    {
        $kept = $this->close($name, $line)->value;
        $this->put("endif; \$message = {$kept};", $written);
    }

    private function openSwitch(string $arguments, string $written, int $line): void
    {
        $this->open('switch', ['endswitch'], $line);
        // PHP allows no text before the first case.
        \preg_match('/\G\s*/', $this->html, $space, 0, $this->at);
        $written .= $this->skip(\strlen($space[0] ?? ''));
        if (\preg_match('/\G@(?:case|default|endswitch)\b/', $this->html, $found, 0, $this->at) !== 1) {
            throw new RunnerException('After @switch there can be only @case or @default.', $this->file, $this->line);
        }
        $this->put("switch ({$arguments}):", $written);
    }

    private function switchCase(string $name, string $arguments, string $written, int $line): void
    {
        $open = \array_last($this->blocks);
        if ($open?->name !== 'switch') {
            throw new RunnerException("@{$name} works only inside @switch.", $this->file, $line);
        }
        $this->context = clone $open->context;
        $this->put($name === 'case' ? "case {$arguments}:" : 'default:', $written);
    }

    private function openLoop(string $name, string $arguments, string $written, int $line): void
    {
        // The last "as" outside brackets separates the list from the variables.
        $split = null;
        for ($at = 0; ($found = RunnerReader::find($arguments, $at, ' as ')) !== null; $at = $found + 1) {
            $split = $found;
        }
        if ($split === null) {
            throw new RunnerException("@{$name} needs a list and a variable, for example @{$name} (\$products as \$product).", $this->file, $line);
        }

        $loop = '$__loop' . ++$this->counter;
        $this->open($name, ["end{$name}"], $line, $loop);
        $list = \substr($arguments, 0, $split);
        $variables = \substr($arguments, $split + 3);
        $this->put("{$loop} = \$__runner->loop({$list}, \$loop ?? null); foreach ({$loop}->items() as{$variables}): \$loop = {$loop};", $written);
    }

    /**
     * The part of `@forelse` shown when the list is empty.
     */
    private function emptyLoop(string $written, int $line): void
    {
        $open = \array_last($this->blocks);
        if ($open === null || $open->hasElse) {
            throw new RunnerException('@empty is used twice in one @forelse.', $this->file, $line);
        }
        $open->hasElse = true;
        $this->context = clone $open->context;
        $this->put("endforeach; \$loop = {$open->value}->parent; if ({$open->value}->isEmpty()):", $written);
    }

    private function closeLoop(string $name, string $written, int $line): void
    {
        $open = $this->close($name, $line);
        $this->put($open->hasElse ? 'endif;' : "endforeach; \$loop = {$open->value}->parent;", $written);
    }

    private function jump(string $name, string $arguments): string
    {
        if (\ctype_digit($arguments)) {
            return "{$name} {$arguments};";
        }

        $levels = 1;
        foreach (\array_reverse($this->blocks) as $block) {
            if ($block->isLoop()) {
                break;
            }
            // In PHP "continue" inside "switch" would only leave the switch.
            $levels += $block->name === 'switch' && $name === 'continue' ? 1 : 0;
        }
        $jump = $levels === 1 ? "{$name};" : "{$name} {$levels};";

        return $arguments === '' ? $jump : "if ({$arguments}) { {$jump} }";
    }

    // ---- Layouts, parts and components -------------------------------------------------------------------------------

    /**
     * Opens a part of the page that is shown elsewhere, so its HTML starts anew.
     *
     * @param list<string> $ends
     */
    private function openPart(string $name, array $ends, string $php, string $written, int $line, string $value = ''): void
    {
        $this->open($name, $ends, $line, $value);
        $this->context = new QuickContext();
        $this->put($php, $written);
    }

    private function closePart(string $name, string $php, string $written, int $line): RunnerBlock
    {
        $open = $this->close($name, $line);
        $this->context = $open->context;
        $this->put($php, $written);

        return $open;
    }

    private function section(string $arguments, string $written, int $line): void
    {
        if (\count(RunnerReader::arguments($arguments)) > 1) {
            $this->put("\$__runner->section({$arguments});", $written);
            return;
        }
        $this->openPart('section', ['endsection', 'show'], "\$__runner->startSection({$arguments});", $written, $line);
    }

    private function show(string $written, int $line): void
    {
        $this->context = $this->close('show', $line)->context;
        $this->assertPlace('@show', $line);
        $this->putEcho('$__runner->endSection(true)', $written);
    }

    private function endPush(string $name, string $written, int $line): void
    {
        $stack = \array_last($this->blocks)->value ?? '';
        $end = "\$__runner->endPush({$stack}" . ($name === 'endprepend' ? ', true' : '') . ');';
        $this->closePart($name, $end . ($name === 'endPushOnce' ? ' endif;' : ''), $written, $line);
    }

    /**
     * Prints HTML made by a method of the page with the same name.
     */
    private function putPart(string $name, string $arguments, string $written, int $line): void
    {
        $this->assertPlace("@{$name}", $line);
        $this->putEcho("\$__runner->{$name}({$arguments})", $written);
    }

    private function include(string $name, string $arguments, string $written, int $line): void
    {
        $this->assertPlace("@{$name}", $line);
        $given = \implode(', ', RunnerReader::arguments($arguments));
        $this->putEcho("\$__runner->{$name}({$given}, variables: \\get_defined_vars())", $written);
    }

    private function firstInBrackets(string $arguments): string
    {
        $all = RunnerReader::arguments($arguments);

        return "({$all[0]})" . (isset($all[1]) ? ', ' . \implode(', ', \array_slice($all, 1)) : '');
    }

    private function openComponent(string $arguments, string $written, int $line): void
    {
        $this->assertPlace('@component', $line);
        $this->openPart('component', ['endcomponent'], "\$__runner->startComponent({$arguments});", $written, $line);
    }

    private function endComponent(string $end, string $written, int $line): void
    {
        $this->context = $this->close($end, $line)->context;
        $this->putEcho('$__runner->endComponent()', $written);
    }

    private function slot(string $arguments, string $written, int $line): void
    {
        $this->assertInComponent('@slot', $line);
        if (\count(RunnerReader::arguments($arguments)) > 1) {
            $this->put("\$__runner->slot({$arguments});", $written);
            return;
        }
        $this->openPart('slot', ['endslot'], "\$__runner->startSlot({$arguments});", $written, $line);
    }

    private function assertInComponent(string $what, int $line): void
    {
        $open = \array_last($this->blocks);
        if ($open === null || ($open->name !== 'component' && !\str_starts_with($open->name, 'x-'))) {
            throw new RunnerException("{$what} works only directly inside a component.", $this->file, $line);
        }
    }

    // ---- Tags <x-...> ------------------------------------------------------------------------------------------------

    private function readTag(string $start): bool
    {
        if (!$this->context->isInText()) {
            return false;
        }
        $line = $this->line;
        \preg_match('~\G</?(x-slot(?::([\w\-]+))?|x-[\w.\-]+)(?![\w:.\-])~', $this->html, $found, 0, $this->at);
        if ($found === []) {
            return false;
        }
        $name = \str_starts_with($found[1], 'x-slot:') ? 'x-slot' : $found[1];
        $written = $this->skip(\strlen($found[0]));

        if ($start[1] === '/') {
            if (\preg_match('/\G\s*>/', $this->html, $end, 0, $this->at) !== 1) {
                throw new RunnerException("</{$name} has no closing >.", $this->file, $line);
            }
            $written .= $this->skip(\strlen($end[0]));
            $name === 'x-slot'
                ? $this->closePart('/x-slot', '$__runner->endSlot();', $written, $line)
                : $this->endComponent("/{$name}", $written, $line);

            return true;
        }

        $attributes = $this->readAttributes($name, $line, $written);
        $isClosed = \str_ends_with($written, '/>');
        if ($name === 'x-slot') {
            $this->assertInComponent('<x-slot>', $line);
            $slot = isset($found[2]) ? self::text($found[2]) : ($attributes['name'][0] ?? null);
            if ($slot === null || $isClosed) {
                throw new RunnerException('Write a slot as <x-slot:title>...</x-slot>.', $this->file, $line);
            }
            $this->openPart($name, ['/x-slot'], "\$__runner->startSlot({$slot});", $written, $line);

            return true;
        }

        $data = [];
        $dynamic = [];
        foreach ($attributes as $attribute => [$value, $isDynamic]) {
            $data[] = self::text($attribute) . ' => ' . $value;
            if ($isDynamic) {
                $dynamic[] = self::text($attribute);
            }
        }
        $view = self::COMPONENTS . \str_replace('.', '/', \substr($name, 2));
        $php = "\$__runner->startComponent('{$view}', [" . \implode(', ', $data) . '], [' . \implode(', ', $dynamic) . ']);';
        $this->openPart($name, ["/{$name}"], $php, $written, $line);
        if ($isClosed) {
            $this->endComponent("/{$name}", '', $line);
        }

        return true;
    }

    /**
     * Reads attributes up to the end of the tag.
     *
     * @param string $written Text of the tag, to which the attributes are added
     * @return array<string, array{string, bool}> Name => PHP code of the value and whether it is not written in the template
     */
    private function readAttributes(string $tag, int $line, string &$written): array
    {
        $attributes = [];
        $pattern = '~\G(?:'
            . '\{\{\s*(?<passed>\$attributes\b[^}]*)\}\}'
            . '|:\$(?<same>[A-Za-z_]\w*)'
            . '|(?<name>' . self::ATTRIBUTE_NAME . ')(?:\s*=\s*(?:"(?<double>(?:\{\{.*?\}\}|[^"])*)"|\'(?<single>(?:\{\{.*?\}\}|[^\'])*)\'))?'
            . ')(?=[\s/>])~s';
        while (true) {
            \preg_match('/\G\s*/', $this->html, $space, 0, $this->at);
            $written .= $this->skip(\strlen($space[0] ?? ''));
            if (\preg_match('~\G/?>~', $this->html, $end, 0, $this->at) === 1) {
                $written .= $this->skip(\strlen($end[0]));

                return $attributes;
            }
            if (\preg_match($pattern, $this->html, $found, \PREG_UNMATCHED_AS_NULL, $this->at) !== 1) {
                throw new RunnerException(
                    "<{$tag}> has an attribute that cannot be read. Write name=\"text\", :name=\"\$value\" or {{ \$attributes }}.",
                    $this->file,
                    $line,
                );
            }
            $written .= $this->skip(\strlen($found[0]));
            if ($found['passed'] !== null) {
                $attributes['attributes'] = [\trim($found['passed']), true];
            } elseif ($found['same'] !== null) {
                $attributes[$found['same']] = ["\${$found['same']}", true];
            } else {
                $name = (string) $found['name'];
                $value = $found['double'] ?? $found['single'];
                if (\str_starts_with($name, ':') && !\str_starts_with($name, '::')) {
                    $attributes[\substr($name, 1)] = ['(' . ($value ?? 'null') . ')', true];
                } else {
                    $attributes[\str_starts_with($name, '::') ? \substr($name, 1) : $name] = $value === null ? ['true', false] : $this->joinText($value, $line);
                }
            }
        }
    }

    /**
     * Turns `Hello {{ $name }}` into PHP code.
     *
     * @return array{string, bool}
     */
    private function joinText(string $text, int $line): array
    {
        $parts = [];
        $isDynamic = false;
        for ($at = 0; ($start = \strpos($text, '{{', $at)) !== false; $at = $end + 2) {
            $end = RunnerReader::find($text, $start + 2, '}}');
            if ($end === null) {
                throw new RunnerException('{{ has no }} in an attribute of a component.', $this->file, $line);
            }
            $inside = \trim(\substr($text, $start + 2, $end - $start - 2));
            $parts[] = self::text(\html_entity_decode(\substr($text, $at, $start - $at), \ENT_QUOTES | \ENT_HTML5));
            $parts[] = self::isPhp($inside)
                ? $inside
                : '$__runner->value(' . self::text($inside) . ', ' . self::text("{{{$inside}}}") . ', \get_defined_vars())';
            $isDynamic = true;
        }
        $parts[] = self::text(\html_entity_decode(\substr($text, $at), \ENT_QUOTES | \ENT_HTML5));

        return $isDynamic ? ['$__runner->join(' . \implode(', ', $parts) . ')', true] : [$parts[0], false];
    }

    // ---- Printing ----------------------------------------------------------------------------------------------------

    private function putValue(string $expression, string $name, string $prefix, string $written, int $line): void
    {
        $this->checkPlace("@{$name}", $prefix, "@{$name}(...)", false, $line);
        $this->putEcho("\$__runner->write({$expression}, " . $this->flags("@{$name}", null, $prefix, false) . ')', $written);
    }

    /**
     * Prints whole attributes, so it must stand inside a tag.
     */
    private function putAttributes(string $expression, string $name, string $written, int $line): void
    {
        if (!$this->context->isInTag()) {
            throw new RunnerException("@{$name} works only inside a tag, for example <div @{$name}(...)>.", $this->file, $line);
        }
        $this->putEcho($expression, $written);
    }

    private function assertPlace(string $what, int $line): void
    {
        if ($this->context->problem('', $what) !== null) {
            throw new RunnerException(
                "{$what} cannot stand inside <script>, <style>, an address or a tag without quotes. Put the whole tag into that part instead.",
                $this->file,
                $line,
            );
        }
    }

    /**
     * Name of this place in the template, for parts shown once.
     */
    private function place(): string
    {
        return self::text($this->file . ':' . ++$this->counter);
    }

    /**
     * Makes `use App\Price as P;` of `'App\Price', 'P'`.
     */
    private static function import(string $arguments): string
    {
        $names = \array_map(static fn(string $one): string => \trim($one, '\'"\\ '), RunnerReader::arguments($arguments));

        return 'use ' . \implode(' as ', $names) . ';';
    }

    private static function text(string $text): string
    {
        return \var_export($text, true);
    }

    private static function label(string $name): string
    {
        return match (true) {
            \str_starts_with($name, '/') => "<{$name}>",
            \str_starts_with($name, 'x-') => "<{$name}>",
            default => "@{$name}",
        };
    }
}
