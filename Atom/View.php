<?php

declare(strict_types=1);

namespace Atom;

use Atom\Head\HeadGenerate;
use Atom\HttpFoundation\ResponseFormat;
use Atom\Quick\Quick;
use Atom\Quick\QuickCompiler;
use Atom\Quick\QuickException;
use Atom\Support\DataRegistry;
use InvalidArgumentException;
use RuntimeException;

class View
{
    public string $title = '';

    private DataRegistry $viewData;
    private Quick $quick;

    public function __construct(?DataRegistry $viewData = null, ?Quick $quick = null)
    {
        $this->viewData = $viewData ?? new DataRegistry();
        $this->quick = $quick ?? Quick::fromConfig();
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
     * @param array<string, mixed> $params
     */
    public function renderView(string $view, array $params = []): string
    {
        $this->assertHtmlViewRenderingAllowed($view);
        $controller = Atom::$app->controller;
        $layoutName = $controller !== null ? $controller->layout : Atom::$app->layout;
        $safeLayout = $this->sanitizeViewName($layoutName);
        $viewContent = $this->renderViewOnly($view, $params);

        $layoutFile = \rtrim(Atom::$ROOT_DIR, '/\\') . '/resources/Views/Layouts/' . $safeLayout . '.php';
        $probe = isset(Atom::$app) ? Atom::$app->probe : null;
        $layoutSpan = '';

        if ($probe !== null) {
            $probe->recordTraversedFile($layoutFile, 'layout', 1);
            $layoutSpan = $probe->startSpan('view.layout:' . $safeLayout, 'view', $layoutFile, 1);
        }

        try {
            $layoutContent = $this->includeTemplate($layoutFile, []);
        } finally {
            if ($probe !== null && $layoutSpan !== '') {
                $probe->endSpan($layoutSpan);
            }
        }

        // The view is ready by now and must not be searched again, because it contains data typed by visitors.
        return \implode($viewContent, \array_map(
            fn(string $part): string => $this->fillPlaceholders($part, $params, $layoutFile),
            QuickCompiler::splitLayout($layoutContent),
        ));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function renderViewOnly(string $view, array $params = []): string
    {
        $this->assertHtmlViewRenderingAllowed($view);
        $safeView = $this->sanitizeViewName($view);
        $viewFile = \rtrim(Atom::$ROOT_DIR, '/\\') . '/resources/Views/' . $safeView . '.php';
        $probe = isset(Atom::$app) ? Atom::$app->probe : null;
        $viewSpan = '';

        if ($probe !== null) {
            $probe->recordTraversedFile($viewFile, 'view', 1);
            $viewSpan = $probe->startSpan('view.template:' . $safeView, 'view', $viewFile, 1);
        }

        try {
            $rendered = $this->includeTemplate($viewFile, $params);
        } finally {
            if ($probe !== null && $viewSpan !== '') {
                $probe->endSpan($viewSpan);
            }
        }

        return $this->fillPlaceholders($rendered, $params, $viewFile);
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

    /**
     * @param array<string, mixed> $params
     */
    private function includeTemplate(string $file, array $params): string
    {
        if (!\is_file($file)) {
            throw new RuntimeException("View file not found: {$file}");
        }

        $cacheDir = \rtrim(Atom::$ROOT_DIR, '/\\') . '/runtime/cache/views';

        return $this->includeIsolated(
            $this->quick->isOn ? QuickCompiler::compile($file, $cacheDir) : $file,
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
