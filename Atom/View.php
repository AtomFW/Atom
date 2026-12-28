<?php

declare(strict_types=1);

namespace Atom;

use Atom\Head\HeadGenerate;
use Atom\HttpFoundation\ResponseFormat;
use Atom\Quick\Quick;
use Atom\Quick\QuickCompiler;
use Atom\Quick\QuickException;
use Atom\Runner\Runner;
use Atom\Runner\RunnerCompiler;
use Atom\Runner\RunnerException;
use Atom\Runner\RunnerPage;
use Atom\Support\DataRegistry;
use Error;
use ErrorException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Renders views from `resources/Views`: Runner templates (`shop/cart.runner.php`) and plain PHP files (`shop/cart.php`).
 *
 * Both are called by the same name, `shop/cart` or `shop.cart`. When both exist, the Runner template is used.
 */
class View
{
    public const string RUNNER_EXTENSION = '.runner.php';

    public string $title = '';

    private DataRegistry $viewData;
    private Quick $quick;
    private Runner $runner;

    public function __construct(?DataRegistry $viewData = null, ?Quick $quick = null, ?Runner $runner = null)
    {
        $this->viewData = $viewData ?? new DataRegistry();
        $this->quick = $quick ?? Quick::fromConfig();
        $this->runner = $runner ?? new Runner();
    }

    public function __clone()
    {
        $this->viewData = clone $this->viewData;
    }

    /**
     * Returns the view-scoped dot-notation `DataRegistry`.
     */
    public function data(): DataRegistry
    {
        return $this->viewData;
    }

    /**
     * Assigns one dot-path (`'jakaśAplikacja.core.version'`, `'1.0.0'`) or an array of dot-paths
     * so `{{jakaśAplikacja.core.version}}` is automatically replaced in HTML templates.
     *
     * @param string|array<string, mixed> $keyOrMap
     */
    public function assign(string|array $keyOrMap, mixed $value = null): self
    {
        if (\is_array($keyOrMap)) {
            $this->viewData->merge($keyOrMap);
            return $this;
        }

        $this->viewData->set($keyOrMap, $value);
        return $this;
    }

    /**
     * Interpolates `{{dot.key}}` and `{!! dot.key !!}` placeholders inside an arbitrary HTML fragment.
     *
     * Every placeholder of the fragment is replaced, so pass only text written by the author of the application,
     * never text that contains data typed by visitors.
     *
     * @param array<string, mixed> $params
     */
    public function interpolateHtml(string $html, array $params = [], ?bool $escapeHtml = null): string
    {
        return $this->quick->fill($html, $params, $this->registries(), $escapeHtml ?? $this->quick->escapesHtml);
    }

    /**
     * Fills in the placeholders written in the view file and leaves look-alikes that came with the data untouched.
     *
     * @param array<string, mixed> $params
     * @throws QuickException When a value is missing
     */
    private function fillPlaceholders(string $html, array $params, string $file): string
    {
        if (!$this->quick->isOn) {
            return $html;
        }

        try {
            return $this->quick->fill(
                $this->prepareHead($html, $params),
                $params,
                $this->registries(),
                $this->quick->escapesHtml,
                QuickCompiler::marker(),
            );
        } catch (QuickException $e) {
            throw $e->inFile($file);
        }
    }

    /**
     * Gives the title and description of the page to the tags made by `HeadGenerate`. They are optional: on a page
     * without them the tags keep only the text of the whole site.
     *
     * @param array<string, mixed> $params
     */
    private function prepareHead(string $html, array $params): string
    {
        $end = \strpos($html, '</head>');
        if ($end === false) {
            if (!\str_contains($html, '<title')) {
                return $html;
            }
            $end = \strlen($html);
        }

        $head = \substr($html, 0, $end);
        $marker = QuickCompiler::marker();
        foreach (HeadGenerate::PLACEHOLDERS as $placeholder) {
            if (!\str_contains($head, $placeholder)) {
                continue;
            }
            $head = $this->quick->has(\trim($placeholder, '{}'), $params, $this->registries())
                ? \str_replace($placeholder, $marker . $placeholder, $head)
                : (string) \preg_replace('/(?<!' . $marker . ')' . \preg_quote($placeholder, '/') . '(?: \S+ )?/', '', $head);
        }

        return $head . \substr($html, $end);
    }

