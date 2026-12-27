<?php

declare(strict_types=1);

namespace Atom\Runner;

use Atom\Atom;
use Atom\Config\DotConfig;
use Atom\Config\Settings;
use Atom\Filter\InputFilter;
use Atom\Form\Form;
use Atom\Head\HeadGenerate;
use Atom\Head\PageHead;
use Atom\Language\LocaleFormat;
use Atom\Model;
use Atom\Quick\Quick;
use Atom\Quick\QuickContext;
use Atom\Quick\QuickPath;
use Atom\Support\DataRegistry;
use Closure;

/**
 * State of one rendered page: its sections, stacks, components and layout. In a prepared template it is `$__runner`.
 *
 * Content that belongs elsewhere (`@yield`, `@stack`, `{{content}}`) is first printed as a random token and put in place by
 * `finish()`, so a stack in `<head>` also gets what was pushed later, and texts typed by visitors are never searched.
 */
final class RunnerPage
{
    private readonly string $marker;
    private readonly QuickPath $path;

    /** @var list<string|array{stack: string}> */
    private array $held = [];

    /** @var array<string, string> */
    private array $sections = [];

    /** @var list<string> */
    private array $openSections = [];

    /** @var array<string, list<string>> */
    private array $stacks = [];

    /** @var array<string, true> */
    private array $shownOnce = [];

    /** @var list<array{view: string, data: array<string, mixed>, dynamic: list<string>, slots: array<string, RunnerHtml>}> */
    private array $components = [];

    /** @var list<string> */
    private array $openSlots = [];

    /** @var array{string, array<string, mixed>}|null */
    private ?array $layout = null;

    /** @var list<array<string, mixed>> Values given to the templates that are being rendered, the innermost last */
    private array $given = [];

    /** @var array<string, mixed> Values given with `@head([...])` */
    private array $head = [];

    private ?string $content = null;
    private bool $isContentShown = false;

    /**
     * @param Closure(string, array<string, mixed>, self): string $render Renders another view as a part of this page
     * @param Closure(string): bool $exists Tells whether there is such a view
     * @param list<DataRegistry> $registries Values given to all views
     */
    public function __construct(
        private readonly Quick $quick,
        private readonly Runner $runner,
        private readonly Closure $render,
        private readonly Closure $exists,
        private readonly array $registries,
    ) {
        $this->marker = '%' . \bin2hex(\random_bytes(16));
        $this->path = new QuickPath($registries[0] ?? null);
    }

    // ---- Used by View ------------------------------------------------------------------------------------------------

    /**
     * Runs a prepared template that can use the given values also under names that are not correct names of variables.
     *
     * @param array<string, mixed> $values
     * @param Closure(): string $run
     */
    public function during(array $values, Closure $run): string
    {
        $this->given[] = $values;
        $level = \ob_get_level();
        try {
            return $run();
        } finally {
            // After an exception the parts that were being collected are still open.
            while (\ob_get_level() > $level) {
                \ob_end_clean();
            }
            \array_pop($this->given);
        }
    }

    /**
     * Returns the layout chosen with `@extends` and forgets it, because the layout may have its own one.
     *
     * @return array{string, array<string, mixed>}|null
     */
    public function takeLayout(): ?array
    {
        $layout = $this->layout;
        $this->layout = null;

        return $layout;
    }

    /**
     * Gives the text for `{{content}}` of the next layout.
     */
    public function setContent(string $content): void
    {
        $this->content = $content;
        $this->isContentShown = false;
    }

    public function isContentShown(): bool
    {
        return $this->isContentShown;
    }

    /**
     * Puts all parts in their places.
     */
    public function finish(string $html): string
    {
        return $this->putHeld($html, []);
    }

    /**
     * @param array<string, true> $open Stacks being put in place now
     */
    private function putHeld(string $html, array $open): string
    {
        if (!\str_contains($html, $this->marker)) {
            return $html;
        }

        return (string) \preg_replace_callback("/{$this->marker}\\[(\\d+|parent)\\]/", function (array $found) use ($open): string {
            // There is no section above, so @parent has nothing to show.
            $part = $found[1] === 'parent' ? '' : $this->held[(int) $found[1]];
            if (\is_string($part)) {
                return $this->putHeld($part, $open);
            }
            $name = $part['stack'];
            if (isset($open[$name])) {
                throw new RunnerException("The stack \"{$name}\" contains itself.");
            }

            return $this->putHeld(\implode('', $this->stacks[$name] ?? []), [...$open, $name => true]);
        }, $html);
    }

