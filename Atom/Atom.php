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
use Atom\Component\Scheme\SchemeGenerate;
use Atom\Config\Config;
use Atom\Config\DotConfig;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\Detect\BotDetector;
use Atom\Dom\Dom;
use Atom\Exception\HttpResponseException;
use Atom\Exception\MethodNotAllowedException;
use Atom\Exception\NotFoundException;
use Atom\Exception\TooManyRequestsException;
use Atom\FileSystem\FileSystem;
use Atom\FileSystem\ResourcesPath;
use Atom\FileSystem\WebResourcesPath;
use Atom\Generate\Manifest\WebAppManifest;
use Atom\Head\Head;
use Atom\Head\HeadGenerate;
use Atom\HttpClient\HttpClient;
use Atom\HttpFoundation\BrowserDetector;
use Atom\HttpFoundation\ConnectionInformation;
use Atom\HttpFoundation\Exception\ResponseFormatViolationException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\RequestScope;
use Atom\HttpFoundation\Response;
use Atom\HttpFoundation\ResponseFormat;
use Atom\LiveData\LiveData;
use Atom\LiveData\SseEvent;
use Atom\Log\LogEvent;
use Atom\Log\T4LOG;
use Atom\Modules\AccessGuard\AccessGuard;
use Atom\Modules\AtomCluster\AtomCluster;
use Atom\Modules\ErrorDebugger\ErrorDebugger;
use Atom\Modules\Modul;
use Atom\Modules\Translation\FrameworkText;
use Atom\Modules\Translation\Translator;
use Atom\Modules\UserAuth\Account;
use Atom\Modules\UserAuth\UserModel;
use Atom\Permission\Permissions;
use Atom\Quick\Quick;
use Atom\Runner\Runner;
use Atom\Security\BrowserProtection;
use Atom\Security\ConnectionSaving;
use Atom\Security\BearerGuard;
use Atom\Security\CsrfGuard;
use Atom\Security\RateLimiter;
use Atom\Security\SafetyDataStructureVariable;
use Atom\Security\ServerDataVariable;
use Atom\Session\Session;
use Atom\Session\Store\FileSessionStore;
use Atom\Session\Store\RedisSessionStore;
use Atom\Session\Store\SessionStoreInterface;
use Atom\Shrink\Shrink;
use Atom\Support\CompositeRuntimeProbe;
use Atom\Support\DataRegistry;
use Atom\Support\RuntimeProbeInterface;
use Atom\Updater\UpdateManager;
use Atom\Uuid\UidFactory;
use Atom\Uuid\Uuid;
use Closure;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Exception;
use JsonSerializable;
use RuntimeException;
use SensitiveParameter;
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
        get {
            $scope = $this->scope();
            $resolver = $scope->userResolver;
            if ($resolver !== null) {
                $scope->userResolver = null;
                $resolver();
            }

            return $scope->user;
        }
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

    public ?LogEvent $logEvent {
        get {
            $scope = $this->scope();
            if ($scope->logEventResolver !== null) {
                $scope->logEvent = ($scope->logEventResolver)();
                $scope->logEventResolver = null;
            }

            return $scope->logEvent;
        }
        set {
            $scope = $this->scope();
            $scope->logEventResolver = null;
            $scope->logEvent = $value;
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

    /** @var (Closure(self): mixed)|null Given by `insteadOfRun()` */
    private static ?Closure $insteadOfRun = null;

    public FileSystem $filesystem;
    public Router $router;
    public ?Database $db = null;
    public T4LOG $log;
    public Config $config;
    public BrowserDetector $browserDetector;
    public ConnectionInformation $connectionInformation;
    public MemoryCacheManager $ramCache;
    private CacheWrapper $cacheAtom;
    public BotDetector $botDetector;
    public Dom $dom;
    public ?Account $account = null;

    /** Texts in the language of the visitor, in short `t()` (`config/translation.php`). */
    public ?Translator $translator = null;
    public ?Shrink $shrink = null;
    public ResourcesPath $resourcesPath;
    public FileSystem $fileSystem;
    public Head $head;
    public WebResourcesPath $webResourcesPath;
    public WebAppManifest $webManifest;
    public DateTime $datetime;
    public ?SafetyDataStructureVariable $safetyDataStructureVariable = null;

    /** Lists of values from the table `allowed_values`, in short `allowed('users.status_id')`. */
    public ?AllowedValues $allowedValues = null;
    public int $connectionIpId = 0;
    public ?ServerDataVariable $serverDataVariable = null;

    /** @var array<string, mixed> */
    public array $currentServerData = [];
    public Modul $modul;
    public RuntimeDetector $runtime;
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
    public AccessGuard $accessGuard;
    public LiveData $liveData;
    public Atpi $atpi;
    public UidFactory $uid;
    public ?RuntimeProbeInterface $probe = null;
    public private(set) int $bootDurationNs = 0;
    private ?UpdateManager $updaterInstance = null;

    public function __construct(string $rootDir, ?RuntimeDetector $runtimeOverride = null)
    {
        $bootStartNs = \hrtime(true);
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

        $appConfig = $this->config->get('app');
        $loggerConfig = $this->config->get('logger');
        $cacheConfig = $this->config->get('cache');
        $asyncCfgRaw = Config::isLoaded('async') ? $this->config->get('async') : [];
        $asyncCfg = \is_array($asyncCfgRaw) ? $asyncCfgRaw : [];
        $atpiCfgRaw = Config::isLoaded('atpi') ? $this->config->get('atpi') : [];
        $atpiCfg = \is_array($atpiCfgRaw) ? $atpiCfgRaw : [];

        $this->isMicroservice = self::resolveMicroserviceMode($appConfig);
        $this->isAtpi = self::resolveAtpiMode($appConfig);
        $this->isLiveData = self::resolveLiveDataMode($appConfig);
        $isPureDataRole = $this->isAtpi || $this->isLiveData || $this->isMicroservice;

        $dbConfig = $this->isMicroservice || self::resolveFlag($appConfig['noDB'] ?? false)
            ? []
            : $this->config->get('database');
        $this->isNoDb = $this->isMicroservice
            || self::resolveFlag($appConfig['noDB'] ?? false)
            || self::resolveFlag($dbConfig['noDB'] ?? false);

        $globalErrCfg = \is_array($loggerConfig['globalErrors'] ?? null) ? $loggerConfig['globalErrors'] : [];
        $traceCfg = \is_array($loggerConfig['traceEvents'] ?? null) ? $loggerConfig['traceEvents'] : [];
        $agentLogCfg = \is_array($loggerConfig['agentLog'] ?? null) ? $loggerConfig['agentLog'] : [];

        $this->log = new T4LOG([
            'driver' => (string) ($loggerConfig['driver']['driver'] ?? 'log'),
            'logRootDir' => (string) ($loggerConfig['driver']['path'] ?? (self::$ROOT_DIR . 'runtime/log/')),
            ...T4LOG::optionsFrom($loggerConfig),
            'captureGlobalErrors' => (bool) ($globalErrCfg['on'] ?? false),
            'captureFatalShutdown' => (bool) ($globalErrCfg['captureFatalShutdown'] ?? true),
            'traceEventsEnabled' => (bool) ($traceCfg['on'] ?? true),
            'maxTraceListeners' => (int) ($traceCfg['maxListeners'] ?? 32),
            'maxTraceFrames' => (int) ($traceCfg['maxFrames'] ?? 12),
            'maxTraceMessageBytes' => (int) ($traceCfg['maxMessageBytes'] ?? 2048),
            'projectRoot' => self::$ROOT_DIR,
            'agentLog' => $agentLogCfg,
            'databaseConfig' => \is_array($dbConfig) ? $dbConfig : [],
        ]);

        $kernel = WeakReference::create($this);
        $this->log->useRequestIds(static fn(): string => $kernel->get()?->scope()->requestId ?? '');

        self::$ROOT_URI = (string) ($appConfig['uri'] ?? '');
        self::$app = $this;

        // 1. Earliest-stage runtime, async, RAM cache, Request/Response, and RateLimiter initialization
        $this->runtime = $runtimeOverride ?? RuntimeDetector::detect($appConfig, $asyncCfg);
        $this->log->keepFilesOpen(\PHP_SAPI !== 'cli' || $this->runtime->isPersistentWorker());
        $this->async = Async::fromConfig($asyncCfg);

        $queueCfg = \is_array($asyncCfg['queue'] ?? null) ? $asyncCfg['queue'] : [];
        $this->asyncQueue = new AsyncEventQueue(
            async: $this->async,
            runtime: $this->runtime,
            logger: $this->log,
            maxPendingEvents: (int) ($queueCfg['maxPendingEvents'] ?? 2048),
            concurrency: (int) ($queueCfg['concurrency'] ?? 16),
            deferImmediateFallbackToShutdown: (bool) ($queueCfg['deferImmediateFallbackToShutdown'] ?? false),
        );
        $this->async->setQueue($this->asyncQueue);
        $this->registerShutdownLifecycle();

        $this->ramCache = MemoryCacheManager::fromConfig($cacheConfig);
        $this->accessGuard = AccessGuard::fromConfig($appConfig, $cacheConfig, $this->ramCache);
        $this->rateLimiter = RateLimiter::fromConfig($appConfig, $cacheConfig, $this->ramCache);

        $sessionConfig = Config::isLoaded('session') ? $this->config->get('session') : [];
        $this->csrf = CsrfGuard::fromConfig($appConfig, \is_array($sessionConfig) ? $sessionConfig : [], $atpiCfg);
        $this->bearer = BearerGuard::fromConfig($appConfig);
        Request::allowBearer($this->bearer->isAllowed());
        $this->browserProtection = BrowserProtection::fromConfig($appConfig);

        $trustedProxies = $appConfig['security']['trustedProxies'] ?? '';
        Request::setTrustedProxies(\is_array($trustedProxies) ? $trustedProxies : (string) $trustedProxies);
        $this->request = new Request();
        $this->response = $this->runtime->isSwooleMode() ? Response::createIsolated() : new Response();
        if ($this->isAtpi) {
            $this->response->lockFormat(
                (string) ($atpiCfg['defaultFormat'] ?? 'json'),
                (bool) ($atpiCfg['strictFormat'] ?? true),
            );
        } elseif ($this->isLiveData) {
            $this->response->lockFormat(ResponseFormat::EventStream, strict: true);
        }

        $this->router = new Router($this->request, $this->response);

        $uidCfg = Config::isLoaded('uid') ? $this->config->get('uid') : [];
        $this->uid = UidFactory::fromConfig(\is_array($uidCfg) ? $uidCfg : []);
        $this->liveData = LiveData::fromConfig($appConfig, $this->async, $this->ramCache);
        $this->atpi = new Atpi($this->router, $this->rateLimiter, $this->uid, $this->liveData, $atpiCfg);

        $canDeferPostResponse = $this->runtime->canReturnResponseAndContinue();

        $this->cacheAtom = $this->createCache($cacheConfig);

        $httpCfg = Config::isLoaded('http') ? $this->config->get('http') : [];
        $this->http = HttpClient::fromConfig(
            config: \is_array($httpCfg) ? $httpCfg : [],
            async: $this->async,
            cache: $this->cacheAtom,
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

        if (!$isPureDataRole && !empty($appConfig['browserDetector'])) {
            $this->browserDetector = new BrowserDetector();
        }

        if (!empty($appConfig['connectionInformation']['on'])) {
            $this->connectionInformation = new ConnectionInformation(
                cache: $this->cacheAtom,
                logger: $this->log,
                userAgent: $this->request->getUserAgent(),
                extends: (bool) ($appConfig['connectionInformation']['extension'] ?? false),
            );
        }

        if (!empty($appConfig['botDetection']['on'])) {
            $configuredIsBotFile = $appConfig['botDetection']['isBotFile'] ?? null;
            $this->botDetector = new BotDetector(
                logger: $this->log,
                userAgent: $this->request->getUserAgent(),
                extends: (bool) ($appConfig['botDetection']['extension'] ?? false),
                isBotFile: \is_string($configuredIsBotFile) && $configuredIsBotFile !== ''
                    ? $configuredIsBotFile
                    : BotDetector::DEFAULT_IS_BOT_FILE,
            );
        }

        $this->modul = new Modul($this->config->get('modul'), $this->filesystem, $this->log);

        $serverAddr = (string) ($this->request->getServerParams()['SERVER_ADDR'] ?? '127.0.0.1');

        if ($this->isDatabaseEnabled()) {
            $dbClass = Database::resolveWrapperClass(\is_array($dbConfig) ? $dbConfig : []);
            $this->db = new $dbClass($this->datetime, [
                ...$dbConfig['driver'],
                'uri' => self::$ROOT_URI,
                'server_addr' => $serverAddr,
            ]);
            $this->accessGuard->setDatabase($this->db);

            if (self::shouldAutoMigrate($appConfig, $dbConfig)) {
                $this->runAutomaticSqlMigrations($appConfig, $dbConfig, $serverAddr);
            }

            $serversConfig = \is_array($appConfig['servers'] ?? null) ? $appConfig['servers'] : [];
            $serverDataVar = new ServerDataVariable(
                $this->db,
                $this->cacheAtom,
                $this->datetime,
                localAddress: self::resolveFlag($serversConfig['table'] ?? true) ? null : $serverAddr,
                localServerId: (int) ($serversConfig['id'] ?? 1),
            );
            $this->serverDataVariable = $serverDataVar;
            $this->currentServerData = $this->findCurrentServer($serverDataVar, $serverAddr, $serversConfig);

            if ($canDeferPostResponse) {
                $this->afterResponse(
                    static fn(): mixed => $serverDataVar->touchLastActiveAt($serverAddr),
                    name: 'kernel.touch_server_active_at',
                );
            } else {
                $serverDataVar->touchLastActiveAt($serverAddr);
            }

            $allowedConfig = \is_array($dbConfig['allowedValues'] ?? null) ? $dbConfig['allowedValues'] : [];
            $this->safetyDataStructureVariable = new SafetyDataStructureVariable(
                $this->db,
                $this->cacheAtom,
                (int) ($allowedConfig['cacheSeconds'] ?? 60),
            );
            $this->allowedValues = AllowedValues::forApplication($this, $this->safetyDataStructureVariable, $allowedConfig);

            $needsSyncConnectionId = !empty($appConfig['actionEventSaving']['on']);

            if (!empty($appConfig['connectionSaving']['on'])) {
                ConnectionSaving::changeDatabase($this->db);
                ConnectionSaving::changeDateTime($this->datetime);
                ConnectionSaving::changeServerId((int) $this->currentServerData['id']);

                $browserArr = isset($this->browserDetector) ? $this->browserDetector->toArray() : [];
                $connArr = isset($this->connectionInformation) ? $this->connectionInformation->toArray() : [];
                $botArr = isset($this->botDetector) ? $this->botDetector->toArray() : [];

                if ($canDeferPostResponse && !$needsSyncConnectionId) {
                    $this->afterResponse(
                        static fn(): int => ConnectionSaving::add($browserArr, $connArr, $botArr),
                        name: 'kernel.connection_saving',
                    );
                } else {
                    $this->connectionIpId = ConnectionSaving::add($browserArr, $connArr, $botArr);
                }
            }

            $this->session = new Session(config: $this->config->get('session'));

            if ($needsSyncConnectionId) {
                if ($this->connectionIpId <= 0) {
                    $this->log->critical('connectionSaving must be enabled when actionEventSaving is active.');
                    throw new RuntimeException('connectionSaving must be on');
                }

                $sessionUser = $this->session->peek('user');
                $this->logEvent = new LogEvent(
                    database: $this->db,
                    log: $this->log,
                    datetime: $this->datetime,
                    cache: $this->safetyDataStructureVariable,
                    account: empty($sessionUser),
                    idUser: $sessionUser ? (int) $sessionUser : 1,
                    connectionIpId: $this->connectionIpId,
                    serverId: (int) $this->currentServerData['id'],
                );
            }
        } else {
            $this->db = null;
            $microserviceCfg = \is_array($appConfig['stateless']['microservice'] ?? null)
                ? $appConfig['stateless']['microservice']
                : [];

            $resolvedMode = match (true) {
                $this->isMicroservice => 'microservice',
                $this->isAtpi => 'atpi',
                $this->isLiveData => 'livedata',
                default => 'noDB',
            };

            $this->currentServerData = [
                'id' => 0,
                'ip' => $serverAddr,
                'hostname' => (string) (\gethostname() ?: 'localhost'),
                'serviceName' => (string) ($microserviceCfg['serviceName'] ?? ($appConfig['name'] ?? 'Atom')),
                'instanceId' => (string) ($microserviceCfg['instanceId'] ?? 'stateless'),
                'mode' => $resolvedMode,
            ];

            if (!empty($appConfig['connectionSaving']['on'])) {
                ConnectionSaving::changeDatabase(null);
                $logRef = $this->log;
                $dtRef = $this->datetime;
                $browserArr = isset($this->browserDetector) ? $this->browserDetector->toArray() : [];
                $connArr = isset($this->connectionInformation) ? $this->connectionInformation->toArray() : [];
                $botArr = isset($this->botDetector) ? $this->botDetector->toArray() : [];

                if ($canDeferPostResponse) {
                    $this->afterResponse(
                        static function () use ($logRef, $browserArr, $connArr, $botArr, $dtRef): void {
                            ConnectionSaving::logOnly($logRef, $browserArr, $connArr, $botArr, $dtRef);
                        },
                        name: 'kernel.stateless_connection_log',
                    );
                } else {
                    ConnectionSaving::logOnly($logRef, $browserArr, $connArr, $botArr, $dtRef);
                }
            }

            $this->session = new Session(config: $this->config->get('session'));

            if (!empty($appConfig['actionEventSaving']['on'])) {
                $sessionUser = $this->session->peek('user');
                $this->logEvent = new LogEvent(
                    database: null,
                    log: $this->log,
                    datetime: $this->datetime,
                    cache: null,
                    account: empty($sessionUser),
                    idUser: $sessionUser ? (int) $sessionUser : 0,
                    connectionIpId: 0,
                    serverId: 0,
                    noDb: true,
                );
            }
        }

        $shrinkConfig = \is_array($appConfig['shrink'] ?? null) ? $appConfig['shrink'] : [];
        $this->resourcesPath = new ResourcesPath(self::$ROOT_DIR, $shrinkConfig);
        $this->webResourcesPath = new WebResourcesPath($appConfig['uri'], $shrinkConfig);

        $skipInitialUiBuild = $this->isAtpi
            || $this->isLiveData
            || (
                !$this->runtime->isSwooleMode()
                && (
                    $this->request->wantsEventStream()
                    || $this->atpi->shouldSkipUiOnBoot($this->request)
                )
            );

        // Skip HTML DOM, CSS/JS minification, WebManifest, JSON-LD Scheme, and HTML <head> generation in ATPI & LiveData modes!
        if (!$skipInitialUiBuild) {
            if (!empty($appConfig['dom']['on'])) {
                $this->dom = new Dom();
            }

            $resPaths = $this->resourcesPath->all();
            $webResPaths = $this->webResourcesPath->all();

            $autoMinify = self::resolveFlag($shrinkConfig['autoMinify'] ?? false);
            if (!empty($shrinkConfig['on']) || $autoMinify) {
                $shrinkOptions = [
                    ...$resPaths,
                    ...$shrinkConfig,
                ];

                $this->shrink = new Shrink($this->log, $shrinkOptions);

                if ($autoMinify) {
                    $this->shrink->autoScanCssDir($resPaths['resourcesCssDirPath']);
                    $this->shrink->autoScanJsDir($resPaths['resourcesJsDirPath']);
                    $this->shrink->save();
                }
            }

            if (!empty($appConfig['webManifest']['on'])) {
                $manifest = new WebAppManifest([
                    'name' => $appConfig['name'],
                    'short_name' => $appConfig['name'],
                    'start_url' => $appConfig['uri'],
                    'theme_color' => $appConfig['webManifest']['colorTheme'],
                    'background_color' => $appConfig['webManifest']['backgroundColor'],
                    'description' => $appConfig['head']['description'],
                    'lang' => $appConfig['locale'],
                ]);
                $this->webManifest = $manifest;

                if (!$this->isMicroservice && !empty($appConfig['webManifest']['autoSave']) && !\file_exists($resPaths['webManifest'])) {
                    $manifestPath = $resPaths['webManifest'];
                    if ($canDeferPostResponse) {
                        $this->afterResponse(
                            static function () use ($manifest, $manifestPath): void {
                                $manifest->saveToFile($manifestPath);
                            },
                            name: 'kernel.save_web_manifest',
                        );
                    } else {
                        $manifest->saveToFile($manifestPath);
                    }
                }
            }

            if (!empty($appConfig['scheme']['on'])) {
                $this->scheme = SchemeGenerate::autoGenerate(
                    $appConfig['scheme'],
                    (object) [
                        'title' => $appConfig['name'],
                        'uri' => $appConfig['uri'],
                        'lang' => $appConfig['locale'],
                        'image' => $webResPaths['resources'],
                    ],
                );
            }

            if (!empty($appConfig['head']['on'])) {
                $this->head = new Head();
                if (!empty($appConfig['head']['autoGenerate'])) {
                    $this->headTag = HeadGenerate::autoGenerate(
                        $this->head,
                        $appConfig['head'],
                        (object) [
                            'title' => $appConfig['name'],
                            'description' => $appConfig['head']['description'],
                            'uri' => $appConfig['uri'],
                            'canonical' => $this->request->getUrl(),
                            'image' => $webResPaths['resources'],
                            'manifest' => $webResPaths['webManifest'],
                            'script' => [
                                'scheme' => $this->scheme,
                            ],
                        ],
                    );
                }
            }

            if ($this->scheme !== '' && !empty($appConfig['scheme']['automaticallyFreeMemory'])) {
                $this->scheme = '';
            }
        }

        $permissionCfg = Config::isLoaded('permission') ? $this->config->get('permission') : [];
        $this->permissions = Permissions::forApplication($this, \is_array($permissionCfg) ? $permissionCfg : []);

        $this->data = new DataRegistry();
        $this->quick = Quick::fromConfig();
        $this->runner = new Runner();
        $this->view = new View(quick: $this->quick, runner: $this->runner);
        $this->modul->boot($this);

        $updaterCfgRaw = Config::isLoaded('updater') ? $this->config->get('updater') : [];
        if (\is_array($updaterCfgRaw) && \is_array($updaterCfgRaw['endpoint'] ?? null) && !empty($updaterCfgRaw['endpoint']['on'])) {
            $this->updater()->registerRoutes($this);
        }

        $this->bootDurationNs = \hrtime(true) - $bootStartNs;
    }

    /**
     * Returns the stateless System Updater & Backup manager (`Atom\Updater\UpdateManager`) bound to this kernel.
     */
    public function updater(): UpdateManager
    {
        if ($this->updaterInstance === null) {
            $updaterCfgRaw = Config::isLoaded('updater') ? $this->config->get('updater') : [];
            $updaterCfg = \is_array($updaterCfgRaw) ? $updaterCfgRaw : [];
            $prefix = $this->db !== null ? $this->db->tablePrefix : '';

            $this->updaterInstance = new UpdateManager(
                projectRoot: self::$ROOT_DIR,
                config: $updaterCfg,
                pdo: $this->db?->pdo,
                tablePrefix: $prefix,
                noDbMode: $this->isNoDb,
            );
        }

        return $this->updaterInstance;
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
        if (!isset($this->cacheAtom)) {
            $this->cacheAtom = new CacheWrapper(logger: $this->log ?? null);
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
     * @param array<string, mixed>|null $options
     */
    public function createOpenSwooleServer(?array $options = null): OpenSwooleServer
    {
        if ($options !== null) {
            return new OpenSwooleServer($this, $options);
        }

        $appCfg = $this->config->get('app');
        return OpenSwooleServer::fromConfig($this, \is_array($appCfg) ? $appCfg : null);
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
        $sessionConfig = isset($this->config) && Config::isLoaded('session') ? $this->config->get('session') : [];
        $session = $response->emitsNativeHeaders() && \PHP_SAPI !== 'cli'
            ? new Session($sessionConfig)
            : Session::forRequest($sessionConfig, $this->sessionStore ??= $this->createSessionStore($sessionConfig), $request, $response);

        $scope = $boot->forVisitor($request, $response, $session);
        $resolver = $this->userResolver;
        if ($resolver !== null) {
            $scope->userResolver = function () use ($resolver): void {
                $resolver($this);
            };
        }

        $bootLogEvent = $boot->logEvent;
        if ($bootLogEvent !== null) {
            $scope->logEventResolver = static fn(): LogEvent => $bootLogEvent->forUser($session->get('user'));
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
        $namespace = ($cacheConfig['prefix'] ?? 'atom_') . 'atom';
        $driver = \is_array($cacheConfig['driver'] ?? null) ? $cacheConfig['driver'] : [];
        $path = $driver['path'] ?? (self::$ROOT_DIR . 'runtime/cache');
        $cache = new CacheWrapper(logger: $this->log);
        $cache->initFilesystemAdapter($namespace, 1000, $path);

        if (($driver['driver'] ?? '') !== 'redis' || $cache->has(self::REDIS_DOWN_KEY)) {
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
     * @param array<string, mixed> $driver Entry `choices.redis` of `config/cache.php`
     */
    private static function redisDsn(#[SensitiveParameter] array $driver): string
    {
        $user = (string) ($driver['username'] ?? '');
        $password = (string) ($driver['password'] ?? '');
        $login = $password === '' ? '' : \rawurlencode($user) . ($user !== '' ? ':' : '') . \rawurlencode($password) . '@';
        $host = (string) ($driver['host'] ?? '127.0.0.1');
        $host = \str_contains($host, ':') && !\str_starts_with($host, '[') ? "[{$host}]" : $host;

        return \sprintf('redis://%s%s:%d/%d?', $login, $host, (int) ($driver['port'] ?? 6379), (int) ($driver['database'] ?? 0))
            . \http_build_query(['timeout' => (float) ($driver['timeout'] ?? 1.5), 'read_timeout' => (float) ($driver['readTimeout'] ?? 1.5)]);
    }

    /**
     * @param array<string, mixed> $sessionConfig
     */
    private function createSessionStore(array $sessionConfig): SessionStoreInterface
    {
        $driver = \is_array($sessionConfig['driver'] ?? null) ? $sessionConfig['driver'] : [];
        if (($driver['driver'] ?? '') === 'redis') {
            $redis = new RespRedisAdapter($driver);
            if ($redis->isAvailable()) {
                return new RedisSessionStore($redis);
            }

            $this->log->warning('Redis is not available, so sessions of this worker are stored in files.');
        }

        $path = (string) ($driver['path'] ?? 'runtime/sessions');
        $isAbsolute = \preg_match('#^(?:[a-zA-Z]:)?[/\\\\]#', $path) === 1;

        return new FileSessionStore($isAbsolute ? $path : self::$ROOT_DIR . $path);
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
            if (isset($this->log)) {
                $this->log->captureThrowable($e, 'session_store');
            }
        }

        if (!$saved && isset($this->log)) {
            $this->log->error('The session of the visitor was not stored.');
        }
    }

    /**
     * Stateless request handler supporting Website HTML, ATPI JSON/NDJSON/Problem+JSON, and LiveData SSE (`EventSource`).
     */
    public function handle(?Request $request = null, ?Response $response = null): string
    {
        if ($request !== null && isset($this->runtime) && $this->runtime->isPersistentWorker()) {
            $this->openVisitorScope(
                $request,
                $response ?? ($this->runtime->isSwooleMode() ? Response::createIsolated() : new Response()),
            );
        } else {
            if ($request !== null) {
                $this->request = $request;
                $this->locale = null;
                $this->permissionLimit = null;
            }
            if ($response !== null) {
                $this->response = $response;
            }
        }

        $scope = $this->scope();
        $scope->requestId = $this->request->getCorrelationId('X-Correlation-ID')
            ?? $this->request->getCorrelationId('X-Request-ID')
            ?? ($scope === $this->bootScope && isset($this->log) ? $this->log->getRequestId() : Uuid::v7()->toString());

        $requestStartedNs = \hrtime(true);
        if (isset($this->browserProtection)) {
            $this->browserProtection->addHeaders($this->request, $this->response);
        }

        $routeAtpiMeta = isset($this->router) ? $this->router->matchAtpiMeta($this->request) : null;
        $routeFormatOverride = $routeAtpiMeta['format'] ?? null;
        $isRouteAtpi = $routeAtpiMeta !== null && $routeAtpiMeta['atpi'];

        $enforceAtpi = isset($this->atpi) && (
            ($isRouteAtpi && $this->atpi->isEnabled())
            || $this->atpi->shouldEnforceForRequest($this->request, $this->isAtpi)
        );
        $isSseRequest = $this->isLiveData || ($routeFormatOverride === null && $this->request->wantsEventStream());

        if ($isSseRequest) {
            $this->response->lockFormat(ResponseFormat::EventStream, strict: true);
        } elseif ($enforceAtpi && isset($this->atpi)) {
            $this->response->lockFormat(
                $this->atpi->resolveFormat($routeFormatOverride),
                $this->atpi->isStrictFormat(),
            );
        }

        $probe = $this->probe;
        $rootSpanId = '';
        $caughtException = null;
        $finalOutput = '';

        if ($probe !== null) {
            $probe->onRequestStart($this->request, $this->response);
            $probe->recordTraversedFile(__FILE__, 'kernel', __LINE__);
            $rootSpanId = $probe->startSpan('kernel.handle', 'core', __FILE__, __LINE__, [
                'method' => $this->request->getMethod(),
                'url' => $this->request->getUrl(),
            ]);
        }

        try {
            // Earliest-stage kernel gates: block banned IPs/CIDRs/Fingerprints/Countries (`403`)
            // and rate-limited IPs/tokens (`429`) / oversized payloads (`413`) before any DB/Session/Controller work!
            if (isset($this->accessGuard)) {
                $this->accessGuard->enforceRequest($this->request, $this->response);
            }
            if (isset($this->rateLimiter)) {
                $this->rateLimiter->enforceRequest($this->request, $this->response, 'global');
            }
            if (isset($this->bearer)) {
                $this->bearer->enforce($this->request);
            }
            if (isset($this->csrf)) {
                $atpi = $enforceAtpi && isset($this->atpi) ? $this->atpi : null;
                $this->csrf->enforce($this->request, $this->session, $atpi?->corsOrigin() ?? '', $atpi?->corsAllowsCredentials() ?? false);
            }

            $this->triggerEvent(self::EVENT_BEFORE_REQUEST);

            $httpsAddress = $enforceAtpi || $isSseRequest ? null : $this->findHttpsRedirect();
            if ($httpsAddress !== null) {
                $this->browserProtection->redirect($this->response, $httpsAddress);
            } elseif ($enforceAtpi && isset($this->atpi)) {
                $this->headTag = '';
                $this->scheme = '';
                $this->response->markAtpiManaged(true);

                $preflight = $this->atpi->prepareRequest(
                    request: $this->request,
                    response: $this->response,
                    enforceRateLimit: true,
                    formatOverride: $routeFormatOverride,
                    requestId: $scope->requestId,
                );
                if ($preflight !== null) {
                    $finalOutput = $preflight;
                } else {
                    $rawResult = $this->router->resolve($this->request, $this->response);
                    $durationMs = \round((\hrtime(true) - $requestStartedNs) / 1_000_000, 3);
                    $finalOutput = $this->atpi->normalizeReturnValue($rawResult, $this->request, $this->response, $durationMs);
                }
            } else {
                $output = $this->router->resolve($this->request, $this->response);
                if (\is_string($output)) {
                    $finalOutput = $output;
                } elseif (\is_array($output) || $output instanceof JsonSerializable) {
                    $finalOutput = $this->response->json($output, $this->response->getStatusCode());
                } else {
                    $finalOutput = (string) ($output ?? '');
                }

                $this->response->assertPayloadConformsToFormat($finalOutput);
            }
        } catch (HttpResponseException $e) {
            $this->response->statusCode($e->status);
            foreach ($e->headers as $name => $value) {
                $this->response->setHeader($name, $value);
            }
            $finalOutput = $e->content;
        } catch (Throwable $e) {
            $caughtException = $e;
            $code = (int) $e->getCode();
            $resolvedStatus = ($code >= 400 && $code <= 599) ? $code : 500;
            $this->response->statusCode($resolvedStatus, $e::class . ': ' . $e->getMessage());

            if ($e instanceof TooManyRequestsException) {
                $this->response->setHeader('Retry-After', (string) $e->retryAfterSeconds());
            } elseif ($e instanceof MethodNotAllowedException) {
                $this->response->setHeader('Allow', \implode(', ', $e->allowedMethods));
            }

            if (isset($this->log)) {
                $this->log->captureThrowable($e, 'http_kernel', [
                    'status' => $resolvedStatus,
                    'method' => $this->request->getMethod(),
                    'url' => $this->request->getUrl(),
                ], self::refusalPriority($e, $resolvedStatus));
            }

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

            $appCfg = isset($this->config) ? $this->config->get('app') : [];
            $isDebug = \is_array($appCfg) && !empty($appCfg['debug']);
            $durationMs = \round((\hrtime(true) - $requestStartedNs) / 1_000_000, 3);

            $enforcedFmt = $this->response->getEnforcedFormat();
            $isAtpiPrefixNotFound = ($e instanceof NotFoundException || $e instanceof MethodNotAllowedException)
                && isset($this->atpi)
                && $this->atpi->isEnabled()
                && $this->atpi->prefix() !== ''
                && $this->request->isAtpiRequest($this->atpi->prefix());

            if ($isSseRequest || $enforcedFmt === ResponseFormat::EventStream) {
                $this->response->unlockFormat();
                $this->response->lockFormat(ResponseFormat::EventStream, strict: true);
                $this->response->prepareEventStreamHeaders();
                $finalOutput = SseEvent::error(
                    message: ($isDebug || $resolvedStatus < 500) ? $e->getMessage() : 'Internal stream error.',
                    code: $e instanceof ResponseFormatViolationException ? 'format_violation' : 'stream_error',
                    extra: ['status' => $resolvedStatus],
                )->toFrame();
            } elseif (
                isset($this->atpi)
                && (
                    $enforceAtpi
                    || $isAtpiPrefixNotFound
                    || $this->request->wantsJson()
                    || $enforcedFmt->isDataFormat()
                    || $e instanceof ResponseFormatViolationException
                )
            ) {
                $finalOutput = $this->atpi->renderThrowable(
                    throwable: $e,
                    request: $this->request,
                    response: $this->response,
                    debug: $isDebug,
                    durationMs: $durationMs,
                    format: $enforcedFmt->isDataFormat() ? null : $routeFormatOverride,
                );
            } else {
                $debugger = isset($this->modul) ? $this->modul->get('ErrorDebugger') : null;
                if ($isDebug && $debugger instanceof ErrorDebugger) {
                    $finalOutput = $debugger->renderThrowable($e, $this->request);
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
            if (isset($this->asyncQueue)) {
                $this->asyncQueue->flushBeforeResponse();
            }
            $this->triggerEvent(self::EVENT_AFTER_REQUEST);
            $this->saveSession();

            if ($probe !== null) {
                if ($rootSpanId !== '') {
                    $probe->endSpan($rootSpanId, ['status' => $this->response->getStatusCode()], $caughtException);
                }

                $reqSnapshot = $this->request;
                $resSnapshot = $this->response;
                $outSnapshot = $finalOutput;
                $errSnapshot = $caughtException;

                if (isset($this->runtime) && $this->runtime->canReturnResponseAndContinue()) {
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

        return $this->request->isHead() ? '' : $finalOutput;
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
        $address = isset($this->browserProtection) ? $this->browserProtection->httpsAddress($this->request) : null;
        if ($address === null || !$this->browserProtection->isHttpsHiddenByProxy($this->request)) {
            return $address;
        }

        if (isset($this->log)) {
            $this->log->warning('The visitor uses HTTPS, but the application sees HTTP. Add the address of the proxy to APP_TRUSTED_PROXIES.');
        }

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

        $appCfg = $this->config->get('app');
        $autoServe = \is_array($appCfg['stateless'] ?? null) && !empty($appCfg['stateless']['autoStartServerInCli']);

        if ($autoServe && \PHP_SAPI === 'cli' && $this->runtime->isSwooleMode()) {
            $this->serve();
            return;
        }

        $body = $this->handle();

        if ($this->response->hasStream()) {
            $stream = $this->response->consumeStream();
            if ($stream !== null && !$this->request->isHead()) {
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
     * @param array<string, mixed> $appConfig
     */
    public static function resolveMicroserviceMode(array $appConfig): bool
    {
        if (\strtolower((string) ($appConfig['atomRole'] ?? '')) === 'microservice') {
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
        return \strtolower(\trim((string) ($appConfig['atomRole'] ?? ''))) === 'atpi';
    }

    /**
     * @param array<string, mixed> $appConfig
     */
    public static function resolveLiveDataMode(array $appConfig): bool
    {
        return \strtolower(\trim((string) ($appConfig['atomRole'] ?? ''))) === 'livedata';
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

    /**
     * Finds the data of the server that runs this code. A server missing in the table stops the application, unless
     * it belongs to a cluster or servers may add themselves; then it is added.
     *
     * @param array<string, mixed> $serversConfig Section `servers` of `config/app.php`
     * @return array<string, mixed>
     */
    private function findCurrentServer(ServerDataVariable $servers, string $address, array $serversConfig): array
    {
        try {
            $server = $servers->get($address);
            if ($server !== []) {
                return $server;
            }

            $owner = $this->serverOwner($serversConfig);
            $server = $owner === null ? [] : $servers->register($address, $owner);
        } catch (TableNotFoundException $e) {
            $message = 'The database has no tables of Atom yet. Create them with: php atom.php migrate';
            $this->log->critical($message);
            throw new RuntimeException($message, 0, $e);
        } catch (Throwable $e) {
            $this->log->critical('The data of the server ' . $address . ' cannot be read or saved: ' . $e->getMessage());
            throw $e;
        }

        if ($server === []) {
            $this->log->critical(
                'The server ' . $address . ' is not in the table `servers`, so the application stops. Add it to the table, set '
                . 'APP_SERVERS_AUTO_REGISTER=true to let servers add themselves, or APP_SERVERS_TABLE=false to work without this table.',
                ['ip' => $address, 'hostname' => (string) \gethostname()],
            );
            throw new RuntimeException('No data about the server.');
        }

        $this->log->notice('The server ' . $address . ' was missing in the table `servers` and has been added.', ['id' => $server['id'] ?? null]);

        return $server;
    }

    /**
     * @param array<string, mixed> $serversConfig Section `servers` of `config/app.php`
     * @return string|null Null when a new server must not add itself
     */
    private function serverOwner(array $serversConfig): ?string
    {
        $cluster = Config::isLoaded('cluster') ? $this->config->get('cluster') : null;
        if (\is_array($cluster) && self::resolveFlag($cluster['on'] ?? false)) {
            AtomCluster::assertKeysConfigured($cluster);

            return ($cluster['clusterId'] ?? '') . '|' . ($cluster['node']['id'] ?? '');
        }

        return self::resolveFlag($serversConfig['autoRegister'] ?? false) ? (string) \gethostname() : null;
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

        $status = \ob_get_status();
        if (\is_array($status) && isset($status['flags']) && (((int) $status['flags']) & \PHP_OUTPUT_HANDLER_FLUSHABLE)) {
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

        $migrations = $this->db->getMigrations();
        $appliedCore = $runCore ? $migrations->applyCoreMigrations() : [];

        $appliedModules = [];
        if ($runModules) {
            $prefix = $this->db->getTablePrefix();
            $runner = $this->modul->migrations($this->db->pdo, $prefix, self::$ROOT_URI, $serverAddr);
            foreach (\array_keys($this->modul->getLoadedModules()) as $moduleName) {
                $appliedModules = [...$appliedModules, ...$runner->migrateUp($moduleName)];
            }
        }

        $appliedApp = $runApp ? $migrations->applyAppMigrations() : [];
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
}
