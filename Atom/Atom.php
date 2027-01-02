<?php

declare(strict_types=1);

namespace Atom;

use Atom\AllowedValue\AllowedValues;
use Atom\Async\Async;
use Atom\Async\AsyncEventQueue;
use Atom\Async\OpenSwooleServer;
use Atom\Async\QueuedAsyncEvent;
use Atom\Async\RuntimeDetector;
use Atom\Atpi\Atpi;
use Atom\Atpi\Exception\AtpiException;
use Atom\Cache\MemoryCacheManager;
use Atom\Cache\RespRedisAdapter;
use Atom\Component\Cache\CacheWrapper;
use Atom\Config\Config;
use Atom\Config\DotConfig;
use Atom\Config\Settings;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\Exception\HttpResponseException;
use Atom\Exception\MethodNotAllowedException;
use Atom\Exception\NotFoundException;
use Atom\Exception\TooManyRequestsException;
use Atom\FileSystem\FileSystem;
use Atom\FileSystem\ResourcesPath;
use Atom\FileSystem\WebResourcesPath;
use Atom\Head\Head;
use Atom\Head\HeadGenerate;
use Atom\HttpClient\HttpClient;
use Atom\HttpFoundation\ErrorPageInterface;
use Atom\HttpFoundation\Exception\ResponseFormatViolationException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\RequestScope;
use Atom\HttpFoundation\Response;
use Atom\HttpFoundation\ResponseFormat;
use Atom\Language\FrameworkText;
use Atom\Language\TranslatorInterface;
use Atom\LiveData\LiveData;
use Atom\LiveData\SseEvent;
use Atom\Log\T4LOG;
use Atom\Modules\Modul;
use Atom\Permission\Permissions;
use Atom\Quick\Quick;
use Atom\Runner\Runner;
use Atom\Security\BearerGuard;
use Atom\Security\BrowserProtection;
use Atom\Security\CsrfGuard;
use Atom\Security\RateLimiter;
use Atom\Security\RequestGuardInterface;
use Atom\Security\SafetyDataStructureVariable;
use Atom\Server\ServerIdentity;
use Atom\Session\Session;
use Atom\Session\Store\DatabaseSessionStore;
use Atom\Session\Store\FileSessionStore;
use Atom\Session\Store\RedisSessionStore;
use Atom\Session\Store\SessionStoreInterface;
use Atom\Support\CompositeRuntimeProbe;
use Atom\Support\DataRegistry;
use Atom\Support\RuntimeProbeInterface;
use Atom\User\Account;
use Atom\User\UserModel;
use Atom\Uuid\UidFactory;
use Atom\Uuid\Uuid;
use Closure;
use Exception;
use JsonSerializable;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Stringable;
use Throwable;
use Time\Duration;
use WeakReference;

/**
 * Core application kernel for the Atom framework (PHP 8.6+ / Website, ATPI API, LiveData SSE, OpenSwoole & Microservice ready).
 *
 * Features:
 * - Earliest-stage `RateLimiter` & payload-size gate blocking abusive traffic before DB/Session/Controller work.
 * - Native `ATPI` (`atomRole = 'atpi'`) and `LiveData` (`atomRole = 'livedata'` / `EventSource` SSE) pure-data modes
 *   skipping HTML website boot overhead and strictly forbidding accidental HTML rendering.
 * - Runtime-aware `AsyncEventQueue` post-response offloading + `register_shutdown_function()` safety net.
 * - Turnkey `OpenSwooleServer` bridge for one-line OpenSwoole/Swoole coroutine HTTP & SSE serving.
 */
class Atom
{
    public const string EVENT_BEFORE_REQUEST = 'beforeRequest';
    public const string EVENT_AFTER_REQUEST = 'afterRequest';
    public const string EVENT_BEFORE_RESPONSE = 'beforeResponse';
    public const string EVENT_AFTER_RESPONSE = 'afterResponse';
    public const string EVENT_SHUTDOWN = 'shutdown';

    /** @var array<string, list<callable>> */
    protected array $eventListeners = [];

    /** @var array<string, mixed> */
    public static array $about = [];

    public static Atom $app;
    public static string $ROOT_DIR = '';
    public static string $ROOT_URI = '';

    private static bool $coreShutdownRegistered = false;

    /** @var WeakReference<self>|null */
    private static ?WeakReference $activeAppShutdownRef = null;

    private bool $shutdownExecuted = false;

    public private(set) bool $isMicroservice = false;
    public private(set) bool $isNoDb = false;
    public private(set) bool $isAtpi = false;
    public private(set) bool $isLiveData = false;

    /** @var class-string<UserModel>|string */
    public string $userClass = '';

    // Everything about the visitor lives in `RequestScope`, because a persistent server handles many visitors at once.

    public string $layout {
        get => $this->scope()->layout;
        set {
            $this->scope()->layout = $value;
        }
    }

    /** @var Request */
    public ?Request $request {
        get => $this->scope()->request;
        set {
            $this->scope()->request = $value;
        }
    }

    /** @var Response */
    public ?Response $response {
        get => $this->scope()->response;
        set {
            $this->scope()->response = $value;
        }
    }

    public ?Controller $controller {
        get => $this->scope()->controller;
        set {
            $this->scope()->controller = $value;
        }
    }

    /** @var Session */
    public ?Session $session {
        get => $this->scope()->session;
        set {
            $this->scope()->session = $value;
        }
    }

    /** @var View */
    public ?View $view {
        get => $this->scope()->view;
        set {
            $this->scope()->view = $value;
        }
    }

    public ?UserModel $user {
        get => $this->recognizedUser();
        set {
            $scope = $this->scope();
            $scope->userResolver = null;
            $scope->user = $value;
        }
    }

    public string $headTag {
        get => $this->scope()->headTag;
        set {
            $this->scope()->headTag = $value;
        }
    }

    public string $scheme {
        get => $this->scope()->scheme;
        set {
            $this->scope()->scheme = $value;
        }
    }

    /** Language of the visitor, or null when it is not recognized yet. Read it with `$translator->locale()`. */
    public ?string $locale {
        get => $this->scope()->locale;
        set {
            $this->scope()->locale = $value;
        }
    }

    /**
     * What the key or the token of this request may be used for; null when the person signed in.
     *
     * @var list<string>|null
     */
    public ?array $permissionLimit {
        get => $this->scope()->permissionLimit;
        set {
            $this->scope()->permissionLimit = $value;
        }
    }

    /** @var DataRegistry */
    public ?DataRegistry $data {
        get => $this->scope()->data;
        set {
            $this->scope()->data = $value;
        }
    }

    /** Values set while the application started. The only scope where a process serves one request (FPM, Apache). */
    private ?RequestScope $bootScope = null;

