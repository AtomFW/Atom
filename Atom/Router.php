<?php

declare(strict_types=1);

namespace Atom;

use Atom\Exception\MethodNotAllowedException;
use Atom\Exception\NotFoundException;
use Atom\HttpFoundation\Exception\ResponseFormatViolationException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\HttpFoundation\ResponseFormat;
use Atom\LiveData\LiveData;
use Closure;
use ReflectionClass;
use ReflectionFunction;
use Throwable;
use Time\Duration;

class Router
{
    /** @var array<string, array<string, callable|array{0: class-string<Controller>|Controller, 1: string}|string>> */
    private array $routeMap = [];

    /** @var array<string, array<string, array{atpi: bool, format: ?ResponseFormat}>> */
    private array $routeAtpiMeta = [];

    private string $currentGroupPrefix = '';
    private bool $currentGroupAtpi = false;
    private ?ResponseFormat $currentGroupFormat = null;

    public function __construct(
        private Request $request,
        private Response $response,
    ) {}

    /**
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     */
    public function get(
        string $url,
        callable|array|string $callback,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): void {
        $this->registerRoute('get', $url, $callback, $options, $atpi, $format);
    }

    /**
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     */
    public function post(
        string $url,
        callable|array|string $callback,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): void {
        $this->registerRoute('post', $url, $callback, $options, $atpi, $format);
    }

    /**
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     */
    public function put(
        string $url,
        callable|array|string $callback,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): void {
        $this->registerRoute('put', $url, $callback, $options, $atpi, $format);
    }

    /**
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     */
    public function patch(
        string $url,
        callable|array|string $callback,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): void {
        $this->registerRoute('patch', $url, $callback, $options, $atpi, $format);
    }

    /**
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     */
    public function delete(
        string $url,
        callable|array|string $callback,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): void {
        $this->registerRoute('delete', $url, $callback, $options, $atpi, $format);
    }

    /**
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     */
    public function options(
        string $url,
        callable|array|string $callback,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): void {
        $this->registerRoute('options', $url, $callback, $options, $atpi, $format);
    }

    /**
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     */
    public function head(
        string $url,
        callable|array|string $callback,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): void {
        $this->registerRoute('head', $url, $callback, $options, $atpi, $format);
    }

    /**
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     */
    public function any(
        string $url,
        callable|array|string $callback,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): void {
        foreach (['get', 'post', 'put', 'patch', 'delete', 'options', 'head'] as $method) {
            $this->registerRoute($method, $url, $callback, $options, $atpi, $format);
        }
    }

    /**
     * Groups routes under a shared URL prefix and optional ATPI / response-format settings.
     *
     * @param callable(self): void $registrar
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     */
    public function group(
        string $prefix,
        callable $registrar,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): self {
        [$groupAtpi, $groupFmt] = $this->resolveRouteOptions($options, $atpi, $format);

        $prevPrefix = $this->currentGroupPrefix;
        $prevAtpi = $this->currentGroupAtpi;
        $prevFormat = $this->currentGroupFormat;

        $cleanSub = '/' . \trim($prefix, '/');
        $this->currentGroupPrefix = \rtrim($prevPrefix, '/') . ($cleanSub === '/' ? '' : $cleanSub);
        $this->currentGroupAtpi = $groupAtpi;
        $this->currentGroupFormat = $groupFmt;

        try {
            $registrar($this);
        } finally {
            $this->currentGroupPrefix = $prevPrefix;
            $this->currentGroupAtpi = $prevAtpi;
            $this->currentGroupFormat = $prevFormat;
        }

        return $this;
    }

