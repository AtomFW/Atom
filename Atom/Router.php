<?php

declare(strict_types=1);

namespace Atom;

use Atom\Config\Settings;
use Atom\Exception\MethodNotAllowedException;
use Atom\Exception\NotFoundException;
use Atom\HttpFoundation\Exception\ResponseFormatViolationException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\HttpFoundation\ResponseFormat;
use Atom\LiveData\LiveData;
use Atom\Permission\PermissionPattern;
use Atom\Permission\RouteAccess;
use Atom\Routing\RouteCallback;
use Atom\Routing\RouteHooks;
use Atom\Support\RuntimeProbeInterface;
use Atom\User\PasswordConfirmation;
use Closure;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionFunction;
use Throwable;
use Time\Duration;

/**
 * @phpstan-type RouteOptions array{atpi?: bool, format?: ResponseFormat|string|null, permission?: string|list<string>, confirmPassword?: bool, public?: bool, before?: callable|list<callable>, after?: callable|list<callable>}
 * @phpstan-type RouteHandler callable|array{0: class-string<Controller>|Controller, 1: string}|string
 */
class Router
{
    private const array METHODS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'head'];

    /** @var array<string, array<string, RouteHandler>> */
    private array $routeMap = [];

    /** @var array<string, array<string, array{atpi: bool, format: ?ResponseFormat}>> */
    private array $routeAtpiMeta = [];

    /** @var array<string, array<string, RouteAccess>> What each route needs from the visitor */
    private array $routeAccess = [];

    /** @var array<string, array<string, RouteHooks>> Functions called before and after each route */
    private array $routeHooks = [];

    /** @var array<string, array<string, string>> What a route made by `view()`, `redirect()` or `sse()` runs, for `review()` */
    private array $routeLabels = [];

    /** @var array<string, array{callback: Closure, access: RouteAccess, hooks: RouteHooks}> By the prefix of the group */
    private array $fallbacks = [];

    /** @var array<string, RouteAccess> Needs from the attributes of controllers, by `Class::action` */
    private array $actionAccess = [];

    private string $currentGroupPrefix = '';
    private bool $currentGroupAtpi = false;
    private ?ResponseFormat $currentGroupFormat = null;

    private RouteAccess $currentGroupAccess;
    private RouteHooks $currentGroupHooks;

    public function __construct(
        private Request $request,
        private Response $response,
    ) {
        $this->currentGroupAccess = new RouteAccess();
        $this->currentGroupHooks = new RouteHooks();
    }

    /**
     * @param RouteHandler $callback
     * @param RouteOptions|bool $options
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
     * @param RouteHandler $callback
     * @param RouteOptions|bool $options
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
     * @param RouteHandler $callback
     * @param RouteOptions|bool $options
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
     * @param RouteHandler $callback
     * @param RouteOptions|bool $options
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
     * @param RouteHandler $callback
     * @param RouteOptions|bool $options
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
     * @param RouteHandler $callback
     * @param RouteOptions|bool $options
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
     * @param RouteHandler $callback
     * @param RouteOptions|bool $options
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
     * @param RouteHandler $callback
     * @param RouteOptions|bool $options
     */
    public function any(
        string $url,
        callable|array|string $callback,
        array|bool $options = [],
        ?bool $atpi = null,
        ResponseFormat|string|null $format = null,
    ): void {
        foreach (self::METHODS as $method) {
            $this->registerRoute($method, $url, $callback, $options, $atpi, $format);
        }
    }

    /**
     * One route for a few methods: `match(['get', 'post'], '/contact', ...)`.
     *
     * @param list<string> $methods
     * @param RouteHandler $callback
     * @param RouteOptions|bool $options
     */
    public function match(array $methods, string $url, callable|array|string $callback, array|bool $options = []): void
    {
        $methods = \array_map(\strtolower(...), $methods);
        $unknown = \array_diff($methods, self::METHODS);
        if ($methods === [] || $unknown !== []) {
            throw new InvalidArgumentException('A route needs methods from the list: ' . \implode(', ', self::METHODS) . '.');
        }
        foreach ($methods as $method) {
            $this->registerRoute($method, $url, $callback, $options);
        }
    }

    /**
     * A page without a controller. The values of the view are given at once or by a function called for every visit:
     *
     *     $router->view('/offer/{id}', 'shop.offer', static fn(int $id): array => ['offer' => Offer::findOne(['id' => $id])]);
     *
     * When the function returns anything other than an array, that is the answer and the view is not shown.
     *
     * @param array<string, mixed>|Closure $data
     * @param RouteOptions|bool $options
     */
    public function view(string $url, string $view, array|Closure $data = [], array|bool $options = []): void
    {
        $this->get($url, function (Request $request, Response $response) use ($view, $data): mixed {
            $values = $data instanceof Closure ? RouteCallback::run($data, $request, $response) : $data;

            return \is_array($values) ? $this->renderView($view, self::named($values)) : $values;
        }, $options);
        $this->describeRoute('get', $url, "view {$view}", $data instanceof Closure ? RouteAccess::ofHandler($data) : null);
    }

    /**
     * Sends visitors to another address, which may use parts of the old one: `redirect('/product/{id}', '/shop/{id}', 301)`.
     * An address of another site works only when `$to` itself begins with `https://` or `http://`.
     */
    public function redirect(string $from, string $to, int $status = 302): void
    {
        if (!\in_array($status, [301, 302, 303, 307, 308], true)) {
            throw new InvalidArgumentException("The status {$status} does not send visitors to another address. Use 301, 302, 303, 307 or 308.");
        }
        $this->get($from, static function (Request $request, Response $response) use ($to, $status): string {
            $parts = [];
            foreach ($request->getRouteParams() as $name => $value) {
                $parts["{{$name}}"] = \rawurlencode(Settings::text($value));
            }
            $address = \strtr($to, $parts);
            if (\preg_match('~^https?://~i', $to) === 1) {
                $response->redirectExternal($address, $status);
            } else {
                $response->redirect($address, $status);
            }

            return '';
        }, ['public' => true]);
        $this->describeRoute('get', $from, "redirect to {$to}");
    }

    /**
     * Answers addresses that no route has, instead of the page with the error 404. Inside a group it answers only addresses with
     * the prefix of the group. The status is 404 until the function changes it; when it returns null, the usual error is shown.
     *
     * ATPI keeps its own answers.
     *
     * @param RouteOptions $options
     */
    public function fallback(callable $callback, array $options = []): void
    {
        $this->resolveRouteOptions($options, null, null);
        $hooks = $this->currentGroupHooks->around(RouteHooks::fromOptions($options));
        $this->fallbacks[$this->currentGroupPrefix] = [
            'callback' => $callback(...),
            'access' => $this->currentGroupAccess->and(RouteAccess::fromOptions($options))->and($hooks->access()),
            'hooks' => $hooks,
        ];
        // The most exact prefix is asked first.
        \krsort($this->fallbacks, \SORT_STRING);
    }

    /**
     * Reads files with routes, in the order of their names. Every file returns a function: `return static function (Router $router): void {...};`
     */
    public function files(string $directory): self
    {
        $files = \glob(\rtrim($directory, '/\\') . '/*.php') ?: [];
        \sort($files, \SORT_STRING);
        foreach ($files as $file) {
            $register = (static fn(): mixed => require $file)();
            if (!$register instanceof Closure) {
                throw new LogicException("The file {$file} must return a function: return static function (Router \$router): void { ... };");
            }
            $register($this);
        }

        return $this;
    }

    /**
     * Groups routes under a shared URL prefix and optional ATPI / response-format settings. What a group needs from the
     * visitor (`permission`, `confirmPassword`) is needed by every route inside it, besides the needs of the route. Functions
     * `before` and `after` of a group are called around every route inside it.
     *
     * @param callable(self): void $registrar
     * @param RouteOptions|bool $options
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
        $prevAccess = $this->currentGroupAccess;
        $prevHooks = $this->currentGroupHooks;

        $cleanSub = '/' . \trim($prefix, '/');
        $this->currentGroupPrefix = \rtrim($prevPrefix, '/') . ($cleanSub === '/' ? '' : $cleanSub);
        $this->currentGroupAtpi = $groupAtpi;
        $this->currentGroupFormat = $groupFmt;
        $this->currentGroupAccess = $prevAccess->and(RouteAccess::fromOptions($options));
        $this->currentGroupHooks = $prevHooks->around(RouteHooks::fromOptions($options));

        try {
            $registrar($this);
        } finally {
            $this->currentGroupPrefix = $prevPrefix;
            $this->currentGroupAtpi = $prevAtpi;
            $this->currentGroupFormat = $prevFormat;
            $this->currentGroupAccess = $prevAccess;
            $this->currentGroupHooks = $prevHooks;
        }

        return $this;
    }

    /**
     * Registers a Server-Sent Events (`EventSource` / LiveData) `GET` route returning `text/event-stream`.
     *
     * @param callable(Request, Response, LiveData): (iterable<mixed>|string) $producer
     * @param string|list<string> $permission
     */
    public function sse(string $url, callable $producer, int|Duration|null $retry = null, string|array $permission = []): void
    {
        $fullUrl = $this->applyGroupPrefix($url);
        // The producer is wrapped below, so its attributes must be read here.
        $this->routeAccess['get'][$fullUrl] = $this->currentGroupAccess
            ->and(RouteAccess::fromOptions(['permission' => $permission]))
            ->and(RouteAccess::ofHandler($producer))
            ->and($this->currentGroupHooks->access());
        $this->routeHooks['get'][$fullUrl] = $this->currentGroupHooks;
        unset($this->routeLabels['get'][$fullUrl]);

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

    /**
     * @return RouteHandler|false
     */
    public function getCallback(?Request $request = null): callable|array|string|false
    {
        return $this->findRoute($request ?? $this->request)['callback'] ?? false;
    }

    /**
     * Finds the route of the request and gives the request the values from its address.
     *
     * @return array{callback: callable|array{0: class-string<Controller>|Controller, 1: string}|string, access: RouteAccess, hooks: RouteHooks}|null
     */
    private function findRoute(Request $req): ?array
    {
        $method = \strtolower($req->getMethod());
        $match = $this->matchRoute($method, $req->getUrl());
        if ($match === null && $method === 'head') {
            // Without a route of its own HEAD is answered by the GET route; the kernel leaves the content out.
            $method = 'get';
            $match = $this->matchRoute($method, $req->getUrl());
        }
        if ($match === null) {
            return null;
        }

        if ($match['params'] !== []) {
            $req->setRouteParams($match['params']);
        }

        return [
            'callback' => $match['callback'],
            'access' => $this->routeAccess[$method][$match['route']] ?? new RouteAccess(),
            'hooks' => $this->routeHooks[$method][$match['route']] ?? new RouteHooks(),
        ];
    }

    /**
     * @return array{callback: Closure, access: RouteAccess, hooks: RouteHooks}|null
     */
    private function findFallback(Request $request, Response $response): ?array
    {
        $atpi = isset(Atom::$app, Atom::$app->atpi) ? Atom::$app->atpi : null;
        $isData = $response->isAtpiManaged()
            || ($atpi !== null && $atpi->isEnabled() && $atpi->prefix() !== '' && $request->isAtpiRequest($atpi->prefix()));
        if ($isData) {
            return null;
        }
        $url = \rtrim($request->getUrl(), '/') . '/';

        return \array_find($this->fallbacks, static fn(array $fallback, string $prefix): bool => \str_starts_with($url, "{$prefix}/"));
    }

    /**
     * Refuses access when the person lacks something needed by the route or by the code it runs.
     *
     * @param array{callback: callable|array{0: class-string<Controller>|Controller, 1: string}|string, access: RouteAccess, hooks: RouteHooks} $route
     */
    private function authorize(array $route): void
    {
        $needed = $route['access']->and($this->accessOf($route['callback']));
        if ($needed->isOpen()) {
            return;
        }
        if (!isset(Atom::$app, Atom::$app->permissions)) {
            throw new LogicException('This route needs a permission, but the application has no permission system (Atom::$app->permissions).');
        }

        foreach ($needed->permissions as $permission) {
            Atom::$app->permissions->authorize($permission);
        }
        if ($needed->needsPassword) {
            PasswordConfirmation::forApplication(Atom::$app)->assertConfirmed();
        }
    }

    /**
     * Needs written as attributes at the code of a route.
     */
    private function accessOf(mixed $handler): RouteAccess
    {
        if (!\is_array($handler)) {
            return RouteAccess::ofHandler($handler);
        }
        $action = self::actionName($handler);

        return $this->actionAccess[$action] ??= RouteAccess::ofHandler($handler);
    }

    /**
     * All routes with what they need from the visitor, for `php atom.php route:review`.
     *
     * @return list<array{method: string, address: string, access: RouteAccess, runs: string}>
     */
    public function review(): array
    {
        $routes = [];
        foreach ($this->routeMap as $method => $byAddress) {
            // OPTIONS only tells which methods an address has.
            foreach ($method === 'options' ? [] : $byAddress as $address => $handler) {
                $routes[] = [
                    'method' => \strtoupper($method),
                    'address' => (string) $address,
                    'access' => ($this->routeAccess[$method][$address] ?? new RouteAccess())->and($this->accessOf($handler)),
                    'runs' => $this->routeLabels[$method][$address] ?? self::describe($handler),
                ];
            }
        }
        \usort($routes, static fn(array $one, array $two): int => [$one['address'], $one['method']] <=> [$two['address'], $two['method']]);

        return $routes;
    }

    /**
     * @param array<array-key, mixed> $handler Controller and the name of its method
     */
    private static function actionName(array $handler): string
    {
        $controller = $handler[0] ?? null;
        $method = $handler[1] ?? null;
        if (\is_object($controller)) {
            $controller = $controller::class;
        }

        return \is_string($controller) && \is_string($method)
            ? "{$controller}::{$method}"
            : throw new LogicException('A route needs a controller and the name of its method, for example [HomeController::class, "index"].');
    }

    private static function describe(mixed $handler): string
    {
        if (\is_array($handler)) {
            return self::actionName($handler) . '()';
        }
        if ($handler instanceof Closure) {
            $function = new ReflectionFunction($handler);

            return \basename((string) $function->getFileName()) . ':' . $function->getStartLine();
        }

        return \is_string($handler) ? "page {$handler}" : \get_debug_type($handler);
    }

    /**
     * @return array{callback: callable|array{0: class-string<Controller>|Controller, 1: string}|string, route: string, params: array<string, string>}|null
     */
    private function matchRoute(string $method, string $requestUrl): ?array
    {
        $routes = $this->routeMap[$method] ?? [];
        if (isset($routes[$requestUrl])) {
            return ['callback' => $routes[$requestUrl], 'route' => $requestUrl, 'params' => []];
        }

        $url = \trim($requestUrl, '/');
        foreach ($routes as $route => $callback) {
            $trimmedRoute = \trim($route, '/');
            if ($trimmedRoute === '') {
                if ($url === '') {
                    return ['callback' => $callback, 'route' => $route, 'params' => []];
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
                'route' => $route,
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

        $route = $this->findRoute($req);
        if ($route === null) {
            if ($probe !== null && $routeSpan !== '') {
                $probe->endSpan($routeSpan, ['matched' => false]);
            }

            $allowedMethods = $this->allowedMethods($url);
            $fallback = $allowedMethods === [] ? $this->findFallback($req, $res) : null;
            if ($fallback !== null) {
                $this->authorize($fallback);
                $res->statusCode(404);

                return $fallback['hooks']->run(static fn(): mixed => RouteCallback::run($fallback['callback'], $req, $res), $req, $res)
                    ?? throw new NotFoundException();
            }
            throw $allowedMethods === [] ? new NotFoundException() : new MethodNotAllowedException($allowedMethods);
        }
        $callback = $route['callback'];
        $matchedPattern = isset($this->routeMap[$method][$url]) ? $url : 'dynamic:' . $url;

        if ($probe !== null && $routeSpan !== '') {
            $probe->endSpan($routeSpan, ['matched' => true, 'pattern' => $matchedPattern]);
        }

        $this->authorize($route);

        return $route['hooks']->run(
            fn(): mixed => $this->runRoute($callback, $matchedPattern, $method, $url, $req, $res, $probe),
            $req,
            $res,
        );
    }

    /**
     * @param RouteHandler $callback
     */
    private function runRoute(
        callable|array|string $callback,
        string $matchedPattern,
        string $method,
        string $url,
        Request $req,
        Response $res,
        ?RuntimeProbeInterface $probe,
    ): mixed {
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
                $resBody = RouteCallback::run($callback, $req, $res);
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
        return \is_array($callback) ? $callback($req, $res) : RouteCallback::run($callback, $req, $res);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function renderView(string $view, array $params = []): string
    {
        return self::views()->renderView($view, $params);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function renderViewOnly(string $view, array $params = []): string
    {
        return self::views()->renderViewOnly($view, $params);
    }

    private static function views(): View
    {
        return Atom::$app->view ?? throw new LogicException('The application has no views.');
    }

    /**
     * @param RouteHandler $callback
     * @param RouteOptions|bool $options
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

        // Everything is checked first, so a mistake in the options never leaves a route without its protection.
        $hooks = $this->currentGroupHooks->around(RouteHooks::fromOptions($options));
        $access = $this->currentGroupAccess->and(RouteAccess::fromOptions($options))->and($hooks->access());
        $this->routeMap[$normMethod][$fullUrl] = $callback;
        $this->routeHooks[$normMethod][$fullUrl] = $hooks;
        $this->routeAccess[$normMethod][$fullUrl] = $access;
        unset($this->routeLabels[$normMethod][$fullUrl]);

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

    /**
     * Says what the route added a moment ago runs, and adds what its function needs from the visitor.
     */
    private function describeRoute(string $method, string $url, string $label, ?RouteAccess $access = null): void
    {
        $fullUrl = $this->applyGroupPrefix($url);
        $this->routeLabels[$method][$fullUrl] = $label;
        if ($access !== null) {
            $this->routeAccess[$method][$fullUrl] = $this->routeAccess[$method][$fullUrl]->and($access);
        }
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<string, mixed>
     */
    private static function named(array $values): array
    {
        return Settings::of($values)->all();
    }

    private function applyGroupPrefix(string $url): string
    {
        if ($this->currentGroupPrefix === '') {
            return $url;
        }

        $cleanUrl = '/' . \trim($url, '/');

        return $this->currentGroupPrefix . ($cleanUrl === '/' ? '' : $cleanUrl);
    }

    /**
     * @param RouteOptions|bool $options
     * @return array{0: bool, 1: ?ResponseFormat}
     */
    private function resolveRouteOptions(
        array|bool $options,
        ?bool $atpi,
        ResponseFormat|string|null $format,
    ): array {
        $unknown = \is_array($options) ? \array_diff(\array_keys($options), ['atpi', 'format', 'permission', 'confirmPassword', 'public', 'before', 'after']) : [];
        if ($unknown !== []) {
            // A misspelt "permission" would otherwise leave the route open to everybody.
            throw new InvalidArgumentException('Unknown options of a route: ' . \implode(', ', $unknown) . '. Use atpi, format, permission, confirmPassword, public, before or after.');
        }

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