    /**
     * @return list<DataRegistry|null>
     */
    private function registries(): array
    {
        return [$this->viewData, isset(Atom::$app) && isset(Atom::$app->data) ? Atom::$app->data : null];
    }

    /**
     * Renders a view inside the layout of the controller, or inside the one chosen in the template with `@extends`.
     *
     * @param array<string, mixed> $params
     */
    public function renderView(string $view, array $params = []): string
    {
        $controller = Atom::$app->controller;

        return $this->renderPage($view, $params, 'Layouts/' . ($controller !== null ? $controller->layout : Atom::$app->layout));
    }

    /**
     * Renders a view without the layout of the controller.
     *
     * @param array<string, mixed> $params
     */
    public function renderViewOnly(string $view, array $params = []): string
    {
        return $this->renderPage($view, $params, null);
    }

    /**
     * Tells whether there is such a view, for example `shop/cart`.
     */
    public function exists(string $view): bool
    {
        return $this->findFile($this->sanitizeViewName($view)) !== null;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function renderPage(string $view, array $params, ?string $layout): string
    {
        $this->assertHtmlViewRenderingAllowed($view);
        $page = new RunnerPage(
            $this->quick,
            $this->runner,
            fn(string $part, array $values, RunnerPage $page): string => $this->renderPart($part, $values, $page),
            $this->exists(...),
            \array_values(\array_filter($this->registries())),
        );

        $html = $this->renderPart($view, $params, $page);
        [$name, $data] = $page->takeLayout() ?? [$layout, null];
        while ($name !== null) {
            $html = $this->renderLayout($name, $html, $params, $data, $page);
            [$name, $data] = $page->takeLayout() ?? [null, null];
        }

        return $page->finish($html);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function renderPart(string $view, array $params, RunnerPage $page): string
    {
        $safeView = $this->sanitizeViewName($view);
        $file = $this->fileOf($safeView);
        $render = fn(): string => self::isRunner($file)
            ? $this->runTemplate($file, $params, $page)
            : $this->includeTemplate($file, $params);

        return $this->fillPlaceholders($this->probed('view', 'view.template:' . $safeView, $file, $render), $params, $file);
    }

    /**
     * Puts a ready view inside a layout.
     *
     * @param array<string, mixed> $params Values given to the view, also available in the layout as `{{key}}`
     * @param array<string, mixed>|null $data Values from `@extends`, or null for the layout of the controller
     */
    private function renderLayout(string $layout, string $content, array $params, ?array $data, RunnerPage $page): string
    {
        $safeLayout = $this->sanitizeViewName($layout);
        $file = $this->fileOf($safeLayout);
        $values = [...$params, ...$data ?? []];
        $name = 'view.layout:' . (\str_starts_with($safeLayout, 'Layouts/') ? \substr($safeLayout, 8) : $safeLayout);

        if (self::isRunner($file)) {
            $page->setContent($content);
            $title = $this->title;
            // A layout may print $this->title, the same as a layout written in PHP.
            $this->title = $page->title() ?? $title;
            try {
                $html = $this->probed('layout', $name, $file, fn(): string => $this->runTemplate($file, $values, $page));
            } finally {
                $this->title = $title;
            }
            if (!$page->isContentShown() && \trim($content) !== '') {
                throw new RunnerException("The layout has no {{content}}, so the text of the view outside @section would be lost ({$file}).");
            }

            return $this->fillPlaceholders($html, $values, $file);
        }

        $include = fn(): string => $this->includeTemplate($file, $data === null ? [] : $values);
        $html = $this->probed('layout', $name, $file, $page->hasHead() ? fn(): string => $this->withHead($page, $include) : $include);

        // The view is ready by now and must not be searched again, because it contains data typed by visitors.
        return \implode($content, \array_map(
            fn(string $part): string => $this->fillPlaceholders($part, $values, $file),
            QuickCompiler::splitLayout($html),
        ));
    }

    /**
     * Gives the values of `@head([...])` to a layout written in PHP, which shows `$this->title` or `Atom::$app->headTag`.
     *
     * @param callable(): string $include
     */
    private function withHead(RunnerPage $page, callable $include): string
    {
        [$title, $tags] = [$this->title, Atom::$app->headTag];
        $this->title = $page->title() ?? $title;
        if ($tags !== '') {
            Atom::$app->headTag = $page->head();
        }
        try {
            return $include();
        } finally {
            [$this->title, Atom::$app->headTag] = [$title, $tags];
        }
    }

    /**
     * Runs a Runner template. A mistake in its code is shown in the template, not in the prepared copy.
     *
     * @param array<string, mixed> $values
     */
    private function runTemplate(string $file, array $values, RunnerPage $page): string
    {
        $prepared = RunnerCompiler::prepare($file, self::cacheDir(), $this->runner, $this->quick->isOn);
        try {
            return $page->during($values, fn(): string => $this->includeIsolated($prepared, [...$values, '__runner' => $page]));
        } catch (Error | ErrorException $e) {
            throw \realpath($e->getFile()) === \realpath($prepared)
                ? new RunnerException($e->getMessage(), $file, $e->getLine(), $e)
                : $e;
        }
    }

    /**
     * Measures the rendering of a file when a profiler is on.
     *
     * @param callable(): string $render
     */
    private function probed(string $kind, string $name, string $file, callable $render): string
    {
        $probe = isset(Atom::$app) ? Atom::$app->probe : null;
        if ($probe === null) {
            return $render();
        }

        $probe->recordTraversedFile($file, $kind, 1);
        $span = $probe->startSpan($name, 'view', $file, 1);
        try {
            return $render();
        } finally {
            if ($span !== '') {
                $probe->endSpan($span);
            }
        }
    }

    private function assertHtmlViewRenderingAllowed(string $view): void
    {
        if (isset(Atom::$app) && isset(Atom::$app->response)) {
            Atom::$app->response->assertFormatAllowed(ResponseFormat::Html, "View::renderView('{$view}')");
        }
    }

    /**
     * Prevents directory traversal (`..`, null bytes) in view/layout names.
     */
    private function sanitizeViewName(string $name): string
    {
        $normalized = \str_replace('\\', '/', \trim($name));
        $normalized = \trim($normalized, '/');

        if ($normalized === '' || \str_contains($normalized, '..') || \str_contains($normalized, "\0")) {
            throw new InvalidArgumentException("Invalid view name: {$name}");
        }

        return $normalized;
    }

    private function fileOf(string $safeName): string
    {
        return $this->findFile($safeName) ?? throw new RuntimeException('View file not found: ' . self::directory() . $safeName . '.php');
    }

    /**
     * Finds the file of `shop/cart` or `shop.cart`.
     */
    private function findFile(string $safeName): ?string
    {
        foreach (\array_unique([$safeName, \str_replace('.', '/', $safeName)]) as $name) {
            foreach ([self::RUNNER_EXTENSION, '.php'] as $extension) {
                $file = self::directory() . $name . $extension;
                if (\is_file($file)) {
                    return $file;
                }
            }
        }

        return null;
    }

    private static function directory(): string
    {
        return \rtrim(Atom::$ROOT_DIR, '/\\') . '/resources/Views/';
    }

    private static function cacheDir(): string
    {
        return \rtrim(Atom::$ROOT_DIR, '/\\') . '/runtime/cache/views';
    }

    private static function isRunner(string $file): bool
    {
        return \str_ends_with($file, self::RUNNER_EXTENSION);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function includeTemplate(string $file, array $params): string
    {
        return $this->includeIsolated(
            $this->quick->isOn ? QuickCompiler::compile($file, self::cacheDir()) : $file,
            $params,
        );
    }

    /**
     * Renders a PHP view file inside an isolated scope without `extract()` and guarantees buffer cleanup via `try/finally`.
     * Notice `include` (not `include_once`) is used so Swoole workers can render the same view across multiple requests.
     *
     * @param array<string, mixed> $__params
     */
    private function includeIsolated(string $__filePath, array $__params): string
    {
        $renderer = (function (string $__viewFile, array $__vars): string {
            foreach ($__vars as $__key => $__val) {
                if (\is_string($__key) && \preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $__key) === 1) {
                    $$__key = $__val;
                }
            }

            \ob_start();
            try {
                include $__viewFile;
                $content = \ob_get_contents();
            } finally {
                \ob_end_clean();
            }

            return $content === false ? '' : $content;
        })->bindTo($this, static::class);

        return $renderer($__filePath, $__params);
    }
}