    /** Scope of the current request on a persistent server without coroutines. */
    private ?RequestScope $activeScope = null;

    /** @var (Closure(self): void)|null */
    private ?Closure $userResolver = null;

    private ?SessionStoreInterface $sessionStore = null;

    private const string REDIS_DOWN_KEY = 'redis_does_not_answer';
    private const string SESSION_REDIS_DOWN_KEY = 'session_redis_does_not_answer';
    private const string SESSION_TABLE_READY_KEY = 'session_table_ready';
    private const string SESSION_TABLE_FAILED_KEY = 'session_table_failed';
    private const string NO_SERVER_FILE_KEY = 'server_file_not_saved';

    /** @var (Closure(self): mixed)|null Given by `insteadOfRun()` */
    private static ?Closure $insteadOfRun = null;

    public FileSystem $filesystem;
    public Router $router;
    public ?Database $db = null;
    public T4LOG $log;
    public Config $config;
    public MemoryCacheManager $ramCache;
    private ?CacheWrapper $cacheAtom = null;
    public ?Account $account = null;

    /** Texts in the language of the visitor, in short `t()` (`config/translation.php`). */
    public ?TranslatorInterface $translator = null;
    public ResourcesPath $resourcesPath;
    public FileSystem $fileSystem;
    public Head $head;
    public WebResourcesPath $webResourcesPath;
    public DateTime $datetime;
    public ?SafetyDataStructureVariable $safetyDataStructureVariable = null;

    /** Lists of values from the table `allowed_values`, in short `allowed('users.status_id')`. */
    public ?AllowedValues $allowedValues = null;
    public Modul $modul;
    public RuntimeDetector $runtime;

    /** Constant UUID of this server, which says where a task, an event or an entry in the log comes from. */
    public ServerIdentity $server;
    public Async $async;
    public AsyncEventQueue $asyncQueue;
    public HttpClient $http;

    /** Fills in `{{key}}` in views and other texts. */
    public Quick $quick;

    /** Own directives of Runner templates, in short `runner()`. */
    public Runner $runner;

    /** Who may do what (`config/permission.php`). */
    public Permissions $permissions;
    public RateLimiter $rateLimiter;
    public CsrfGuard $csrf;
    public BearerGuard $bearer;
    public BrowserProtection $browserProtection;
    public ?RequestGuardInterface $accessGuard = null;
    public LiveData $liveData;
    public Atpi $atpi;
    public UidFactory $uid;
    public ?RuntimeProbeInterface $probe = null;
    public private(set) int $bootDurationNs = 0;

    /**
     * The person is looked for only when something asks about them.
     */
    private function recognizedUser(): ?UserModel
    {
        $scope = $this->scope();
        $resolver = $scope->userResolver;
        if ($resolver !== null) {
            $scope->userResolver = null;
            $resolver();
        }

        return $scope->user;
    }