    /**
     * @param string|array{stack: string} $part
     */
    private function hold(string|array $part): string
    {
        $this->held[] = $part;

        return $this->marker . '[' . (\count($this->held) - 1) . ']';
    }

    // ---- Values ------------------------------------------------------------------------------------------------------

    /**
     * Writes the value of `{{ $expression }}`.
     */
    public function write(mixed $value, string $placeholder, string $prefix = '', bool $isInAttribute = false, bool $isRaw = false): string
    {
        if ($value instanceof RunnerHtml && $prefix === '') {
            $isRaw = $isRaw || !$isInAttribute;
        }

        return $this->quick->write($value, $placeholder, $prefix, $isInAttribute, $isRaw || !$this->quick->escapesHtml);
    }

    /**
     * Writes the value of a Quick key, such as `{{products.0.name}}`. Variables of the template come first.
     *
     * @param array<string, mixed> $variables
     */
    public function fill(
        string $inside,
        string $placeholder,
        array $variables,
        string $prefix = '',
        bool $isInAttribute = false,
        bool $isRaw = false,
    ): string {
        return $this->write($this->value($inside, $placeholder, $variables, $prefix), $placeholder, $prefix, $isInAttribute, $isRaw);
    }

    /**
     * @param array<string, mixed> $variables
     */
    public function value(string $inside, string $placeholder, array $variables, string $prefix = ''): mixed
    {
        $registries = \array_map(static fn(DataRegistry $registry): array => $registry->toArray(), $this->registries);

        $sources = [self::visible($variables), \array_last($this->given) ?? [], ...$registries];

        return $this->quick->value($inside, $placeholder, $prefix, $sources, $this->path);
    }

    /**
     * Joins the parts of an attribute given to a component, such as `title="Hello {{ $name }}"`. They are escaped later.
     */
    public function join(mixed ...$parts): string
    {
        return \implode('', \array_map(fn(mixed $part): string => $this->quick->write($part, 'The attribute', isRaw: true), $parts));
    }

    // ---- Layouts -----------------------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $data
     */
    public function extends(string $layout, array $data = []): void
    {
        $this->layout = [$layout, $data];
    }

    /**
     * Prints the view inside its layout, or the value named `content` in a file that is not a layout.
     *
     * @param array<string, mixed> $variables
     */
    public function content(array $variables): string
    {
        if ($this->content === null || \count($this->given) > 1) {
            return $this->fill('content', '{{content}}', $variables);
        }
        $this->isContentShown = true;

        return $this->hold($this->content);
    }

    public function section(string $name, mixed $value): void
    {
        $this->addSection($name, $this->write($value, "@section('{$name}')"));
    }

    public function startSection(string $name): void
    {
        $this->openSections[] = $name;
        \ob_start();
    }

    /**
     * Ends a section, and with `@show` also returns it.
     */
    public function endSection(bool $isShown = false): string
    {
        $name = (string) \array_pop($this->openSections);
        $this->addSection($name, (string) \ob_get_clean());

        return $isShown ? $this->hold($this->sections[$name]) : '';
    }

    /**
     * The view runs before its layout, so its section stays and only `@parent` in it is replaced with the one of the layout.
     */
    private function addSection(string $name, string $html): void
    {
        $this->sections[$name] = isset($this->sections[$name])
            ? \str_replace($this->parent(), $html, $this->sections[$name])
            : $html;
    }

    public function parent(): string
    {
        return $this->marker . '[parent]';
    }

    public function yield(string $name, mixed $default = ''): string
    {
        $html = $this->write($default, "@yield('{$name}')");

        return $this->hold(isset($this->sections[$name]) ? \str_replace($this->parent(), $html, $this->sections[$name]) : $html);
    }