    /**
     * Registers a Server-Sent Events (`EventSource` / LiveData) `GET` route returning `text/event-stream`.
     *
     * @param callable(Request, Response, LiveData): (iterable<mixed>|string) $producer
     */
    public function sse(string $url, callable $producer, int|Duration|null $retry = null): void
    {
        $fullUrl = $this->applyGroupPrefix($url);

        $this->routeMap['get'][$fullUrl] = static function (Request $req, Response $res) use ($producer, $retry): string {
            $res->lockFormat(ResponseFormat::EventStream, strict: true);
            $engine = isset(Atom::$app) && isset(Atom::$app->liveData) ? Atom::$app->liveData : new LiveData();
            $out = $producer($req, $res, $engine);

            if ($res->hasStream()) {
                return \is_string($out) ? $out : '';
            }

            if (\is_iterable($out)) {
                return $engine->stream($res, $out, $retry);
            }

            return (string) $out;
        };
    }

    /**
     * @return array<string, callable|array{0: class-string<Controller>|Controller, 1: string}|string>
     */
    public function getRouteMap(string $method): array
    {
        return $this->routeMap[\strtolower($method)] ?? [];
    }

    /**
     * Checks if `$request` matches a route explicitly configured with ATPI mode (`atpi: true`),
     * returning `['atpi' => true, 'format' => ?ResponseFormat]` or `null`.
     *
     * @return array{atpi: bool, format: ?ResponseFormat}|null
     */
    public function matchAtpiMeta(?Request $request = null): ?array
    {
        $req = $request ?? $this->request;
        $method = \strtolower($req->getMethod());
        $rawUrl = $req->getUrl();

        $found = $this->findAtpiMetaForMethod($method, $rawUrl);
        if ($found !== null) {
            return $found;
        }

        if ($method === 'head') {
            return $this->findAtpiMetaForMethod('get', $rawUrl);
        }

        if ($method === 'options') {
            foreach (\array_keys($this->routeAtpiMeta) as $registeredMethod) {
                if ($registeredMethod === 'options') {
                    continue;
                }
                $alt = $this->findAtpiMetaForMethod($registeredMethod, $rawUrl);
                if ($alt !== null) {
                    return $alt;
                }
            }
        }

        return null;
    }

    public function getCallback(?Request $request = null): callable|array|string|false
    {
        $req = $request ?? $this->request;
        $method = \strtolower($req->getMethod());
        // Without a route of its own HEAD is answered by the GET route; the kernel leaves the content out.
        $match = $this->matchRoute($method, $req->getUrl())
            ?? ($method === 'head' ? $this->matchRoute('get', $req->getUrl()) : null);
        if ($match === null) {
            return false;
        }

        if ($match['params'] !== []) {
            $req->setRouteParams($match['params']);
        }

        return $match['callback'];
    }

    /**
     * @return array{callback: callable|array{0: class-string<Controller>|Controller, 1: string}|string, params: array<string, string>}|null
     */
    private function matchRoute(string $method, string $requestUrl): ?array
    {
        $routes = $this->routeMap[$method] ?? [];
        if (isset($routes[$requestUrl])) {
            return ['callback' => $routes[$requestUrl], 'params' => []];
        }

        $url = \trim($requestUrl, '/');
        foreach ($routes as $route => $callback) {
            $trimmedRoute = \trim($route, '/');
            if ($trimmedRoute === '') {
                if ($url === '') {
                    return ['callback' => $callback, 'params' => []];
                }
                continue;
            }

            if (\preg_match(self::compileRouteRegex($trimmedRoute), $url, $values) !== 1) {
                continue;
            }

            $names = \preg_match_all('/\{(\w+)(:[^}]+)?}/', $trimmedRoute, $matches) > 0 ? $matches[1] : [];
            $values = \array_slice($values, 1);

            return [
                'callback' => $callback,
                'params' => \count($names) === \count($values) ? \array_combine($names, $values) : [],
            ];
        }

        return null;
    }