    public function __construct(string $rootDir, ?RuntimeDetector $runtimeOverride = null)
    {
        $bootStartNs = \hrtime(true);
        BrowserProtection::hidePhpVersion();
        $resolvedRoot = $rootDir !== '' ? \realpath($rootDir) : false;
        if ($resolvedRoot === false) {
            throw new RuntimeException('Invalid base path configuration specified.');
        }

        self::$ROOT_DIR = $resolvedRoot . \DIRECTORY_SEPARATOR;
        /** @var array<string, mixed> $about */
        $about = require __DIR__ . '/AboutAtom.php';
        self::$about = $about;

        $this->filesystem = new FileSystem();
        $this->fileSystem = $this->filesystem;
        $this->config = new Config(self::$ROOT_DIR, true);

        $appConfig = self::configOf('app');
        $loggerConfig = self::configOf('logger');
        $cacheConfig = self::configOf('cache');
        $asyncCfg = self::configOf('async', isRequired: false);
        $atpiCfg = self::configOf('atpi', isRequired: false);
        $appSettings = Settings::of($appConfig);
        $loggerSettings = Settings::of($loggerConfig);

        $this->isMicroservice = self::resolveMicroserviceMode($appConfig);
        $this->isAtpi = self::resolveAtpiMode($appConfig);
        $this->isLiveData = self::resolveLiveDataMode($appConfig);

        $dbConfig = $this->isMicroservice || self::resolveFlag($appConfig['noDB'] ?? false)
            ? []
            : self::configOf('database');
        $this->isNoDb = $this->isMicroservice
            || self::resolveFlag($appConfig['noDB'] ?? false)
            || self::resolveFlag($dbConfig['noDB'] ?? false);

        $loggerDriver = $loggerSettings->section('driver');
        $globalErrors = $loggerSettings->section('globalErrors');
        $traceEvents = $loggerSettings->section('traceEvents');

        $this->log = new T4LOG([
            'driver' => $loggerDriver->string('driver', 'log'),
            'logRootDir' => $loggerDriver->string('path', self::$ROOT_DIR . 'runtime/log/'),
            ...T4LOG::optionsFrom($loggerConfig),
            'captureGlobalErrors' => $globalErrors->bool('on'),
            'captureFatalShutdown' => $globalErrors->bool('captureFatalShutdown', true),
            'traceEventsEnabled' => $traceEvents->bool('on', true),
            'maxTraceListeners' => $traceEvents->int('maxListeners', 32),
            'maxTraceFrames' => $traceEvents->int('maxFrames', 12),
            'maxTraceMessageBytes' => $traceEvents->int('maxMessageBytes', 2048),
            'projectRoot' => self::$ROOT_DIR,
            'agentLog' => $loggerSettings->section('agentLog')->all(),
            'databaseConfig' => $dbConfig,
        ]);

        $this->server = ServerIdentity::ofProject(self::$ROOT_DIR, $appSettings->string('serverUuid'));
        $this->log->useServerId($this->server->uuid);
        $kernel = WeakReference::create($this);
        $this->log->useRequestIds(static fn(): string => $kernel->get()?->scope()->requestId ?? '');

        self::$ROOT_URI = $appSettings->string('uri');
        self::$app = $this;

        // 1. Earliest-stage runtime, async, RAM cache, Request/Response, and RateLimiter initialization
        $this->runtime = $runtimeOverride ?? RuntimeDetector::detect($appConfig, $asyncCfg);
        $this->log->keepFilesOpen(\PHP_SAPI !== 'cli' || $this->runtime->isPersistentWorker());
        $this->async = Async::fromConfig($asyncCfg);
        $this->async->beforeWaiting(static function () use ($kernel): void {
            $kernel->get()?->db?->releaseConnection();
        });

        $queueSettings = Settings::of($asyncCfg)->section('queue');
        $this->asyncQueue = new AsyncEventQueue(
            async: $this->async,
            runtime: $this->runtime,
            logger: $this->log,
            maxPendingEvents: $queueSettings->int('maxPendingEvents', 2048),
            concurrency: $queueSettings->int('concurrency', 16),
            deferImmediateFallbackToShutdown: $queueSettings->bool('deferImmediateFallbackToShutdown'),
        );
        $this->async->setQueue($this->asyncQueue);
        $this->registerShutdownLifecycle();

        $this->ramCache = MemoryCacheManager::fromConfig($cacheConfig);
        $this->rateLimiter = RateLimiter::fromConfig($appConfig, $cacheConfig, $this->ramCache);

        $this->csrf = CsrfGuard::fromConfig($appConfig, $this->sessionConfig(), $atpiCfg);
        $this->bearer = BearerGuard::fromConfig($appConfig);
        Request::allowBearer($this->bearer->isAllowed());
        $this->browserProtection = BrowserProtection::fromConfig($appConfig);

        $securitySettings = $appSettings->section('security');
        $proxyList = \array_filter($securitySettings->section('trustedProxies')->all(), \is_string(...));
        Request::setTrustedProxies($proxyList !== [] ? $proxyList : $securitySettings->string('trustedProxies'));
        $request = new Request();
        $response = $this->runtime->isSwooleMode() ? Response::createIsolated() : new Response();
        $this->request = $request;
        $this->response = $response;
        if ($this->isAtpi) {
            $atpiSettings = Settings::of($atpiCfg);
            $response->lockFormat($atpiSettings->string('defaultFormat', 'json'), $atpiSettings->bool('strictFormat', true));
        } elseif ($this->isLiveData) {
            $response->lockFormat(ResponseFormat::EventStream, strict: true);
        }

        $this->router = new Router($request, $response);

        $this->uid = UidFactory::fromConfig(self::configOf('uid', isRequired: false));
        $this->liveData = LiveData::fromConfig($appConfig, $this->async, $this->ramCache);
        $this->atpi = new Atpi($this->router, $this->rateLimiter, $this->uid, $this->liveData, $atpiCfg);

        $cache = $this->createCache($cacheConfig);
        $this->cacheAtom = $cache;
        $this->reportServerIdentity($cache);

        $this->http = HttpClient::fromConfig(
            config: self::configOf('http', isRequired: false),
            async: $this->async,
            cache: $cache,
            probe: fn(): ?RuntimeProbeInterface => $this->probe,
            defer: fn(callable $task): mixed => $this->afterResponse($task),
        );

        $this->datetime = new DateTime();
        $this->datetime::setGlobalDefine((object) [
            'date' => $appConfig['dateFormat'],
            'time' => $appConfig['timeFormat'],
            'locale' => $appConfig['locale'],
            'datetime' => $appConfig['datetimeFormat'],
            'timezone' => $appConfig['toTimezone'],
        ]);
        $this->datetime::setDefaultLocale();
        $this->datetime->setDefaultTimezone();
        $this->datetime::setMacro();

        $this->user = null;
        $this->account = null;

        $this->modul = new Modul(self::configOf('modul'), $this->filesystem, $this->log);

        $serverAddr = Settings::of($request->getServerParams())->string('SERVER_ADDR', '127.0.0.1');

        if ($this->isDatabaseEnabled()) {
            $dbSettings = Settings::of($dbConfig);
            $dbClass = Database::resolveWrapperClass($dbConfig);
            $database = new $dbClass($this->datetime, [
                ...$dbSettings->section('driver')->all(),
                'uri' => self::$ROOT_URI,
                'server_addr' => $serverAddr,
            ]);
            $this->db = $database;

            if (self::shouldAutoMigrate($appConfig, $dbConfig)) {
                $this->runAutomaticSqlMigrations($appConfig, $dbConfig, $serverAddr);
            }

            $allowedSettings = $dbSettings->section('allowedValues');
            $this->safetyDataStructureVariable = new SafetyDataStructureVariable(
                $database,
                $cache,
                $allowedSettings->int('cacheSeconds', 60),
            );
            $this->allowedValues = AllowedValues::forApplication($this, $this->safetyDataStructureVariable, $allowedSettings->all());
        }

        $this->session = $this->createSession($request, $response, isStored: \PHP_SAPI !== 'cli' && $this->hasStoredSessions());

        $shrinkConfig = $appSettings->section('shrink')->all();
        $this->resourcesPath = new ResourcesPath(self::$ROOT_DIR, $shrinkConfig);
        $this->webResourcesPath = new WebResourcesPath(isset($appConfig['uri']) ? self::$ROOT_URI : null, $shrinkConfig);

        $skipInitialUiBuild = $this->isAtpi
            || $this->isLiveData
            || (
                !$this->runtime->isSwooleMode()
                && (
                    $request->wantsEventStream()
                    || $this->atpi->shouldSkipUiOnBoot($request)
                )
            );

        // Pages are not prepared (CSS and JavaScript, manifest, JSON-LD, tags of <head>) in the ATPI and LiveData modes!
        if (!$skipInitialUiBuild) {
            $this->modul->preparePage($this);
            $webResPaths = $this->webResourcesPath->all();
            $headConfig = $appSettings->section('head')->all();

            if (!empty($headConfig['on'])) {
                $this->head = new Head();
                if (!empty($headConfig['autoGenerate'])) {
                    $this->headTag = HeadGenerate::autoGenerate(
                        $this->head,
                        $headConfig,
                        (object) [
                            'title' => $appConfig['name'],
                            'description' => $headConfig['description'],
                            'uri' => $appConfig['uri'],
                            'canonical' => $request->getUrl(),
                            'image' => $webResPaths['resources'],
                            'manifest' => $webResPaths['webManifest'],
                            'script' => [
                                'scheme' => $this->scheme,
                            ],
                        ],
                    );
                }
            }

            if ($this->scheme !== '' && $appSettings->section('scheme')->bool('automaticallyFreeMemory')) {
                $this->scheme = '';
            }
        }

        $this->permissions = Permissions::forApplication($this, self::configOf('permission', isRequired: false));

        $this->data = new DataRegistry();
        $this->quick = Quick::fromConfig();
        $this->runner = new Runner();
        $this->view = new View(quick: $this->quick, runner: $this->runner);
        $this->modul->boot($this);
        $this->assertVisitorsAreGuarded($appConfig);

        $this->bootDurationNs = \hrtime(true) - $bootStartNs;
    }

    public function attachProbe(RuntimeProbeInterface $probe): void
    {
        $this->probe = CompositeRuntimeProbe::attach($this->probe, $probe);
    }

    public function dotConfig(string $path, mixed $default = null): mixed
    {
        return DotConfig::get($path, $default);
    }

    public function isMicroserviceMode(): bool
    {
        return $this->isMicroservice;
    }

    public function isAtpiMode(): bool
    {
        return $this->isAtpi;
    }