    public function hasSection(string $name): bool
    {
        return \trim($this->sections[$name] ?? '') !== '';
    }

    // ---- Stacks ------------------------------------------------------------------------------------------------------

    public function startPush(): void
    {
        \ob_start();
    }

    public function endPush(string $name, bool $isFirst = false): void
    {
        $html = (string) \ob_get_clean();
        $this->stacks[$name] = $isFirst ? [$html, ...$this->stacks[$name] ?? []] : [...$this->stacks[$name] ?? [], $html];
    }

    public function stack(string $name): string
    {
        return $this->hold(['stack' => $name]);
    }

    /**
     * Tells whether the place in a template is shown for the first time on this page.
     */
    public function once(string $place): bool
    {
        if (isset($this->shownOnce[$place])) {
            return false;
        }

        return $this->shownOnce[$place] = true;
    }

    // ---- Parts and components ----------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $variables Variables of the template that includes the view
     */
    public function include(string $view, array $data = [], array $variables = []): string
    {
        // The loop belongs to the template that runs it.
        return ($this->render)($view, [...\array_last($this->given) ?? [], ...self::visible($variables), ...$data], $this);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $variables
     */
    public function includeIf(string $view, array $data = [], array $variables = []): string
    {
        return ($this->exists)($view) ? $this->include($view, $data, $variables) : '';
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $variables
     */
    public function includeWhen(bool $isShown, string $view, array $data = [], array $variables = []): string
    {
        return $isShown ? $this->include($view, $data, $variables) : '';
    }

    /**
     * Includes the first of the views that exists.
     *
     * @param list<string> $views
     * @param array<string, mixed> $data
     * @param array<string, mixed> $variables
     */
    public function includeFirst(array $views, array $data = [], array $variables = []): string
    {
        $view = \array_find($views, $this->exists)
            ?? throw new RunnerException('@includeFirst found none of the views: ' . \implode(', ', $views) . '.');

        return $this->include($view, $data, $variables);
    }

    /**
     * Shows a view for every element, or another one when there are none.
     */
    public function each(string $view, mixed $items, string $name = 'item', string $emptyView = ''): string
    {
        $loop = $this->loop($items, null);
        $html = '';
        foreach ($loop->items() as $key => $item) {
            $html .= ($this->render)($view, ['key' => $key, $name => $item, 'loop' => $loop], $this);
        }

        return $loop->isEmpty() && $emptyView !== '' ? ($this->render)($emptyView, [], $this) : $html;
    }

    public function loop(mixed $items, mixed $parent): RunnerLoop
    {
        if (!\is_iterable($items)) {
            throw new RunnerException('A loop needs a list, but got ' . \get_debug_type($items) . '.');
        }

        return new RunnerLoop($items, $parent instanceof RunnerLoop ? $parent : null);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $dynamic Names of values that are not written in the template
     */
    public function startComponent(string $view, array $data = [], ?array $dynamic = null): void
    {
        $dynamic ??= \array_keys($data);
        $passed = $data['attributes'] ?? null;
        if ($passed instanceof RunnerAttributes) {
            unset($data['attributes']);
            $data = [...$passed->all(), ...$data];
            $dynamic = [...$dynamic, ...\array_filter(\array_keys($passed->all()), $passed->isDynamic(...))];
        }
        $this->components[] = ['view' => $view, 'data' => $data, 'dynamic' => $dynamic, 'slots' => []];
        \ob_start();
    }

    public function startSlot(string $name): void
    {
        $this->openSlots[] = $name;
        \ob_start();
    }

    public function endSlot(): void
    {
        $this->slot((string) \array_pop($this->openSlots), new RunnerHtml(\trim((string) \ob_get_clean())));
    }

    public function slot(string $name, mixed $value): void
    {
        $last = \array_key_last($this->components) ?? throw new RunnerException("@slot('{$name}') works only inside a component.");
        $this->components[$last]['slots'][self::variable($name)] = $value instanceof RunnerHtml
            ? $value
            : new RunnerHtml($this->write($value, "@slot('{$name}')"));
    }

    public function endComponent(): string
    {
        $content = new RunnerHtml(\trim((string) \ob_get_clean()));
        ['view' => $view, 'data' => $data, 'dynamic' => $dynamic, 'slots' => $slots] = \array_pop($this->components)
            ?? throw new RunnerException('A component was closed, but none is open.');
        $values = [];
        foreach ($data as $name => $value) {
            $values[self::variable($name)] = $value;
        }

        return ($this->render)($view, [
            ...$values,
            ...$slots,
            'slot' => $content,
            'attributes' => new RunnerAttributes($data, $dynamic),
        ], $this);
    }

    /**
     * Separates the values that a component names in `@props` from attributes for its element.
     *
     * @param array<int|string, mixed> $wanted `['title', 'type' => 'info']`: a name without a default value is required
     * @param array<string, mixed> $variables
     * @return array<string, mixed> New variables
     */
    public function props(array $wanted, array $variables): array
    {
        $attributes = $variables['attributes'] ?? null;
        $attributes = $attributes instanceof RunnerAttributes ? $attributes : new RunnerAttributes();
        $new = [];
        $names = [];
        foreach ($wanted as $name => $default) {
            $isRequired = \is_int($name);
            $name = $isRequired ? Settings::text($default) : $name;
            $variable = self::variable($name);
            $written = \array_filter(\array_keys($attributes->all()), static fn(string $one): bool => self::variable($one) === $variable);
            $names = [...$names, ...$written];
            if (\array_key_exists($variable, $variables)) {
                continue;
            }
            $new[$variable] = $isRequired ? throw new RunnerException("The component needs a value \"{$name}\".") : $default;
        }

        return [...$new, 'attributes' => $attributes->except(...$names)];
    }

    /**
     * @param array<string, mixed> $defaults
     */
    public function attributes(mixed $attributes, array $defaults = []): string
    {
        if (!$attributes instanceof RunnerAttributes) {
            throw new RunnerException('Attributes can be printed only inside a component.');
        }

        $attributes = $attributes->merge($defaults);
        $html = [];
        foreach ($attributes->all() as $name => $value) {
            if (\preg_match('/^[^\s"\'<>\/=\x00-\x1f]+$/', $name) !== 1) {
                throw new RunnerException("\"{$name}\" is not a correct name of an attribute.");
            }
            if ($value === null || $value === false) {
                continue;
            }
            if ($value === true) {
                $html[] = $name;
                continue;
            }
            $kind = $attributes->isDynamic($name) ? QuickContext::kindOf($name) : 'text';
            if ($kind === 'code') {
                throw new RunnerException("A value for the attribute {$name} is not safe here. Write {$name} in the tag of the component itself.");
            }
            $value = $name === 'class' ? RunnerAttributes::classes($value) : $value;
            $text = $this->quick->write($value, "The attribute {$name}", $kind === 'url' ? 'url' : '');
            $html[] = "{$name}=\"{$text}\"";
        }

        return \implode(' ', $html);
    }

    // ---- Forms, people and formats -----------------------------------------------------------------------------------

    public function classes(mixed $classes): string
    {
        return 'class="' . InputFilter::escapeHtml(RunnerAttributes::classes($classes)) . '"';
    }

    public function field(Model $model, string $attribute): string
    {
        return (string) new Form()->autoField($model, $attribute);
    }

    public function error(Model $model, string $attribute): string
    {
        return $model->getFirstError($attribute);
    }

    public function flash(string $key): mixed
    {
        $message = Atom::$app->session?->getFlash($key);

        return $message === false ? null : $message;
    }

    public function isSignedIn(): bool
    {
        return isset(Atom::$app) && Atom::$app->user !== null;
    }

    /**
     * @param list<string> $permissions
     */
    public function canAny(array $permissions, mixed $about = null, string $in = ''): bool
    {
        return \array_any($permissions, static fn(string $permission): bool => \can($permission, $about, $in));
    }

    /**
     * @param string|list<string> $names
     */
    public function isEnvironment(string|array $names, string ...$more): bool
    {
        return \in_array(Settings::text(DotConfig::get('app.env', 'production')), [...(array) $names, ...$more], true);
    }

    /**
     * Options of a select field from the table `allowed_values`.
     *
     * @param int|string|null $current Value of the edited row
     */
    public function allowedOptions(string $list, int|string|null $current = null): string
    {
        $values = \allowed($list);
        $chosen = $current === null ? null : $values->find($current)?->id;
        $html = '';
        foreach ($values->options($current) as $id => $label) {
            $html .= '<option value="' . $id . '"' . ($id === $chosen ? ' selected' : '') . '>' . InputFilter::escapeHtml($label) . '</option>';
        }

        return $html;
    }

    public function format(): LocaleFormat
    {
        $translator = isset(Atom::$app) ? Atom::$app->translator : null;

        return $translator?->format() ?? throw new RunnerException('Numbers and dates need the module Translation (MODULE_TRANSLATION=true).');
    }

    /**
     * Sets the title, description and other tags of the page: `@head(['title' => 'Cart'])`. The page runs before its
     * layout, so a value given in the layout is used only when the page gives none.
     *
     * @param array<string, mixed> $values
     */
    public function setHead(array $values): void
    {
        PageHead::assertKeys($values);
        $this->head += \array_filter($values, static fn(mixed $value): bool => $value !== null && $value !== '');
    }

    public function hasHead(): bool
    {
        return $this->head !== [];
    }

    /**
     * Title given with `@head([...])`.
     */
    public function title(): ?string
    {
        return isset($this->head['title']) ? $this->headValue('title', $this->head['title']) : null;
    }

    /**
     * Tags for `<head>`: those of the whole site with the values of this page.
     */
    public function head(): string
    {
        $app = Atom::$app;
        $values = $this->head;
        foreach (HeadGenerate::PLACEHOLDERS as $key => $placeholder) {
            $name = \trim($placeholder, '{}');
            $given = \array_last($this->given) ?? [];
            if (!isset($values[$key]) && $this->quick->has($name, $given, $this->registries)) {
                $values[$key] = $this->value($name, $placeholder, []);
            }
        }
        $values = \array_map(fn(mixed $value, string $key): string => $this->headValue($key, $value), $values, \array_keys($values))
            |> (static fn(array $texts): array => \array_combine(\array_keys($values), $texts));

        $tags = $app->headTag;
        if ($tags === '') {
            $tags = '<meta charset="UTF-8">' . "\n"
                . '<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">' . "\n"
                . $app->translator?->headTags();
            $values += ['title' => Settings::text(DotConfig::get('app.name', ''))];
        }

        // Held, because the values may be texts typed by visitors.
        return $this->hold(PageHead::apply($tags, $values));
    }

    private function headValue(string $key, mixed $value): string
    {
        $isAddress = \in_array($key, PageHead::ADDRESSES, true);
        $text = $this->quick->write($value, "@head(['{$key}' => ...])", $isAddress ? 'url' : '', isRaw: true);
        // Search engines and social media need the whole address.
        $isPath = $isAddress && \str_starts_with($text, '/') && !\str_starts_with($text, '//');

        return $isPath ? \rtrim(Settings::text(DotConfig::get('app.uri', '')), '/') . $text : \trim((string) \preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Shows a value only when `APP_DEBUG=true`.
     */
    public function dump(mixed ...$values): string
    {
        if (!(bool) DotConfig::get('app.debug', false)) {
            return '';
        }

        return \implode('', \array_map(
            static fn(mixed $value): string => '<pre>' . InputFilter::escapeHtml(\print_r($value ?? 'null', true)) . '</pre>',
            $values,
        ));
    }

    public function custom(string $name, mixed ...$arguments): mixed
    {
        return $this->runner->call($name, ...$arguments);
    }

    public function condition(string $name, mixed ...$arguments): bool
    {
        return $this->runner->test($name, ...$arguments);
    }

    /**
     * Leaves out variables used by the template engine.
     *
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private static function visible(array $variables): array
    {
        return \array_filter($variables, static fn(string $name): bool => !\str_starts_with($name, '__'), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * Name of the variable for `user-name`: `userName`.
     */
    private static function variable(string $name): string
    {
        return \lcfirst(\str_replace(' ', '', \ucwords(\str_replace('-', ' ', $name))));
    }
}