    /**
     * @return list<string> Methods that have a route for this address
     */
    private function allowedMethods(string $url): array
    {
        $allowed = [];
        foreach (\array_keys($this->routeMap) as $method) {
            if ($this->matchRoute($method, $url) !== null) {
                $allowed[] = \strtoupper($method);
            }
        }

        if (\in_array('GET', $allowed, true) && !\in_array('HEAD', $allowed, true)) {
            $allowed[] = 'HEAD';
        }

        return $allowed;
    }

    public function resolve(?Request $request = null, ?Response $response = null): mixed
    {
        $req = $request ?? $this->request;
        $res = $response ?? $this->response;

        // If `Router::resolve()` is called directly outside `Atom::handle()`, still enforce route-level ATPI mode
        if (!$res->isAtpiManaged() && isset(Atom::$app, Atom::$app->atpi)) {
            $atpiMeta = $this->matchAtpiMeta($req);
            if ($atpiMeta !== null && $atpiMeta['atpi']) {
                $res->markAtpiManaged(true);
                $startedNs = \hrtime(true);
                $preflight = Atom::$app->atpi->prepareRequest(
                    request: $req,
                    response: $res,
                    enforceRateLimit: true,
                    formatOverride: $atpiMeta['format'],
                );
                if ($preflight !== null) {
                    return $preflight;
                }

                $rawResult = $this->resolve($req, $res);
                $durationMs = \round((\hrtime(true) - $startedNs) / 1_000_000, 3);

                return Atom::$app->atpi->normalizeReturnValue($rawResult, $req, $res, $durationMs);
            }
        }

        $method = \strtolower($req->getMethod());
        $url = $req->getUrl();
        $probe = isset(Atom::$app) ? Atom::$app->probe : null;

        if ($probe !== null) {
            $probe->recordTraversedFile(__FILE__, 'router', __LINE__);
        }

        $routeSpan = $probe !== null
            ? $probe->startSpan('router.match', 'core', __FILE__, __LINE__, ['method' => $method, 'url' => $url])
            : '';

        $callback = $this->getCallback($req);
        if ($callback === false) {
            if ($probe !== null && $routeSpan !== '') {
                $probe->endSpan($routeSpan, ['matched' => false]);
            }

            $allowedMethods = $this->allowedMethods($url);
            throw $allowedMethods === [] ? new NotFoundException() : new MethodNotAllowedException($allowedMethods);
        }
        $matchedPattern = isset($this->routeMap[$method][$url]) ? $url : 'dynamic:' . $url;

        if ($probe !== null && $routeSpan !== '') {
            $probe->endSpan($routeSpan, ['matched' => true, 'pattern' => $matchedPattern]);
        }

        if (\is_string($callback)) {
            if ($probe !== null) {
                $probe->onRouteMatched($method, $url, $matchedPattern, 'view:' . $callback, __FILE__, __LINE__, $req->getRouteParams());
                $probe->onResponseStatusChanged($res->getStatusCode(), "Matched direct view route '{$callback}'", __FILE__, __LINE__, __METHOD__);
            }
            return $this->renderView($callback);
        }

        if (\is_array($callback)) {
            $controllerOrClass = $callback[0];
            /** @var Controller $controller */
            $controller = \is_string($controllerOrClass) ? new $controllerOrClass() : $controllerOrClass;
            $controller->action = (string) $callback[1];
            Atom::$app->controller = $controller;

            $controllerClass = $controller::class;
            $actionName = $controller->action;
            $ctrlFile = null;
            $ctrlLine = null;

            if ($probe !== null) {
                $refCtrl = new \ReflectionClass($controller);
                $ctrlFile = $refCtrl->getFileName() ?: null;
                if ($refCtrl->hasMethod($actionName)) {
                    $refAct = $refCtrl->getMethod($actionName);
                    $ctrlFile = $refAct->getFileName() ?: $ctrlFile;
                    $ctrlLine = $refAct->getStartLine() ?: null;
                }
                if ($ctrlFile !== null) {
                    $probe->recordTraversedFile($ctrlFile, 'controller', $ctrlLine);
                }
                $probe->onRouteMatched(
                    $method,
                    $url,
                    $matchedPattern,
                    $controllerClass . '::' . $actionName,
                    $ctrlFile,
                    $ctrlLine,
                    $req->getRouteParams(),
                );
            }

            foreach ($controller->getMiddlewares() as $middleware) {
                if ($probe === null) {
                    $middleware->execute();
                    continue;
                }

                $mwRef = new \ReflectionClass($middleware);
                $mwFile = $mwRef->getFileName() ?: null;
                $mwLine = $mwRef->hasMethod('execute') ? ($mwRef->getMethod('execute')->getStartLine() ?: null) : null;
                if ($mwFile !== null) {
                    $probe->recordTraversedFile($mwFile, 'middleware', $mwLine);
                }
                $mwCat = \str_starts_with($middleware::class, 'Atom\\') ? 'core' : 'client_app';
                $mwSpan = $probe->startSpan('middleware:' . $middleware::class, $mwCat, $mwFile, $mwLine);
                $mwErr = null;
                try {
                    $middleware->execute();
                } catch (\Throwable $e) {
                    $mwErr = $e;
                    throw $e;
                } finally {
                    $probe->endSpan($mwSpan, [], $mwErr);
                }
            }

            $callback[0] = $controller;

            if ($probe !== null) {
                $cat = \str_starts_with($controllerClass, 'Atom\\') ? 'core' : 'client_app';
                $actSpan = $probe->startSpan('controller:' . $controllerClass . '::' . $actionName, $cat, $ctrlFile, $ctrlLine);
                $actErr = null;
                try {
                    $result = $controller->{$actionName}($req, $res);
                    if ($res->getStatusReason() === 'Default 200 OK') {
                        $probe->onResponseStatusChanged(
                            $res->getStatusCode(),
                            "Returned from {$controllerClass}::{$actionName}()",
                            $ctrlFile,
                            $ctrlLine,
                            $controllerClass . '::' . $actionName,
                        );
                    }
                    return $result;
                } catch (\Throwable $e) {
                    $actErr = $e;
                    throw $e;
                } finally {
                    $probe->endSpan($actSpan, [], $actErr);
                }
            }
        }

        if ($probe !== null && $callback instanceof \Closure) {
            $refFn = new \ReflectionFunction($callback);
            $fnFile = $refFn->getFileName() ?: null;
            $fnLine = $refFn->getStartLine() ?: null;
            if ($fnFile !== null) {
                $probe->recordTraversedFile($fnFile, 'route_closure', $fnLine);
            }
            $ns = $refFn->getNamespaceName();
            $cat = \str_starts_with($ns, 'Atom') ? 'core' : 'client_app';
            $probe->onRouteMatched($method, $url, $matchedPattern, 'Closure@' . ($fnFile ?? 'runtime') . ':' . ($fnLine ?? 0), $fnFile, $fnLine, $req->getRouteParams());

            $clSpan = $probe->startSpan('route.closure', $cat, $fnFile, $fnLine);
            $clErr = null;
            try {
                $resBody = $callback($req, $res);
                if ($res->getStatusReason() === 'Default 200 OK') {
                    $probe->onResponseStatusChanged($res->getStatusCode(), 'Returned from route closure', $fnFile, $fnLine, 'Closure');
                }
                return $resBody;
            } catch (\Throwable $e) {
                $clErr = $e;
                throw $e;
            } finally {
                $probe->endSpan($clSpan, [], $clErr);
            }
        }

        /** @var callable $callback */
        return $callback($req, $res);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function renderView(string $view, array $params = []): string
    {
        return Atom::$app->view->renderView($view, $params);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function renderViewOnly(string $view, array $params = []): string
    {
        return Atom::$app->view->renderViewOnly($view, $params);
    }

    /**
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     */
    private function registerRoute(
        string $method,
        string $url,
        callable|array|string $callback,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): void {
        $normMethod = \strtolower($method);
        $fullUrl = $this->applyGroupPrefix($url);
        [$isAtpi, $resolvedFormat] = $this->resolveRouteOptions($options, $atpi, $format);

        $this->routeMap[$normMethod][$fullUrl] = $callback;

        if ($isAtpi) {
            $meta = ['atpi' => true, 'format' => $resolvedFormat];
            $this->routeAtpiMeta[$normMethod][$fullUrl] = $meta;

            if ($normMethod !== 'options' && !isset($this->routeMap['options'][$fullUrl])) {
                $this->routeMap['options'][$fullUrl] = static function (Request $req, Response $res): string {
                    if (isset(Atom::$app, Atom::$app->atpi)) {
                        Atom::$app->atpi->applyCorsHeaders($res);
                    }
                    return $res->noContent();
                };
                $this->routeAtpiMeta['options'][$fullUrl] = $meta;
            }
        }
    }

    private function applyGroupPrefix(string $url): string
    {
        if ($this->currentGroupPrefix === '') {
            return $url;
        }

        $cleanUrl = '/' . \trim($url, '/');
        $combined = $this->currentGroupPrefix . ($cleanUrl === '/' ? '' : $cleanUrl);

        return $combined === '' ? '/' : $combined;
    }

    /**
     * @param array{atpi?: bool, format?: ResponseFormat|string|null}|bool $options
     * @return array{0: bool, 1: ?ResponseFormat}
     */
    private function resolveRouteOptions(
        array|bool $options,
        ?bool $atpi,
        ResponseFormat|string|null $format,
    ): array {
        $optAtpi = \is_bool($options) ? $options : ($options['atpi'] ?? null);
        $optFormat = \is_array($options) ? ($options['format'] ?? null) : null;

        $effectiveAtpi = (bool) ($atpi ?? $optAtpi ?? $this->currentGroupAtpi);
        $rawFormat = $format ?? $optFormat;

        $resolvedFormat = $rawFormat !== null
            ? ResponseFormat::fromName($rawFormat)
            : $this->currentGroupFormat;

        if ($effectiveAtpi && $resolvedFormat === ResponseFormat::Html) {
            throw new ResponseFormatViolationException(
                ResponseFormat::Json,
                'html',
                'HTML format cannot be assigned to an ATPI route; ATPI strictly blocks UI/HTML building.',
            );
        }

        if ($resolvedFormat === ResponseFormat::Any) {
            $resolvedFormat = null;
        }

        return [$effectiveAtpi, $resolvedFormat];
    }

    /**
     * @return array{atpi: bool, format: ?ResponseFormat}|null
     */
    private function findAtpiMetaForMethod(string $method, string $rawUrl): ?array
    {
        $methodMeta = $this->routeAtpiMeta[$method] ?? [];
        if ($methodMeta === []) {
            return null;
        }

        if (isset($methodMeta[$rawUrl])) {
            return $methodMeta[$rawUrl];
        }

        $trimmedUrl = \trim($rawUrl, '/');
        foreach ($methodMeta as $pattern => $meta) {
            $trimmedPattern = \trim($pattern, '/');
            if ($trimmedPattern === '') {
                if ($trimmedUrl === '') {
                    return $meta;
                }
                continue;
            }

            if ($trimmedPattern === $trimmedUrl) {
                return $meta;
            }

            $regex = self::compileRouteRegex($trimmedPattern);
            if (\preg_match($regex, $trimmedUrl) === 1) {
                return $meta;
            }
        }

        return null;
    }

    private static function compileRouteRegex(string $trimmedRoute): string
    {
        return '@^' . \preg_replace_callback(
            '/\{\w+(:([^}]+))?}/',
            static fn(array $m): string => isset($m[2]) ? "({$m[2]})" : '([\w-]+)',
            $trimmedRoute,
        ) . '$@D';
    }
}