    public function isLiveDataMode(): bool
    {
        return $this->isLiveData;
    }

    public function isNoDbMode(): bool
    {
        return $this->isNoDb;
    }

    public function isDatabaseEnabled(): bool
    {
        return !$this->isNoDb;
    }

    public function getDatabase(): Database
    {
        if ($this->db === null || $this->isNoDb) {
            throw new RuntimeException('Database access is disabled because Atom is running in stateless noDB / microservice mode.');
        }

        return $this->db;
    }

    /**
     * Returns the core PSR-6 / PSR-16 `CacheWrapper` instance bound to this kernel.
     */
    public function getCache(): CacheWrapper
    {
        if ($this->cacheAtom === null) {
            $this->cacheAtom = new CacheWrapper(logger: $this->log);
            $this->cacheAtom->initFilesystemAdapter(
                'atom_atom',
                1000,
                (self::$ROOT_DIR !== '' ? \rtrim(self::$ROOT_DIR, '/\\') . \DIRECTORY_SEPARATOR : '') . 'runtime/cache',
            );
        }

        return $this->cacheAtom;
    }

    /**
     * Alias for `getCache()` returning the default `CacheWrapper` instance of the kernel.
     */
    public function cache(): CacheWrapper
    {
        return $this->getCache();
    }

    /**
     * @template T
     * @param callable(): T $task
     * @return QueuedAsyncEvent<T>
     */
    public function scheduleAsync(callable $task, Duration|int|float|null $delay = null, string $name = ''): QueuedAsyncEvent
    {
        return $this->asyncQueue->atTime($task, $delay, $name);
    }

    /**
     * @template T
     * @param callable(): T $task
     * @return QueuedAsyncEvent<T>
     */
    public function beforeResponse(callable $task, Duration|int|float|null $delay = null, string $name = ''): QueuedAsyncEvent
    {
        return $this->asyncQueue->beforeResponse($task, $delay, $name);
    }

    /**
     * @template T
     * @param callable(): T $task
     * @return QueuedAsyncEvent<T>
     */
    public function afterResponse(callable $task, Duration|int|float|null $delay = null, string $name = ''): QueuedAsyncEvent
    {
        return $this->asyncQueue->afterResponse($task, $delay, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function flushAfterResponse(): array
    {
        $results = $this->asyncQueue->flushAfterResponse();
        $this->triggerEvent(self::EVENT_AFTER_RESPONSE);
        $this->saveSession();

        return $results;
    }

    /**
     * @param array<string, mixed>|null $options Settings that replace those from `config/app.php`
     */
    public function createOpenSwooleServer(?array $options = null): OpenSwooleServer
    {
        return OpenSwooleServer::fromConfig($this, self::configOf('app'), $options ?? []);
    }

    /**
     * Makes the next `run()` start the server instead of answering one request. The command `php atom.php serve`
     * uses it to load the application with its routes from `public/index.php`.
     *
     * @param array<string, mixed> $options Settings that replace those from `config/app.php`
     */
    public static function serveOnRun(array $options = []): void
    {
        self::insteadOfRun(static fn(self $app) => $app->createOpenSwooleServer($options !== [] ? $options : null)->start());
    }

    /**
     * Gives the application made by the entry file to this function, instead of answering a request. Used by commands
     * that need the routes written in `public/index.php`.
     *
     * @param Closure(self): mixed $work
     */
    public static function insteadOfRun(Closure $work): void
    {
        self::$insteadOfRun = $work;
    }

    /**
     * @param (callable(object): void)|null $onStart
     */
    public function serve(?callable $onStart = null): void
    {
        $this->createOpenSwooleServer()->start($onStart);
    }

    /**
     * Called by the server before the first request. Without it visitors would share one session when `APP_RUNTIME_ENGINE`
     * in `.env` names another engine than the one really used.
     */
    public function becomeServer(bool $isOpenSwoole): void
    {
        if ($this->runtime->isPersistentWorker()) {
            return;
        }

        $this->runtime = $this->runtime->asServer($isOpenSwoole);
        $this->asyncQueue->withRuntime($this->runtime);
        $this->log->keepFilesOpen(true);
    }

    /**
     * Registers how the signed-in user is found from the session. On a persistent server it runs for every visitor.
     *
     * @param Closure(self): void $resolver
     */
    public function resolveUserWith(Closure $resolver): void
    {
        $this->userResolver = $resolver;
    }

    /**
     * Replaces the storage of visitor sessions used on a persistent server.
     */
    public function useSessionStore(SessionStoreInterface $store): void
    {
        $this->sessionStore = $store;
    }

    /**
     * Value that a module needs once for the current visitor. It is made on first use and is not visible to other visitors,
     * also those served by the same process at the same time.
     *
     * @template T
     * @param Closure(): T $create
     * @return T
     */
    public function rememberForVisitor(string $name, Closure $create): mixed
    {
        return $this->scope()->remember($name, $create);
    }

    /**
     * Whether `rememberForVisitor()` has already made this value.
     */
    public function isRememberedForVisitor(string $name): bool
    {
        return $this->scope()->hasValue($name);
    }

    /**
     * @throws LogicException When no request is being handled
     */
    public function currentRequest(): Request
    {
        return $this->request ?? throw new LogicException('The application has no request now.');
    }

    /**
     * @throws LogicException When no request is being handled
     */
    public function currentResponse(): Response
    {
        return $this->response ?? throw new LogicException('The application has no response now.');
    }

    private function scope(): RequestScope
    {
        return RequestScope::ofCoroutine() ?? $this->activeScope ?? ($this->bootScope ??= new RequestScope());
    }

    /**
     * Separates the visitor who sent `$request` from everyone served by this process before or at the same time.
     */
    private function openVisitorScope(Request $request, Response $response): void
    {
        $this->bootScope ??= new RequestScope();
        $boot = $this->bootScope;
        $isNative = $response->emitsNativeHeaders() && \PHP_SAPI !== 'cli' && !$this->hasStoredSessions();
        $session = $this->createSession($request, $response, isStored: !$isNative);

        $scope = $boot->forVisitor($request, $response, $session);
        $resolver = $this->userResolver;
        if ($resolver !== null) {
            $scope->userResolver = function () use ($resolver): void {
                $resolver($this);
            };
        }

        if (!$scope->bindToCoroutine()) {
            $this->activeScope = $scope;
        }
    }

    /**
     * Forgets the visitor of the finished request on a persistent server without coroutines.
     */
    public function closeVisitorScope(): void
    {
        $this->activeScope = null;
    }

    /**
     * Cache of the kernel in the place chosen by `CACHE_DRIVER`. Every driver other than Redis uses files.
     *
     * Waiting for a Redis server that does not answer takes over a second, so after a failure files are used for
     * a minute without asking again.
     *
     * @param array<string, mixed> $cacheConfig
     */
    private function createCache(array $cacheConfig): CacheWrapper
    {
        $settings = Settings::of($cacheConfig);
        $namespace = $settings->string('prefix', 'atom_') . 'atom';
        $driver = $settings->section('driver');
        // `realpath()` in the configuration gives false until the directory exists.
        $path = $driver->string('path') ?: self::$ROOT_DIR . 'runtime/cache';
        $cache = new CacheWrapper(logger: $this->log);
        $cache->initFilesystemAdapter($namespace, 1000, $path);

        if ($driver->string('driver') !== 'redis' || $cache->has(self::REDIS_DOWN_KEY)) {
            return $cache;
        }

        $cache->initRedis(self::redisDsn($driver), $namespace, 1000);
        if (!$cache->isReady()) {
            $this->log->warning('Redis is not available, so the cache of the application is stored in files.');
            $cache->initFilesystemAdapter($namespace, 1000, $path);
            $cache->set(self::REDIS_DOWN_KEY, true, 60);
        }

        return $cache;
    }

    /**
     * Two servers with the same UUID, or a UUID that may change, would make the entries of servers impossible to tell apart.
     */
    private function reportServerIdentity(CacheWrapper $cache): void
    {
        $previousHost = $this->server->noticeNewHost();
        if ($previousHost !== null) {
            $this->log->warning(
                'The UUID of this server was made on a machine with another name. It is right when the machine was renamed. When '
                . 'the project was copied, give the copy its own UUID with: php atom.php server:id --renew',
                ['uuid' => $this->server->uuid, 'previous' => $previousHost, 'hostname' => $this->server->hostname],
            );
        }

        if (!$this->server->isStored && !$cache->has(self::NO_SERVER_FILE_KEY)) {
            $cache->set(self::NO_SERVER_FILE_KEY, true, 3600);
            $this->log->warning(
                'The UUID of this server cannot be saved in runtime/state/server.json, so it is made from the name of the machine '
                . 'and changes with it. Allow writing to this directory or set APP_SERVER_UUID.',
                ['uuid' => $this->server->uuid],
            );
        }
    }

    /**
     * @param Settings $driver Entry `choices.redis` of `config/cache.php`
     */
    private static function redisDsn(#[SensitiveParameter] Settings $driver): string
    {
        $user = $driver->string('username');
        $password = $driver->string('password');
        $login = $password === '' ? '' : \rawurlencode($user) . ($user !== '' ? ':' : '') . \rawurlencode($password) . '@';
        $host = $driver->string('host', '127.0.0.1');
        $host = \str_contains($host, ':') && !\str_starts_with($host, '[') ? "[{$host}]" : $host;

        return \sprintf('redis://%s%s:%d/%d?', $login, $host, $driver->int('port', 6379), $driver->int('database'))
            . \http_build_query(['timeout' => $driver->float('timeout', 1.5), 'read_timeout' => $driver->float('readTimeout', 1.5)]);
    }

    /**
     * Content of a file from `config/`.
     *
     * @param bool $isRequired Whether a file that was not loaded stops the application, instead of being empty
     * @return array<string, mixed>
     */
    private static function configOf(string $name, bool $isRequired = true): array
    {
        return $isRequired || Config::isLoaded($name) ? Config::get($name) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionConfig(): array
    {
        return self::configOf('session', isRequired: false);
    }

    /**
     * Whether `SESSION_DRIVER` chooses a storage other than the native sessions of PHP.
     */
    private function hasStoredSessions(): bool
    {
        return $this->sessionStore !== null
            || \in_array(Settings::of($this->sessionConfig())->section('driver')->string('driver'), ['redis', 'file', 'database'], true);
    }

    private function createSession(Request $request, Response $response, bool $isStored): Session
    {
        $config = $this->sessionConfig();

        return $isStored
            ? Session::forRequest($config, $this->sessionStoreFor($config), $request, $response)
            : new Session($config);
    }

    /**
     * Files replace a Redis server that does not answer and a database without a usable table. They are used for a minute,
     * then the chosen storage is tried again.
     *
     * @param array<string, mixed> $sessionConfig
     */
    private function sessionStoreFor(array $sessionConfig): SessionStoreInterface
    {
        if ($this->sessionStore !== null) {
            return $this->sessionStore;
        }

        $driver = Settings::of($sessionConfig)->section('driver');
        $path = $driver->string('path', 'runtime/sessions');
        $isAbsolute = \preg_match('#^(?:[a-zA-Z]:)?[/\\\\]#', $path) === 1;
        $files = new FileSessionStore($isAbsolute ? $path : self::$ROOT_DIR . $path);
        if ($driver->string('driver') === 'database') {
            return $this->databaseSessionStore($driver->string('table', 'sessions')) ?? $files;
        }
        if ($driver->string('driver') !== 'redis') {
            return $this->sessionStore = $files;
        }

        $cache = $this->getCache();
        if (!$cache->has(self::SESSION_REDIS_DOWN_KEY)) {
            $redis = new RespRedisAdapter($driver->all());
            if ($redis->isAvailable()) {
                return $this->sessionStore = new RedisSessionStore($redis);
            }

            $cache->set(self::SESSION_REDIS_DOWN_KEY, true, 60);
            $this->log->warning('Redis is not available, so for a minute sessions of visitors are stored in files.');
        }

        return $files;
    }

    /**
     * @return DatabaseSessionStore|null Null when sessions cannot be kept in the database now
     */
    private function databaseSessionStore(string $table): ?DatabaseSessionStore
    {
        $cache = $this->getCache();
        if ($this->db === null || $cache->has(self::SESSION_TABLE_FAILED_KEY)) {
            return null;
        }

        $store = new DatabaseSessionStore($this->db, $table);
        $readyKey = self::SESSION_TABLE_READY_KEY . '.' . \hash('xxh3', $table);
        try {
            if (!$cache->has($readyKey)) {
                $store->prepare();
                $cache->set($readyKey, true, 3600);
            }
        } catch (Throwable $e) {
            $cache->set(self::SESSION_TABLE_FAILED_KEY, true, 60);
            $this->log->error('Sessions cannot be kept in the database, so for a minute they are stored in files: ' . $e->getMessage());

            return null;
        }

        return $this->sessionStore = $store;
    }

    private function saveSession(): void
    {
        $session = $this->session;
        if ($session === null) {
            return;
        }

        try {
            $saved = $session->save();
        } catch (Throwable $e) {
            $saved = false;
            $this->log->captureThrowable($e, 'session_store');
        }

        if (!$saved) {
            $this->log->error('The session of the visitor was not stored.');
        }
    }

    /**
     * Stateless request handler supporting Website HTML, ATPI JSON/NDJSON/Problem+JSON, and LiveData SSE (`EventSource`).
     */
    public function handle(?Request $request = null, ?Response $response = null): string
    {
        if ($request !== null && $this->runtime->isPersistentWorker()) {
            $this->openVisitorScope(
                $request,
                $response ?? ($this->runtime->isSwooleMode() ? Response::createIsolated() : new Response()),
            );
        } else {
            if ($request !== null) {
                $this->request = $request;
                $this->locale = null;
                $this->permissionLimit = null;
                $this->scope()->forgetValues();
            }
            if ($response !== null) {
                $this->response = $response;
            }
        }

        $scope = $this->scope();
        $scope->requestId = $this->currentRequest()->getCorrelationId('X-Correlation-ID')
            ?? $this->currentRequest()->getCorrelationId('X-Request-ID')
            ?? ($scope === $this->bootScope ? $this->log->getRequestId() : Uuid::v7()->toString());

        $requestStartedNs = \hrtime(true);
        $this->browserProtection->addHeaders($this->currentRequest(), $this->currentResponse());

        $routeAtpiMeta = $this->router->matchAtpiMeta($this->currentRequest());
        $routeFormatOverride = $routeAtpiMeta['format'] ?? null;
        $isRouteAtpi = $routeAtpiMeta !== null && $routeAtpiMeta['atpi'];

        $enforceAtpi = ($isRouteAtpi && $this->atpi->isEnabled())
            || $this->atpi->shouldEnforceForRequest($this->currentRequest(), $this->isAtpi);
        $isSseRequest = $this->isLiveData || ($routeFormatOverride === null && $this->currentRequest()->wantsEventStream());

        if ($isSseRequest) {
            $this->currentResponse()->lockFormat(ResponseFormat::EventStream, strict: true);
        } elseif ($enforceAtpi) {
            $this->currentResponse()->lockFormat(
                $this->atpi->resolveFormat($routeFormatOverride),
                $this->atpi->isStrictFormat(),
            );
        }

        $probe = $this->probe;
        $rootSpanId = '';
        $caughtException = null;
        $isInterrupted = false;
        $finalOutput = '';

        if ($probe !== null) {
            $probe->onRequestStart($this->currentRequest(), $this->currentResponse());
            $probe->recordTraversedFile(__FILE__, 'kernel', __LINE__);
            $rootSpanId = $probe->startSpan('kernel.handle', 'core', __FILE__, __LINE__, [
                'method' => $this->currentRequest()->getMethod(),
                'url' => $this->currentRequest()->getUrl(),
            ]);
        }

        try {
            // Earliest-stage kernel gates: block banned IPs/CIDRs/Fingerprints/Countries (`403`)
            // and rate-limited IPs/tokens (`429`) / oversized payloads (`413`) before any DB/Session/Controller work!
            if (isset($this->accessGuard)) {
                $this->accessGuard->enforceRequest($this->currentRequest(), $this->currentResponse());
            }
            $this->rateLimiter->enforceRequest($this->currentRequest(), $this->currentResponse(), 'global');
            $this->bearer->enforce($this->currentRequest());
            $atpi = $enforceAtpi ? $this->atpi : null;
            $this->csrf->enforce($this->currentRequest(), $this->session, $atpi?->corsOrigin() ?? '', $atpi?->corsAllowsCredentials() ?? false);

            $this->triggerEvent(self::EVENT_BEFORE_REQUEST);

            $httpsAddress = $enforceAtpi || $isSseRequest ? null : $this->findHttpsRedirect();
            if ($httpsAddress !== null) {
                $this->browserProtection->redirect($this->currentResponse(), $httpsAddress);
            } elseif ($enforceAtpi) {
                $this->headTag = '';
                $this->scheme = '';
                $this->currentResponse()->markAtpiManaged(true);

                $preflight = $this->atpi->prepareRequest(
                    request: $this->currentRequest(),
                    response: $this->currentResponse(),
                    enforceRateLimit: true,
                    formatOverride: $routeFormatOverride,
                    requestId: $scope->requestId,
                );
                if ($preflight !== null) {
                    $finalOutput = $preflight;
                } else {
                    $rawResult = $this->router->resolve($this->currentRequest(), $this->currentResponse());
                    $durationMs = \round((\hrtime(true) - $requestStartedNs) / 1_000_000, 3);
                    $finalOutput = $this->atpi->normalizeReturnValue($rawResult, $this->currentRequest(), $this->currentResponse(), $durationMs);
                }
            } else {
                $output = $this->router->resolve($this->currentRequest(), $this->currentResponse());
                if (\is_string($output)) {
                    $finalOutput = $output;
                } elseif (\is_array($output) || $output instanceof JsonSerializable) {
                    $finalOutput = $this->currentResponse()->json($output, $this->currentResponse()->getStatusCode());
                } elseif ($output === null || \is_scalar($output) || $output instanceof Stringable) {
                    $finalOutput = (string) $output;
                } else {
                    throw new RuntimeException('A route returned a value that cannot be sent as an answer: ' . \get_debug_type($output) . '.');
                }

                $this->currentResponse()->assertPayloadConformsToFormat($finalOutput);
            }
        } catch (HttpResponseException $e) {
            $isInterrupted = true;
            $this->currentResponse()->statusCode($e->status);
            foreach ($e->headers as $name => $value) {
                $this->currentResponse()->setHeader($name, $value);
            }
            $finalOutput = $e->content;
        } catch (Throwable $e) {
            $caughtException = $e;
            $isInterrupted = true;
            $code = (int) $e->getCode();
            $resolvedStatus = ($code >= 400 && $code <= 599) ? $code : 500;
            $this->currentResponse()->statusCode($resolvedStatus, $e::class . ': ' . $e->getMessage());

            if ($e instanceof TooManyRequestsException) {
                $this->currentResponse()->setHeader('Retry-After', (string) $e->retryAfterSeconds());
            } elseif ($e instanceof MethodNotAllowedException) {
                $this->currentResponse()->setHeader('Allow', \implode(', ', $e->allowedMethods));
            }

            $this->log->captureThrowable($e, 'http_kernel', [
                'status' => $resolvedStatus,
                'method' => $this->currentRequest()->getMethod(),
                'url' => $this->currentRequest()->getUrl(),
            ], self::refusalPriority($e, $resolvedStatus));

            if ($probe !== null) {
                $probe->recordTraversedFile($e->getFile(), 'exception', $e->getLine());
                $probe->onResponseStatusChanged(
                    $resolvedStatus,
                    'Exception ' . $e::class . ': ' . $e->getMessage(),
                    $e->getFile(),
                    $e->getLine(),
                    null,
                );
            }

            $isDebug = !empty(self::configOf('app', isRequired: false)['debug']);
            $durationMs = \round((\hrtime(true) - $requestStartedNs) / 1_000_000, 3);

            $enforcedFmt = $this->currentResponse()->getEnforcedFormat();
            $isAtpiPrefixNotFound = ($e instanceof NotFoundException || $e instanceof MethodNotAllowedException)
                && $this->atpi->isEnabled()
                && $this->atpi->prefix() !== ''
                && $this->currentRequest()->isAtpiRequest($this->atpi->prefix());

            if ($isSseRequest || $enforcedFmt === ResponseFormat::EventStream) {
                $this->currentResponse()->unlockFormat();
                $this->currentResponse()->lockFormat(ResponseFormat::EventStream, strict: true);
                $this->currentResponse()->prepareEventStreamHeaders();
                $finalOutput = SseEvent::error(
                    message: ($isDebug || $resolvedStatus < 500) ? $e->getMessage() : 'Internal stream error.',
                    code: $e instanceof ResponseFormatViolationException ? 'format_violation' : 'stream_error',
                    extra: ['status' => $resolvedStatus],
                )->toFrame();
            } elseif (
                $enforceAtpi
                || $isAtpiPrefixNotFound
                || $this->currentRequest()->wantsJson()
                || $enforcedFmt->isDataFormat()
                || $e instanceof ResponseFormatViolationException
            ) {
                $finalOutput = $this->atpi->renderThrowable(
                    throwable: $e,
                    request: $this->currentRequest(),
                    response: $this->currentResponse(),
                    debug: $isDebug,
                    durationMs: $durationMs,
                    format: $enforcedFmt->isDataFormat() ? null : $routeFormatOverride,
                );
            } else {
                $debugPage = $isDebug ? $this->modul->find(ErrorPageInterface::class) : null;
                if ($debugPage !== null) {
                    $finalOutput = $debugPage->renderThrowable($e, $this->currentRequest());
                } else {
                    if ($this->view?->exists('_error') === true) {
                        // Details of a server error (queries, paths, addresses) stay in the log.
                        $shown = $isDebug || $resolvedStatus < 500 ? $e : new Exception('Internal Server Error', $resolvedStatus);
                        try {
                            $finalOutput = $this->router->renderView('_error', ['exception' => $shown]);
                        } catch (Throwable $viewError) {
                            // The layout may need data that only a working page has.
                            $this->log->error('The error page cannot be shown: ' . $viewError->getMessage(), ['exception' => $viewError]);
                        }
                    }
                    if ($finalOutput === '') {
                        $safeMsg = \htmlspecialchars(
                            FrameworkText::ofException($resolvedStatus < 500 ? $e : new Exception('Internal Server Error')),
                            \ENT_QUOTES | \ENT_SUBSTITUTE,
                            'UTF-8',
                        );
                        $finalOutput = "<!doctype html><html><body><h1>HTTP {$resolvedStatus}</h1><p>{$safeMsg}</p></body></html>";
                    }
                }
            }
        } finally {
            $this->controller = null;
            $this->triggerEvent(self::EVENT_BEFORE_RESPONSE);
            if ($isInterrupted) {
                // The tasks below use other connections and could wait for the one kept by an unfinished transaction.
                $this->db?->releaseConnection(isAbandoned: true);
            }
            $this->asyncQueue->flushBeforeResponse();
            $this->triggerEvent(self::EVENT_AFTER_REQUEST);
            $this->saveSession();

            if ($probe !== null) {
                if ($rootSpanId !== '') {
                    $probe->endSpan($rootSpanId, ['status' => $this->currentResponse()->getStatusCode()], $caughtException);
                }

                $reqSnapshot = $this->currentRequest();
                $resSnapshot = $this->currentResponse();
                $outSnapshot = $finalOutput;
                $errSnapshot = $caughtException;

                if ($this->runtime->canReturnResponseAndContinue()) {
                    $this->afterResponse(
                        static function () use ($probe, $reqSnapshot, $resSnapshot, $outSnapshot, $errSnapshot): void {
                            $probe->onRequestEnd($reqSnapshot, $resSnapshot, $outSnapshot, $errSnapshot);
                        },
                        name: 'kernel.probe_request_end',
                    );
                } else {
                    $probe->onRequestEnd($reqSnapshot, $resSnapshot, $outSnapshot, $errSnapshot);
                }
            }
        }

        return $this->currentRequest()->isHead() ? '' : $finalOutput;
    }

    /**
     * A wrong address or a missing permission is an answer to the visitor, not a fault of the application, so it does
     * not fill the log with errors. An exception of another library may only look like one; it stays a warning.
     *
     * @return int|null Null keeps the default level of `T4LOG::captureThrowable()`
     */
    private static function refusalPriority(Throwable $e, int $status): ?int
    {
        if ($status >= 500) {
            return null;
        }

        return \str_starts_with($e::class, 'Atom\\Exception\\') || $e instanceof AtpiException
            ? T4LOG::PRIORITY_NOTICE
            : T4LOG::PRIORITY_WARNING;
    }

    private function findHttpsRedirect(): ?string
    {
        $address = $this->browserProtection->httpsAddress($this->currentRequest());
        if ($address === null || !$this->browserProtection->isHttpsHiddenByProxy($this->currentRequest())) {
            return $address;
        }

        $this->log->warning('The visitor uses HTTPS, but the application sees HTTP. Add the address of the proxy to APP_TRUSTED_PROXIES.');

        return null;
    }

    /**
     * Executes the HTTP / ATPI / LiveData SSE lifecycle, streaming `text/event-stream` chunks incrementally
     * when `$this->response->hasStream()` is active, detaching client I/O early when PHP allows,
     * and draining `AfterResponse` async tasks afterwards.
     */
    public function run(): void
    {
        if (self::$insteadOfRun !== null) {
            $work = self::$insteadOfRun;
            self::$insteadOfRun = null;
            $work($this);
            return;
        }

        $autoServe = Settings::of(self::configOf('app'))->section('stateless')->bool('autoStartServerInCli');

        if ($autoServe && \PHP_SAPI === 'cli' && $this->runtime->isSwooleMode()) {
            $this->serve();
            return;
        }

        $body = $this->handle();

        if ($this->currentResponse()->hasStream()) {
            $stream = $this->currentResponse()->consumeStream();
            if ($stream !== null && !$this->currentRequest()->isHead()) {
                foreach ($stream as $chunk) {
                    if (\connection_aborted() === 1) {
                        break;
                    }
                    echo (string) $chunk;
                    $this->flushOutputBuffersSafely();
                }
            }
        } else {
            echo $body;
        }

        if ($this->runtime->canReturnResponseAndContinue()) {
            $this->flushOutputBuffersSafely();
            $this->runtime->flushResponseToClient();
        }

        $this->flushAfterResponse();
    }

    public function executeShutdownHandler(): void
    {
        if ($this->shutdownExecuted) {
            return;
        }
        $this->shutdownExecuted = true;

        try {
            $this->log->captureFatalShutdown();

            if ($this->asyncQueue->pendingCount() > 0) {
                if ($this->runtime->canReturnResponseAndContinue()) {
                    $this->flushOutputBuffersSafely();
                    $this->runtime->flushResponseToClient();
                }
                $this->asyncQueue->drainAll();
            }

            $this->triggerEvent(self::EVENT_SHUTDOWN);
            // The answer may have been ended by `exit`, for example in `Response::exitWithMessage()`.
            $this->saveSession();
        } catch (Throwable $e) {
            $this->log->captureThrowable($e, 'kernel_shutdown');
        }
    }

    public function triggerEvent(string $eventName): void
    {
        $callbacks = $this->eventListeners[$eventName] ?? [];
        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    public function on(string $eventName, callable $callback): void
    {
        $this->eventListeners[$eventName][] = $callback;
    }

    /**
     * Bans must not stop working only because their module is missing in `config/modul.php`.
     *
     * @param array<string, mixed> $appConfig
     */
    private function assertVisitorsAreGuarded(array $appConfig): void
    {
        if ($this->accessGuard === null && self::resolveFlag(Settings::of($appConfig)->section('security')->all()['blocker'] ?? false)) {
            throw new RuntimeException(
                'Blocking of visitors is on (security.blocker in config/app.php), but the module AccessGuard is off. '
                . 'Switch the module on in config/modul.php, or set SECURITY_BLOCKER_ON=false.',
            );
        }
    }

    /**
     * @param array<string, mixed> $appConfig
     */
    public static function resolveMicroserviceMode(array $appConfig): bool
    {
        if (\strtolower(Settings::of($appConfig)->string('atomRole')) === 'microservice') {
            return true;
        }

        if (\is_array($appConfig['stateless'] ?? null) && \is_array($appConfig['stateless']['microservice'] ?? null)) {
            if (self::resolveFlag($appConfig['stateless']['microservice']['on'] ?? false)) {
                return true;
            }
        }

        return self::resolveFlag($appConfig['microservice'] ?? false);
    }

    /**
     * @param array<string, mixed> $appConfig
     */
    public static function resolveAtpiMode(array $appConfig): bool
    {
        return \strtolower(\trim(Settings::of($appConfig)->string('atomRole'))) === 'atpi';
    }

    /**
     * @param array<string, mixed> $appConfig
     */
    public static function resolveLiveDataMode(array $appConfig): bool
    {
        return \strtolower(\trim(Settings::of($appConfig)->string('atomRole'))) === 'livedata';
    }

    public static function resolveFlag(mixed $raw): bool
    {
        if (\is_bool($raw)) {
            return $raw;
        }

        if (\is_array($raw)) {
            return !empty($raw['on']);
        }

        return (bool) $raw;
    }

    /**
     * @param array<string, mixed> $appConfig
     * @param array<string, mixed> $dbConfig
     */
    public static function shouldAutoMigrate(array $appConfig, array $dbConfig = []): bool
    {
        if (self::resolveFlag($appConfig['autoMigrate'] ?? false)) {
            return true;
        }

        if (\is_array($dbConfig['migrations'] ?? null) && self::resolveFlag($dbConfig['migrations']['autoMigrate'] ?? false)) {
            return true;
        }

        return false;
    }

    private function registerShutdownLifecycle(): void
    {
        self::$activeAppShutdownRef = WeakReference::create($this);

        if (self::$coreShutdownRegistered || $this->runtime->inSwooleCoroutine) {
            return;
        }

        self::$coreShutdownRegistered = true;
        \register_shutdown_function(static function (): void {
            $kernel = self::$activeAppShutdownRef?->get();
            if ($kernel !== null) {
                $kernel->executeShutdownHandler();
            }
        });
    }

    private function flushOutputBuffersSafely(): void
    {
        if (\PHP_SAPI === 'cli') {
            return;
        }

        if ((Settings::of(\ob_get_status())->int('flags') & \PHP_OUTPUT_HANDLER_FLUSHABLE) !== 0) {
            \ob_flush();
        }
        \flush();
    }

    /**
     * @param array<string, mixed> $appConfig
     * @param array<string, mixed> $dbConfig
     */
    private function runAutomaticSqlMigrations(array $appConfig, array $dbConfig, string $serverAddr = '127.0.0.1'): void
    {
        if ($this->db === null || !$this->isDatabaseEnabled()) {
            return;
        }

        $autoCfg = \is_array($appConfig['autoMigrate'] ?? null) ? $appConfig['autoMigrate'] : [];
        $runCore = (bool) ($autoCfg['core'] ?? true);
        $runModules = (bool) ($autoCfg['modules'] ?? true);
        $runApp = (bool) ($autoCfg['app'] ?? true);

        $appliedCore = [];
        $appliedModules = [];
        $appliedApp = [];

        try {
            $migrations = $this->db->getMigrations();
            $appliedCore = $runCore ? $migrations->applyCoreMigrations() : [];

            if ($runModules) {
                $prefix = $this->db->getTablePrefix();
                $runner = $this->modul->migrations($this->db->pdo, $prefix, self::$ROOT_URI, $serverAddr);
                foreach (\array_keys($this->modul->getLoadedModules()) as $moduleName) {
                    $appliedModules = [...$appliedModules, ...$runner->migrateUp($moduleName)];
                }
            }

            $appliedApp = $runApp ? $migrations->applyAppMigrations() : [];
        } catch (Throwable $e) {
            $this->reportFailedAutoMigration($this->db, $e);
        }

        $appliedCoreApp = [...$appliedCore, ...$appliedApp];

        if ($appliedCoreApp !== [] || $appliedModules !== []) {
            $this->log->info('Automatic SQL migrations executed on startup.', [
                'core' => $appliedCore,
                'modules' => $appliedModules,
                'app' => $appliedApp,
                'core_and_app' => $appliedCoreApp,
            ]);
        }
    }

    /**
     * One wrong migration must not turn off the whole website. The next start tries again, and the commands `migrate`
     * and `module:migrate` still stop with the error.
     */
    private function reportFailedAutoMigration(Database $database, Throwable $e): void
    {
        $this->log->captureThrowable($e, 'auto-migration', priority: T4LOG::PRIORITY_CRIT);

        try {
            // A migration may stop in the middle of a transaction, and then the request would lose what it saves.
            while ($database->isTransactionActive()) {
                $database->rollBack();
            }
            if ($database->pdo->inTransaction()) {
                $database->pdo->rollBack();
            }
        } catch (Throwable $rollbackError) {
            $this->log->captureThrowable($rollbackError, 'auto-migration');
        }
    }
}
