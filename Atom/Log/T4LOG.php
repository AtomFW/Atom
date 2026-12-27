<?php

declare(strict_types=1);

namespace Atom\Log;

use Atom\Log\Contract\LogTraceObserverInterface;
use Atom\Uuid\Uuid;
use Closure;
use ErrorException;
use Override;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Stringable;
use Throwable;
use WeakMap;
use WeakReference;

/**
 * PSR-3 logger writing structured application & developer logs into `runtime/log`
 * with lazy placeholder interpolation, automatic secret redaction, global PHP/Throwable/Shutdown
 * error capturing, and zero-RAM-leak (`O(1)` memory) trace event streaming for external tools.
 */
class T4LOG implements LoggerInterface
{
    // Own levels of Atom, the same on every system: the more serious the entry, the higher the number. The `\LOG_*`
    // constants of PHP have another order and on Windows share values, so they are used only for the system log.
    // Never pass `\LOG_*` or `\E_*` to a method of this class.
    public const int PRIORITY_DEV = 0;
    public const int PRIORITY_DEBUG = 1;
    public const int PRIORITY_INFO = 2;
    public const int PRIORITY_NOTICE = 3;
    public const int PRIORITY_WARNING = 4;
    public const int PRIORITY_ERR = 5;
    public const int PRIORITY_CRIT = 6;
    public const int PRIORITY_ALERT = 7;
    public const int PRIORITY_EMERG = 8;
    public const int PRIORITY_NORMAL = self::PRIORITY_NOTICE;
    public const int PRIORITY_DEFAULT = self::PRIORITY_NORMAL;

    /** @var array<int, string> Names of the levels in log files, from the least to the most serious. */
    public const array LEVEL_NAMES = [
        self::PRIORITY_DEV => 'DEV',
        self::PRIORITY_DEBUG => 'DEBUG',
        self::PRIORITY_INFO => 'INFO',
        self::PRIORITY_NOTICE => 'NOTICE',
        self::PRIORITY_WARNING => 'WARNING',
        self::PRIORITY_ERR => 'ERR',
        self::PRIORITY_CRIT => 'CRIT',
        self::PRIORITY_ALERT => 'ALERT',
        self::PRIORITY_EMERG => 'EMERG',
    ];

    /** @var array<string, int> Longer names of PSR-3 and other libraries; names from `LEVEL_NAMES` work too. */
    private const array LEVEL_WORDS = [
        'EMERGENCY' => self::PRIORITY_EMERG,
        'CRITICAL' => self::PRIORITY_CRIT,
        'ERROR' => self::PRIORITY_ERR,
        'WARN' => self::PRIORITY_WARNING,
    ];

    public const string EVENT_GLOBAL_ERROR = 't4log.global_error';
    public const string EVENT_LOG_TRACE = 't4log.log_trace';

    private const int FATAL_ERROR_MASK = \E_ERROR
        | \E_PARSE
        | \E_CORE_ERROR
        | \E_COMPILE_ERROR;

    private const array UNKNOWN_PLACE = ['function' => 'main', 'line' => 'null', 'file' => 'null', 'class' => 'null'];

    private const array SENSITIVE_TOKENS = [
        'password',
        'passwd',
        'secret',
        'token',
        'api_key',
        'apikey',
        'auth',
        'cookie',
        'private_key',
    ];

    private string $datetime = \DATE_ATOM;
    private string $datetimeFile = 'd_m_Y';
    private int $priority = self::PRIORITY_DEFAULT;

    /** Entries below this level are not written; null writes everything. */
    private ?int $minimumLevel = null;

    /** Size in bytes after which a log is continued in a new file, 0 means no limit. */
    private int $maxFileSizeBytes = 0;

    /** Number of log files kept in one folder, 0 keeps all of them. */
    private int $maxFiles = 0;

    /** Whether files stay open between entries; much faster, meant for the running application. */
    private bool $keepFilesOpen = false;

    private bool $stdoutJson = false;
    private ?RepeatedEntries $repeatedEntries = null;

    /** @var resource|null */
    private $stdout = null;

    /** @var array<string, LogFile> Open log files by their path. */
    private array $files = [];

    private string $requestId = '';

    /** UUID of this server, empty when the log works without the kernel. */
    private string $serverId = '';

    /** @var (Closure(): string)|null */
    private ?Closure $requestIdSource = null;

    public static string $LOG_ROOT_DIR = __DIR__ . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'log' . \DIRECTORY_SEPARATOR;
    public static string $LOG_ROOT_DEV_DIR = 'dev' . \DIRECTORY_SEPARATOR;

    protected string $after = '';
    protected string $before = '';
    protected string $message = 'APP:LOG >>';
    private bool $logsLifecycle = false;

    protected string $separator = '-';
    protected string $logScheme =
        '{{datetime}} {{separator}} [{{prefix}}] {{before}} {{message}} {{after}} {{separator}} {{file}}::{{line}}'
        . ' |{{ip}}| {{separator}} {{request_id}} {{separator}} {{php_version}} {{separator}} {{system_user}}/{{os}}/{{os_family}}';
    protected string $logFileScheme = '{{date_file}}_{{php_version}}.log';
    protected string $logFileDevScheme = '{{date_file}}_{{php_version}}.t4log';
    protected string $startScheme =
        '{{datetime}} {{separator}} [{{prefix}}][START:APP] {{before}} {{message}} {{after}} {{separator}} {{request_id}} {{separator}} '
        . '{{php_version}}::{{php_version_id}} {{separator}} {{system_user}}/{{os}}/{{os_family}} {{separator}} '
        . '{{php_config_file_path}} {{pear_install_dir}}';
    protected string $stopScheme =
        '{{datetime}} {{separator}} [{{prefix}}][STOP:APP] {{before}} {{message}} {{after}} {{separator}} {{request_id}} {{separator}} '
        . '{{php_version}}::{{php_version_id}} {{separator}} {{system_user}}/{{os}}/{{os_family}} {{separator}} '
        . '{{php_config_file_path}} {{pear_install_dir}}';

    /** @var list<array<string, mixed>> */
    private array $params = [];
    private string $nameLogFile;
    private string $nameLogFileT4LOG;
    private bool|string $systemLog = false;
    private bool $systemLogOpened = false;
    private string $driverMode = 'log';

    private string $currentLogPath;
    private string $currentDevLogPath;
    private string $currentAgentLogPath = '';
    private string $nameLogFileAgent = '';
    private bool $agentLogEnabled = false;
    private string $agentLogSubDir = 'agent';
    private string $agentLogFormat = 'jsonl';
    private bool $agentIncludeLifecycle = false;
    private ?LogAnonymizer $agentAnonymizer = null;

    private bool $traceEventsEnabled = true;
    private int $maxTraceListeners = 32;
    private int $maxTraceFrames = 12;
    private int $maxTraceMessageBytes = 2048;

    /**
     * Bounded named global-error callbacks (`listenerId => static Closure`).
     * Overwriting by key prevents duplicate registration leaks in long-running workers.
     *
     * @var array<string, Closure(GlobalErrorEvent): void>
     */
    private array $errorListeners = [];

    /**
     * Bounded named log-trace callbacks (`listenerId => static Closure`).
     *
     * @var array<string, Closure(LogTraceEvent): void>
     */
    private array $traceListeners = [];

    /**
     * Zero-leak WeakMap for object-owned observers (automatically freed by GC when owner dies).
     *
     * @var WeakMap<object, LogTraceObserverInterface|Closure>
     */
    private WeakMap $weakObservers;

    private bool $dispatchingTrace = false;
    private bool $errorHandlerInstalled = false;
    private bool $exceptionHandlerInstalled = false;
    private ?string $lastCapturedFatalHash = null;

    private static bool $shutdownDispatcherInstalled = false;

    /** @var WeakReference<self>|null */
    private static ?WeakReference $activeFatalLoggerRef = null;

    /**
     * @param array<string, mixed> $params
     */
    public function __construct(#[SensitiveParameter] array $params = [])
    {
        $this->weakObservers = new WeakMap();

        if (\array_key_exists('driver', $params) && \is_string($params['driver'])) {
            $this->driverMode = \strtolower(\trim($params['driver']));
        }

        if (\array_key_exists('traceEventsEnabled', $params)) {
            $this->traceEventsEnabled = (bool) $params['traceEventsEnabled'];
        }

        if (\array_key_exists('maxTraceListeners', $params)) {
            $this->maxTraceListeners = \clamp((int) $params['maxTraceListeners'], 1, 256);
        }

        if (\array_key_exists('maxTraceFrames', $params)) {
            $this->maxTraceFrames = \clamp((int) $params['maxTraceFrames'], 1, 64);
        }

        if (\array_key_exists('maxTraceMessageBytes', $params)) {
            $this->maxTraceMessageBytes = \clamp((int) $params['maxTraceMessageBytes'], 128, 16_384);
        }

        if (\array_key_exists('systemLog', $params)) {
            $this->systemLog = \is_string($params['systemLog']) ? $params['systemLog'] : (bool) $params['systemLog'];
            if ($this->systemLog !== false) {
                $this->systemLogOpened = \openlog($this->message, \LOG_ODELAY | \LOG_CONS | \LOG_PID, \LOG_USER);
            }
        }

        if (\array_key_exists('priority', $params)) {
            $this->priority = self::levelFrom($params['priority']) ?? self::PRIORITY_DEFAULT;
        }

        if (\array_key_exists('logRootDir', $params) && \is_string($params['logRootDir']) && $params['logRootDir'] !== '') {
            self::$LOG_ROOT_DIR = $params['logRootDir'];
        }

        if (\array_key_exists('logRootDevDir', $params)) {
            self::$LOG_ROOT_DEV_DIR = (string) $params['logRootDevDir'];
        }

        if (\array_key_exists('message', $params)) {
            $this->message = (string) $params['message'];
        }

        $this->datetimeFile = $this->sanitizeFileName(\date($this->datetimeFile));

        $this->nameLogFile = \array_key_exists('logFileScheme', $params)
            ? (string) $params['logFileScheme']
            : (string) $this->paramParse($this->logFileScheme);

        $this->nameLogFileT4LOG = \array_key_exists('logFileDevScheme', $params)
            ? (string) $params['logFileDevScheme']
            : (string) $this->paramParse($this->logFileDevScheme);

        $resolvedRootDir = \rtrim((string) $this->paramParse(self::$LOG_ROOT_DIR), '/\\') . \DIRECTORY_SEPARATOR;
        $resolvedDevSubDir = \rtrim((string) $this->paramParse(self::$LOG_ROOT_DEV_DIR), '/\\') . \DIRECTORY_SEPARATOR;

        $this->currentDevLogPath = $resolvedRootDir . $resolvedDevSubDir . $this->filterFileName($this->nameLogFileT4LOG);
        $this->currentLogPath = $resolvedRootDir . $this->filterFileName($this->nameLogFile);

        $agentCfg = \is_array($params['agentLog'] ?? null) ? $params['agentLog'] : [];
        $this->agentLogEnabled = (bool) ($agentCfg['on'] ?? $params['agentLogEnabled'] ?? false);
        $this->agentLogSubDir = \trim((string) ($agentCfg['subDir'] ?? $params['agentLogSubDir'] ?? 'agent'), '/\\') ?: 'agent';
        $this->agentLogFormat = \strtolower(\trim((string) ($agentCfg['format'] ?? $params['agentLogFormat'] ?? 'jsonl')));
        $this->agentIncludeLifecycle = (bool) ($agentCfg['includeLifecycle'] ?? $params['agentIncludeLifecycle'] ?? false);

        $defaultAgentScheme = $this->agentLogFormat === 'text'
            ? '{{date_file}}_agent.log'
            : '{{date_file}}_agent.jsonl';
        $rawAgentScheme = (string) ($agentCfg['fileScheme'] ?? $params['agentLogFileScheme'] ?? $defaultAgentScheme);
        $this->nameLogFileAgent = (string) $this->paramParse($rawAgentScheme);
        $this->currentAgentLogPath = $resolvedRootDir
            . $this->agentLogSubDir
            . \DIRECTORY_SEPARATOR
            . $this->filterFileName($this->nameLogFileAgent);

        $defaultProjectRoot = \realpath(__DIR__ . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR . '..')
            ?: (__DIR__ . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR . '..');
        $projectRoot = (string) ($agentCfg['projectRoot'] ?? $params['projectRoot'] ?? $defaultProjectRoot);

        $rawDbCfg = \is_array($params['databaseConfig'] ?? null)
            ? $params['databaseConfig']
            : (\is_array($agentCfg['databaseConfig'] ?? null) ? $agentCfg['databaseConfig'] : []);
        $dbTargets = $rawDbCfg !== [] ? LogAnonymizer::extractDatabaseTargets($rawDbCfg) : ['dbNames' => [], 'dbHosts' => [], 'secrets' => []];

        $extraDbNames = \is_array($agentCfg['knownDbNames'] ?? null) ? $agentCfg['knownDbNames'] : [];
        $extraDbHosts = \is_array($agentCfg['knownDbHosts'] ?? null) ? $agentCfg['knownDbHosts'] : [];
        $extraSecrets = \is_array($agentCfg['knownSecrets'] ?? null) ? $agentCfg['knownSecrets'] : [];

        $this->agentAnonymizer = new LogAnonymizer(
            projectRoot: $projectRoot,
            salt: (string) ($agentCfg['salt'] ?? $params['agentSalt'] ?? 'atom-agent-telemetry'),
            relativePaths: (bool) ($agentCfg['relativePaths'] ?? $params['agentRelativePaths'] ?? true),
            anonymizeSensitive: (bool) ($agentCfg['anonymizeSensitive'] ?? $params['agentAnonymizeSensitive'] ?? true),
            knownDbNames: [...$dbTargets['dbNames'], ...$extraDbNames],
            knownDbHosts: [...$dbTargets['dbHosts'], ...$extraDbHosts],
            knownSecrets: [...$dbTargets['secrets'], ...$extraSecrets],
        );

        $this->maxFileSizeBytes = \max(0, (int) ($params['maxFileSizeBytes'] ?? 0));
        $this->maxFiles = \max(0, (int) ($params['maxFiles'] ?? 0));
        $this->stdoutJson = (bool) ($params['stdoutJson'] ?? false);

        $repeatSeconds = (int) ($params['repeatSeconds'] ?? 0);
        if ($repeatSeconds > 0 && !\in_array($this->driverMode, ['null', 'stdout', 'native'], true)) {
            $this->repeatedEntries = new RepeatedEntries($resolvedRootDir . '.repeats.json', $repeatSeconds);
        }

        $level = $params['level'] ?? '';
        $this->minimumLevel = self::levelFrom($level);
        if ($level !== '' && $this->minimumLevel === null) {
            $this->warning('LOG_LEVEL has an unknown value, so every entry is written. Use one of: ' . \implode(', ', self::LEVEL_NAMES));
        }

        $this->logsLifecycle = ($params['autoLogStartStopConnection'] ?? false) === true;
        if ($this->logsLifecycle) {
            $this->logLifecycleEvent('START');
        }

        $this->saveLog(self::PRIORITY_INFO, '', [], $this->startScheme);

        if (($params['captureGlobalErrors'] ?? false) === true) {
            $this->registerGlobalErrorHandler(
                captureExceptions: true,
                capturePhpErrors: true,
                captureFatalShutdown: (bool) ($params['captureFatalShutdown'] ?? true),
                chainPrevious: true,
            );
        }
    }

    /**
     * Installs memory-safe global PHP error, uncaught Throwable, and fatal shutdown handlers backed by `WeakReference`.
     *
     * Holding only `WeakReference::create($this)` inside global PHP handler closures ensures `T4LOG` instances
     * are never pinned in RAM after destruction and never leak across worker reloads or test runs.
     */
    public function registerGlobalErrorHandler(
        bool $captureExceptions = true,
        bool $capturePhpErrors = true,
        bool $captureFatalShutdown = true,
        bool $chainPrevious = true,
    ): self {
        $weakSelf = WeakReference::create($this);

        if ($capturePhpErrors && !$this->errorHandlerInstalled) {
            $previousErrorHandler = null;
            $previousErrorHandler = \set_error_handler(
                static function (int $severity, string $errMessage, string $errFile = '', int $errLine = 0) use ($weakSelf, &$previousErrorHandler, $chainPrevious): bool {
                    $logger = $weakSelf->get();
                    if ($logger !== null) {
                        $logger->capturePhpError($severity, $errMessage, $errFile, $errLine);
                    }

                    if ($chainPrevious && \is_callable($previousErrorHandler)) {
                        return (bool) $previousErrorHandler($severity, $errMessage, $errFile, $errLine);
                    }

                    return false;
                },
            );
            $this->errorHandlerInstalled = true;
        }

        if ($captureExceptions && !$this->exceptionHandlerInstalled) {
            $previousExceptionHandler = null;
            $previousExceptionHandler = \set_exception_handler(
                static function (Throwable $throwable) use ($weakSelf, &$previousExceptionHandler, $chainPrevious): void {
                    $logger = $weakSelf->get();
                    if ($logger !== null) {
                        $logger->captureThrowable($throwable, 'uncaught_exception');
                    }

                    if ($chainPrevious && \is_callable($previousExceptionHandler)) {
                        $previousExceptionHandler($throwable);
                        return;
                    }

                    if (isset(\Atom\Atom::$app, \Atom\Atom::$app->response)) {
                        if (\Atom\Atom::$app->response->getStatusCode() < 400) {
                            \Atom\Atom::$app->response->statusCode(500, $throwable::class);
                        }
                    } elseif (\PHP_SAPI !== 'cli' && \PHP_SAPI !== 'phpdbg' && !\headers_sent()) {
                        $sapiCode = \http_response_code();
                        if (!\is_int($sapiCode) || $sapiCode < 400) {
                            \http_response_code(500);
                        }
                    }
                },
            );
            $this->exceptionHandlerInstalled = true;
        }

        if ($captureFatalShutdown) {
            self::$activeFatalLoggerRef = $weakSelf;
            if (!self::$shutdownDispatcherInstalled) {
                self::$shutdownDispatcherInstalled = true;
                \register_shutdown_function(static function (): void {
                    $logger = self::$activeFatalLoggerRef?->get();
                    if ($logger !== null) {
                        $logger->captureFatalShutdown();
                    }
                });
            }
        }

        return $this;
    }

    /**
     * Restores PHP's previous error & exception handlers if registered by this `T4LOG` instance.
     */
    public function unregisterGlobalErrorHandler(): self
    {
        $this->releaseGlobalHandlersInternal();
        return $this;
    }

    private function releaseGlobalHandlersInternal(): void
    {
        if ($this->errorHandlerInstalled) {
            \restore_error_handler();
            $this->errorHandlerInstalled = false;
        }

        if ($this->exceptionHandlerInstalled) {
            \restore_exception_handler();
            $this->exceptionHandlerInstalled = false;
        }

        if (self::$activeFatalLoggerRef !== null && self::$activeFatalLoggerRef->get() === $this) {
            self::$activeFatalLoggerRef = null;
        }
    }

    public function isGlobalErrorHandlerRegistered(): bool
    {
        return $this->errorHandlerInstalled || $this->exceptionHandlerInstalled;
    }

    /**
     * Captures any `Throwable` (uncaught, HTTP kernel exception, async fiber/coroutine error, or cron job failure),
     * persists it into `T4LOG`, and streams a memory-safe `GlobalErrorEvent` to subscribed tools.
     *
     * @param array<string, mixed> $context
     */
    public function captureThrowable(
        Throwable $throwable,
        string $source = 'uncaught',
        array $context = [],
        ?int $priority = null,
    ): GlobalErrorEvent {
        $priority = self::levelFrom($priority) ?? ($throwable instanceof \Error ? self::PRIORITY_CRIT : self::PRIORITY_ERR);
        $event = GlobalErrorEvent::fromThrowable(
            throwable: $throwable,
            priority: $priority,
            source: $source,
            context: $context,
            maxFrames: $this->maxTraceFrames,
            maxStringBytes: $this->maxTraceMessageBytes,
        );

        $formattedMessage = \sprintf(
            '[GLOBAL_EXCEPTION:%s] %s: %s in %s:%d',
            $source,
            $event->exceptionClass,
            $event->message,
            $event->file,
            $event->line,
        );

        $this->recordAndDispatchGlobalError($event, $formattedMessage);

        return $event;
    }

    /**
     * Captures a PHP runtime warning/notice/error/deprecation, persists it into `T4LOG`,
     * and notifies subscribed trace tools without accumulating error history in RAM.
     *
     * @param array<string, mixed> $context
     */
    public function capturePhpError(
        int $severity,
        string $message,
        string $file = '',
        int $line = 0,
        array $context = [],
        bool $respectErrorReporting = true,
    ): ?GlobalErrorEvent {
        if ($respectErrorReporting && !(\error_reporting() & $severity) && !($severity & self::FATAL_ERROR_MASK)) {
            return null;
        }

        $priority = self::mapPhpSeverityToPriority($severity);
        $event = GlobalErrorEvent::fromPhpError(
            severity: $severity,
            message: $message,
            file: $file,
            line: $line,
            priority: $priority,
            kind: GlobalErrorEvent::KIND_PHP_ERROR,
            source: 'php_error',
            context: $context,
            maxFrames: \min(8, $this->maxTraceFrames),
            maxStringBytes: $this->maxTraceMessageBytes,
        );

        $formattedMessage = \sprintf(
            '[GLOBAL_PHP_ERROR:%s] %s in %s:%d',
            $event->exceptionClass,
            $event->message,
            $event->file,
            $event->line,
        );

        $this->recordAndDispatchGlobalError($event, $formattedMessage);

        return $event;
    }

    /**
     * Inspects `error_get_last()` (or an explicitly supplied error record) during shutdown,
     * deduplicating fatal errors so kernel shutdown + logger shutdown never double-write.
     *
     * @param array{type?: int, message?: string, file?: string, line?: int}|null $lastError
     */
    public function captureFatalShutdown(?array $lastError = null): ?GlobalErrorEvent
    {
        $error = $lastError ?? \error_get_last();
        if (!\is_array($error) || !isset($error['type'])) {
            return null;
        }

        $severity = (int) $error['type'];
        if (!($severity & self::FATAL_ERROR_MASK)) {
            return null;
        }

        $errMessage = (string) ($error['message'] ?? 'Fatal PHP shutdown error');
        $errFile = (string) ($error['file'] ?? '[unknown]');
        $errLine = (int) ($error['line'] ?? 0);

        $signature = \hash('xxh3', "{$severity}|{$errFile}|{$errLine}|{$errMessage}");
        if ($this->lastCapturedFatalHash === $signature) {
            return null;
        }
        $this->lastCapturedFatalHash = $signature;

        $event = GlobalErrorEvent::fromPhpError(
            severity: $severity,
            message: $errMessage,
            file: $errFile,
            line: $errLine,
            priority: self::PRIORITY_EMERG,
            kind: GlobalErrorEvent::KIND_FATAL_SHUTDOWN,
            source: 'shutdown',
            context: [],
            maxFrames: 0,
            maxStringBytes: $this->maxTraceMessageBytes,
        );

        $formattedMessage = \sprintf(
            '[GLOBAL_FATAL_SHUTDOWN:%s] %s in %s:%d',
            $event->exceptionClass,
            $event->message,
            $event->file,
            $event->line,
        );

        $this->recordAndDispatchGlobalError($event, $formattedMessage);

        return $event;
    }

    /**
     * Attaches an external tool or request-scoped observer using a zero-leak `\WeakMap`.
     *
     * When `$owner` goes out of scope (e.g., at the end of a request or coroutine), PHP's GC
     * automatically frees the entry with zero manual cleanup and zero memory growth.
     *
     * @param LogTraceObserverInterface|callable(LogTraceEvent): void $observer
     */
    public function attachTraceObserver(object $owner, LogTraceObserverInterface|callable $observer): self
    {
        $this->weakObservers[$owner] = $observer instanceof LogTraceObserverInterface
            ? $observer
            : Closure::fromCallable($observer);

        return $this;
    }

    /**
     * Explicitly detaches an object-owned observer from the `WeakMap`.
     */
    public function detachTraceObserver(object $owner): self
    {
        unset($this->weakObservers[$owner]);

        return $this;
    }

    /**
     * Subscribes a named callback to receive `GlobalErrorEvent` inline (`O(1)` memory, bounded listener slots).
     *
     * @param callable(GlobalErrorEvent): void $listener
     */
    public function onGlobalError(string $listenerId, callable $listener): self
    {
        $key = \trim($listenerId);
        if ($key === '') {
            return $this;
        }

        if (!isset($this->errorListeners[$key]) && \count($this->errorListeners) >= $this->maxTraceListeners) {
            $firstKey = \array_key_first($this->errorListeners);
            if ($firstKey !== null) {
                unset($this->errorListeners[$firstKey]);
            }
        }

        $this->errorListeners[$key] = Closure::fromCallable($listener);

        return $this;
    }

    public function offGlobalError(string $listenerId): self
    {
        unset($this->errorListeners[\trim($listenerId)]);

        return $this;
    }

    /**
     * Subscribes a named callback to receive `LogTraceEvent` inline (`O(1)` memory, bounded listener slots).
     *
     * @param callable(LogTraceEvent): void $listener
     */
    public function onLogTrace(string $listenerId, callable $listener): self
    {
        $key = \trim($listenerId);
        if ($key === '') {
            return $this;
        }

        if (!isset($this->traceListeners[$key]) && \count($this->traceListeners) >= $this->maxTraceListeners) {
            $firstKey = \array_key_first($this->traceListeners);
            if ($firstKey !== null) {
                unset($this->traceListeners[$firstKey]);
            }
        }

        $this->traceListeners[$key] = Closure::fromCallable($listener);

        return $this;
    }

    public function offLogTrace(string $listenerId): self
    {
        unset($this->traceListeners[\trim($listenerId)]);

        return $this;
    }

    /**
     * Clears all named global-error and log-trace listeners.
     */
    public function clearTraceListeners(): self
    {
        $this->errorListeners = [];
        $this->traceListeners = [];
        $this->weakObservers = new WeakMap();

        return $this;
    }

    /**
     * Returns current listener counts for diagnostics and memory leak verification.
     *
     * @return array{errorListeners: int, traceListeners: int, weakObservers: int}
     */
    public function activeListenerCounts(): array
    {
        return [
            'errorListeners' => \count($this->errorListeners),
            'traceListeners' => \count($this->traceListeners),
            'weakObservers' => \count($this->weakObservers),
        ];
    }

    public function isAgentLogEnabled(): bool
    {
        return $this->agentLogEnabled;
    }

    /**
     * Settings of the logger from `config/logger.php`, for every place that creates a logger itself.
     *
     * @return array<string, mixed>
     */
    public static function optionsFrom(mixed $config): array
    {
        $config = \is_array($config) ? $config : [];
        $driver = \is_array($config['driver'] ?? null) ? $config['driver'] : [];

        return [
            'level' => $driver['level'] ?? '',
            'maxFiles' => (int) ($driver['maxFiles'] ?? 0),
            'maxFileSizeBytes' => (int) ($driver['maxFileSizeBytes'] ?? 0),
            'stdoutJson' => (bool) ($driver['json'] ?? false),
            'repeatSeconds' => (int) ($config['repeatSeconds'] ?? 0),
        ];
    }

    /**
     * Keeps log files open between entries, which makes every entry many times faster. Meant for a web server; on
     * Windows the folder of an open file cannot be removed.
     */
    public function keepFilesOpen(bool $isOn): void
    {
        $this->keepFilesOpen = $isOn;
        foreach ($this->files as $file) {
            $file->close();
        }
        $this->files = [];
    }

    /**
     * Number shared by all entries of one request.
     */
    public function getRequestId(): string
    {
        $id = $this->requestIdSource !== null ? ($this->requestIdSource)() : '';
        if ($id !== '') {
            return $id;
        }

        if ($this->requestId === '') {
            $this->requestId = self::sentRequestId() ?: Uuid::v7()->toString();
        }

        return $this->requestId;
    }

    /**
     * Number sent by the client, read before the kernel has its request, with the rules of `Request::getCorrelationId()`.
     */
    private static function sentRequestId(): string
    {
        if (\PHP_SAPI === 'cli') {
            return '';
        }

        $sent = $_SERVER['HTTP_X_CORRELATION_ID'] ?? $_SERVER['HTTP_X_REQUEST_ID'] ?? '';

        return \substr(\preg_replace('/[^a-zA-Z0-9\-_.:]/', '', \is_string($sent) ? $sent : '') ?? '', 0, 128);
    }

    /**
     * Sets where the number of the current request comes from, for a process that serves many requests.
     *
     * @param Closure(): string $source Returns an empty string outside a request
     */
    public function useRequestIds(Closure $source): self
    {
        $this->requestIdSource = $source;

        return $this;
    }

    /**
     * Sets the UUID of the server for entries that are collected from many servers.
     */
    public function useServerId(string $uuid): self
    {
        $this->serverId = $uuid;

        return $this;
    }

    public function getCurrentLogPath(): string
    {
        return $this->writtenPath($this->currentLogPath);
    }

    public function getCurrentDevLogPath(): string
    {
        return $this->writtenPath($this->currentDevLogPath);
    }

    public function getCurrentAgentLogPath(): string
    {
        return $this->writtenPath($this->currentAgentLogPath);
    }

    private function writtenPath(string $path): string
    {
        return isset($this->files[$path]) ? $this->files[$path]->path() : $path;
    }

    public function getAgentAnonymizer(): LogAnonymizer
    {
        if ($this->agentAnonymizer === null) {
            $root = \realpath(__DIR__ . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR . '..')
                ?: (__DIR__ . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR . '..');
            $this->agentAnonymizer = new LogAnonymizer($root);
        }

        return $this->agentAnonymizer;
    }

    /**
     * Enables or reconfigures separate agent-ready anonymized logs with relative project paths.
     *
     * @param array<string, mixed> $databaseConfig
     */
    public function configureAgentLog(
        bool $enabled,
        ?string $projectRoot = null,
        bool $relativePaths = true,
        bool $anonymizeSensitive = true,
        #[SensitiveParameter]
        string $salt = 'atom-agent-telemetry',
        string $format = 'jsonl',
        #[SensitiveParameter]
        array $databaseConfig = [],
    ): self {
        $this->agentLogEnabled = $enabled;
        $this->agentLogFormat = \strtolower(\trim($format)) === 'text' ? 'text' : 'jsonl';

        $resolvedProjectRoot = $projectRoot
            ?? (\realpath(__DIR__ . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR . '..')
                ?: (__DIR__ . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR . '..'));

        $dbTargets = $databaseConfig !== []
            ? LogAnonymizer::extractDatabaseTargets($databaseConfig)
            : ['dbNames' => [], 'dbHosts' => [], 'secrets' => []];

        $this->agentAnonymizer = new LogAnonymizer(
            projectRoot: $resolvedProjectRoot,
            salt: $salt,
            relativePaths: $relativePaths,
            anonymizeSensitive: $anonymizeSensitive,
            knownDbNames: $dbTargets['dbNames'],
            knownDbHosts: $dbTargets['dbHosts'],
            knownSecrets: $dbTargets['secrets'],
        );

        $resolvedRootDir = \rtrim((string) $this->paramParse(self::$LOG_ROOT_DIR), '/\\') . \DIRECTORY_SEPARATOR;
        $scheme = $this->agentLogFormat === 'text' ? '{{date_file}}_agent.log' : '{{date_file}}_agent.jsonl';
        $this->nameLogFileAgent = (string) $this->paramParse($scheme);
        $this->currentAgentLogPath = $resolvedRootDir
            . $this->agentLogSubDir
            . \DIRECTORY_SEPARATOR
            . $this->filterFileName($this->nameLogFileAgent);

        return $this;
    }

    /**
     * Finds the own level for a number (`PRIORITY_*`) or a name (`error`, `ERR`, `warning`, `dev`...).
     *
     * @return int|null Null when Atom has no such level
     */
    public static function levelFrom(mixed $level): ?int
    {
        if (\is_string($level) || $level instanceof Stringable) {
            $name = \strtoupper(\trim((string) $level));
            if (!\ctype_digit($name)) {
                return self::LEVEL_WORDS[$name] ?? \array_find_key(self::LEVEL_NAMES, static fn(string $known): bool => $known === $name);
            }
            $level = (int) $name;
        }

        return \is_int($level) && isset(self::LEVEL_NAMES[$level]) ? $level : null;
    }

    /**
     * Whether an entry of this level reaches the log. Listeners of trace events get every entry, also a skipped one.
     */
    public function isWritten(int $priority): bool
    {
        return ($this->minimumLevel === null || $priority >= $this->minimumLevel)
            && ($this->driverMode !== 'null' || $priority === self::PRIORITY_EMERG);
    }

    /**
     * Turns an `\E_*` severity of PHP into an own level.
     */
    public static function mapPhpSeverityToPriority(int $severity): int
    {
        return match (true) {
            (bool) ($severity & self::FATAL_ERROR_MASK) => self::PRIORITY_CRIT,
            (bool) ($severity & (\E_USER_ERROR | \E_RECOVERABLE_ERROR)) => self::PRIORITY_ERR,
            (bool) ($severity & (\E_NOTICE | \E_USER_NOTICE | \E_DEPRECATED | \E_USER_DEPRECATED)) => self::PRIORITY_NOTICE,
            default => self::PRIORITY_WARNING,
        };
    }

    public function logT(int $priority, string $message): self
    {
        $this->on($priority, $message);
        return $this;
    }

    /**
     * Writes a message with an own level (`PRIORITY_*`). A number that is not a level is written as `NOTICE` with this
     * number in the context, so the message is never lost and never looks like an error.
     *
     * @param array<string, mixed> $context
     */
    public function on(int $priority, string|Stringable $message, array $context = []): void
    {
        if (self::levelFrom($priority) === null) {
            $context['unknown_level'] = $priority;
            $priority = self::PRIORITY_NORMAL;
        }

        if (!$this->isWritten($priority) && $this->traceListeners === [] && \count($this->weakObservers) === 0) {
            return;
        }

        $msg = (string) $message;
        $this->saveLog($priority, $msg, $context);
        $this->emitTraceIfSubscribed($priority, $msg, $context, null);
    }

    /**
     * @param mixed $level A name of PSR-3, a name from `LEVEL_NAMES` or an own number (`PRIORITY_*`)
     * @param array<string, mixed> $context
     */
    #[Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $priority = self::levelFrom($level);
        if ($priority === null) {
            $context['unknown_level'] = \is_scalar($level) || $level instanceof Stringable ? (string) $level : \get_debug_type($level);
        }

        $this->on($priority ?? self::PRIORITY_NORMAL, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function info(string|Stringable $message, array $context = []): void
    {
        $this->on(self::PRIORITY_INFO, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function error(string|Stringable $message, array $context = []): void
    {
        $this->on(self::PRIORITY_ERR, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function sys(int $facility, string|Stringable $message, array $context = []): void
    {
        if ($this->systemLog === false) {
            $this->systemLogOpened = \openlog($this->message, \LOG_ODELAY | \LOG_CONS | \LOG_PID, $facility);
        }

        $this->saveLog(self::PRIORITY_NOTICE, (string) $message, $context, nativeSystemLog: true);
    }

    private static function systemPriority(int $priority): int
    {
        return match ($priority) {
            self::PRIORITY_EMERG => \LOG_EMERG,
            self::PRIORITY_ALERT => \LOG_ALERT,
            self::PRIORITY_CRIT => \LOG_CRIT,
            self::PRIORITY_ERR => \LOG_ERR,
            self::PRIORITY_WARNING => \LOG_WARNING,
            self::PRIORITY_NOTICE => \LOG_NOTICE,
            self::PRIORITY_INFO => \LOG_INFO,
            default => \LOG_DEBUG,
        };
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function debug(string|Stringable $message, array $context = []): void
    {
        $this->on(self::PRIORITY_DEBUG, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function emergency(string|Stringable $message, array $context = []): void
    {
        $this->on(self::PRIORITY_EMERG, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function emerg(string|Stringable $message, array $context = []): void
    {
        $this->emergency($message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function alert(string|Stringable $message, array $context = []): void
    {
        $this->on(self::PRIORITY_ALERT, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function critical(string|Stringable $message, array $context = []): void
    {
        $this->on(self::PRIORITY_CRIT, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function crit(string|Stringable $message, array $context = []): void
    {
        $this->critical($message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function err(string|Stringable $message, array $context = []): void
    {
        $this->error($message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function warning(string|Stringable $message, array $context = []): void
    {
        $this->on(self::PRIORITY_WARNING, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function notice(string|Stringable $message, array $context = []): void
    {
        $this->on(self::PRIORITY_NOTICE, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function dev(string|Stringable $message, array $context = []): void
    {
        $this->on(self::PRIORITY_DEV, $message, $context);
    }

    private function recordAndDispatchGlobalError(GlobalErrorEvent $event, string $formattedMessage): void
    {
        $this->saveLog($event->priority, $formattedMessage, $event->toArray());

        if (!$this->traceEventsEnabled || $this->dispatchingTrace) {
            return;
        }

        $hasErrorListeners = $this->errorListeners !== [];
        $hasTraceListeners = $this->traceListeners !== [];
        $hasWeakObservers = \count($this->weakObservers) > 0;

        if (!$hasErrorListeners && !$hasTraceListeners && !$hasWeakObservers) {
            return;
        }

        $this->dispatchingTrace = true;
        try {
            foreach ($this->errorListeners as $listener) {
                try {
                    $listener($event);
                } catch (Throwable) {
                    // Never allow an observer failure to cascade or crash error logging
                }
            }

            $traceEvent = null;
            if ($hasTraceListeners || $hasWeakObservers) {
                $traceEvent = new LogTraceEvent(
                    priority: $event->priority,
                    level: $this->priorityParse($event->priority),
                    message: $formattedMessage,
                    occurredAt: $event->occurredAt,
                    context: $event->context,
                    error: $event,
                );
            }

            if ($traceEvent !== null) {
                foreach ($this->traceListeners as $listener) {
                    try {
                        $listener($traceEvent);
                    } catch (Throwable) {
                        // Isolated listener execution
                    }
                }

                foreach ($this->weakObservers as $observer) {
                    try {
                        if ($observer instanceof LogTraceObserverInterface) {
                            $observer->onGlobalError($event);
                            $observer->onLogTrace($traceEvent);
                        } else {
                            $observer($traceEvent);
                        }
                    } catch (Throwable) {
                        // Isolated weak observer execution
                    }
                }
            }
        } finally {
            $this->dispatchingTrace = false;
        }
    }

    /**
     * Fast-path `O(1)` check: allocates a transient `LogTraceEvent` ONLY when at least one tool is listening!
     *
     * @param array<string, mixed> $context
     */
    private function emitTraceIfSubscribed(
        int $priority,
        string $message,
        array $context,
        ?GlobalErrorEvent $error,
    ): void {
        if (!$this->traceEventsEnabled || $this->dispatchingTrace) {
            return;
        }

        $hasTraceListeners = $this->traceListeners !== [];
        $hasWeakObservers = \count($this->weakObservers) > 0;

        if (!$hasTraceListeners && !$hasWeakObservers) {
            return;
        }

        $this->dispatchingTrace = true;
        try {
            $traceEvent = new LogTraceEvent(
                priority: $priority,
                level: $this->priorityParse($priority),
                message: GlobalErrorEvent::truncate($message, $this->maxTraceMessageBytes),
                occurredAt: \gmdate(\DATE_ATOM),
                context: GlobalErrorEvent::sanitizeContext($context, $this->maxTraceMessageBytes),
                error: $error,
            );

            foreach ($this->traceListeners as $listener) {
                try {
                    $listener($traceEvent);
                } catch (Throwable) {
                    // Isolated listener execution
                }
            }

            foreach ($this->weakObservers as $observer) {
                try {
                    if ($observer instanceof LogTraceObserverInterface) {
                        $observer->onLogTrace($traceEvent);
                    } else {
                        $observer($traceEvent);
                    }
                } catch (Throwable) {
                    // Isolated weak observer execution
                }
            }
        } finally {
            $this->dispatchingTrace = false;
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function saveLog(
        int $priority,
        string $message,
        array $context = [],
        ?string $scheme = null,
        ?bool $isDevLog = null,
        bool $nativeSystemLog = false,
    ): bool {
        if (!$this->isWritten($priority)) {
            return true;
        }

        try {
            $message = LogSecretMask::clean($message);
            $place = self::callerPlace();
            if ($scheme === null && !$this->isFirstOccurrence($priority, $message, $context, $place)) {
                return true;
            }

            return $this->writeEntry($priority, $message, $context, $place, $scheme, $isDevLog ?? $priority === self::PRIORITY_DEV, $nativeSystemLog);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Counts a warning or an error repeated in a short time instead of writing it again. The most serious entries
     * (`ALERT`, `EMERG`) are always written.
     *
     * @param array<string, mixed> $context
     * @param array{function: string, line: string, file: string, class: string} $place
     */
    private function isFirstOccurrence(int $priority, string $message, array $context, array $place): bool
    {
        if ($this->repeatedEntries === null || $priority < self::PRIORITY_WARNING || $priority > self::PRIORITY_CRIT) {
            return true;
        }

        // A captured error is the same for every visitor; other entries (a refused login) also depend on the address.
        $visitor = isset($context['occurred_at'], $context['exception_class']) ? '' : self::visitorAddress();
        unset($context['occurred_at']);
        $data = \json_encode($context, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
        $key = \hash('xxh128', "{$priority}|{$message}|{$place['file']}:{$place['line']}|{$visitor}|{$data}");

        try {
            $result = $this->repeatedEntries->register($key, $priority, $message);
        } catch (Throwable) {
            // An entry written twice is better than one that is lost.
            return true;
        }
        $this->writeSummaries($result['finished']);

        return $result['isNew'];
    }

    /**
     * @param list<array{level: int, text: string}> $summaries
     */
    private function writeSummaries(array $summaries): void
    {
        foreach ($summaries as $summary) {
            $level = self::levelFrom($summary['level']) ?? self::PRIORITY_NORMAL;
            $this->writeEntry($level, $summary['text'], [], self::callerPlace());
        }
    }

    /**
     * @param array<string, mixed> $context
     * @param array{function: string, line: string, file: string, class: string} $place
     */
    private function writeEntry(
        int $priority,
        string $message,
        array $context,
        array $place,
        ?string $scheme = null,
        bool $isDevLog = false,
        bool $nativeSystemLog = false,
    ): bool {
        if ($this->driverMode === 'stdout') {
            $isWritten = $this->writeToStdout($this->stdoutJson
                ? $this->jsonEntry($priority, $message, $context, $place, $scheme)
                : $this->textEntry($priority, $message, $context, $place, $scheme));
        } elseif ($this->driverMode === 'native' || ($nativeSystemLog && \is_string($this->systemLog))) {
            $isWritten = \syslog(self::systemPriority($priority), $this->textEntry($priority, $message, $context, $place, $scheme));
        } else {
            $isWritten = $this->file($isDevLog ? $this->currentDevLogPath : $this->currentLogPath)
                ->append($this->textEntry($priority, $message, $context, $place, $scheme) . \PHP_EOL);
        }

        // Entries with an own scheme are the start and stop of the application.
        if ($this->agentLogEnabled && ($scheme === null || $this->agentIncludeLifecycle)) {
            $this->writeAgentLogEntry($priority, $message, $context, $place);
        }

        return $isWritten;
    }

    /**
     * @param array<string, mixed> $context
     * @param array{function: string, line: string, file: string, class: string} $place
     */
    private function textEntry(int $priority, string $message, array $context, array $place, ?string $scheme): string
    {
        $rendered = $this->paramParse($scheme ?? $this->logScheme, $priority, $message, $place);
        if (!\is_string($rendered)) {
            throw new ErrorException('paramParse method return false', 1);
        }

        return self::singleEntry($this->contextParse($rendered, $context));
    }

    /**
     * One JSON object in one line, for programs that collect the output of containers.
     *
     * @param array<string, mixed> $context
     * @param array{function: string, line: string, file: string, class: string} $place
     */
    private function jsonEntry(int $priority, string $message, array $context, array $place, ?string $scheme): string
    {
        $record = [
            'ts' => \gmdate(\DATE_ATOM),
            'level' => $this->priorityParse($priority),
            'priority' => $priority,
            'message' => match ($scheme) {
                $this->startScheme => 'START:APP',
                $this->stopScheme => 'STOP:APP',
                default => $message,
            },
            'file' => $place['file'],
            'line' => (int) $place['line'],
            'ip' => self::visitorAddress(),
            'request' => $this->getRequestId(),
            'server' => $this->serverId,
        ];
        if ($context !== []) {
            $record['context'] = self::redactMap($context);
        }

        $flags = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR;

        return \json_encode($record, $flags) ?: '{}';
    }

    /**
     * Only the command line has `STDOUT`; a web server collects the error stream instead.
     */
    private function writeToStdout(string $line): bool
    {
        if (!\is_resource($this->stdout)) {
            $stream = \defined('STDOUT') && \is_resource(\STDOUT) ? \STDOUT : @\fopen('php://stderr', 'ab');
            $this->stdout = $stream === false ? null : $stream;
        }

        return $this->stdout !== null && \fwrite($this->stdout, $line . \PHP_EOL) !== false;
    }

    private function file(string $path): LogFile
    {
        $path = $this->filterFileName($path);

        return $this->files[$path] ??= new LogFile($path, $this->maxFileSizeBytes, $this->maxFiles, $this->keepFilesOpen);
    }

    /**
     * Finds the code that wrote the entry: the first place outside this file.
     *
     * @return array{function: string, line: string, file: string, class: string}
     */
    private static function callerPlace(): array
    {
        $frames = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 10);
        $index = \array_find_key($frames, static fn(array $frame): bool => ($frame['file'] ?? __FILE__) !== __FILE__);
        if ($index === null) {
            return self::UNKNOWN_PLACE;
        }

        // The next frame is the function that contains this place.
        $caller = $frames[$index + 1] ?? [];

        return [
            'function' => (string) ($caller['function'] ?? 'main'),
            'line' => (string) ($frames[$index]['line'] ?? 'null'),
            'file' => (string) ($frames[$index]['file'] ?? 'null'),
            'class' => (string) ($caller['class'] ?? 'null'),
        ];
    }

    private static function visitorAddress(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    }

    /**
     * Writes an isolated, relative-path, anonymized log record into `runtime/log/agent/`
     * without altering or replacing standard operational logs.
     *
     * @param array<string, mixed> $context
     */
    private function writeAgentLogEntry(int $priority, string $message, array $context, array $place): void
    {
        if ($this->currentAgentLogPath === '') {
            return;
        }

        $anonymizer = $this->getAgentAnonymizer();

        $callerFile = \is_string($context['file'] ?? null) ? $context['file'] : '';
        $callerLine = \is_int($context['line'] ?? null) ? $context['line'] : 0;
        if ($callerFile === '' && $place !== self::UNKNOWN_PLACE) {
            $callerFile = $place['file'];
            $callerLine = (int) $place['line'];
        }

        $relativeFile = $callerFile !== '' ? $anonymizer->normalizePath($callerFile) : 'unknown';
        $cleanMessage = $anonymizer->sanitizeText($message !== '' ? $message : $this->message);
        $cleanContext = $context !== [] ? $anonymizer->sanitizeContext($context) : [];
        $level = $this->priorityParse($priority);
        $rawIp = \is_string($context['ip'] ?? null) ? $context['ip'] : '127.0.0.1';
        $anonIp = $anonymizer->anonymizeIp($rawIp);
        $timestamp = \gmdate(\DATE_ATOM);

        if ($this->agentLogFormat === 'text') {
            $ctxJson = $cleanContext !== []
                ? (' ' . $this->separator . ' ' . (\json_encode($cleanContext, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}'))
                : '';
            $line = \sprintf(
                '%s %s [%s] %s %s %s::%d |%s|%s',
                $timestamp,
                $this->separator,
                $level,
                $cleanMessage,
                $this->separator,
                $relativeFile,
                $callerLine,
                $anonIp,
                $ctxJson,
            );
            $line = self::singleEntry($line);
        } else {
            $record = [
                'ts' => $timestamp,
                'level' => $level,
                'priority' => $priority,
                'message' => $cleanMessage,
                'file' => $relativeFile,
                'line' => $callerLine,
                'ip' => $anonIp,
                'request' => $this->getRequestId(),
                'server' => $this->serverId,
                'php' => \PHP_VERSION,
                'osFamily' => \PHP_OS_FAMILY,
            ];
            if ($cleanContext !== []) {
                $record['context'] = $cleanContext;
            }
            $line = \json_encode($record, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}';
        }

        $this->file($this->currentAgentLogPath)->append($line . \PHP_EOL);
    }

    /**
     * Indents further lines of a message and shows control characters, so data typed by a visitor cannot look like
     * another entry or change the colours and position of a terminal.
     */
    private static function singleEntry(string $entry): string
    {
        $entry = \str_replace(["\r\n", "\r"], "\n", \rtrim($entry, "\r\n"));
        $entry = \str_replace("\n", "\n    | ", $entry);

        return \preg_replace_callback(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',
            static fn(array $match): string => \sprintf('\x%02X', \ord($match[0])),
            $entry,
        ) ?? $entry;
    }

    /**
     * Fills in the `{{names}}` of a scheme. Only names used in it are read, because some of them are slow, and a name
     * written inside the message is left alone.
     *
     * @param array{function: string, line: string, file: string, class: string}|null $place
     */
    protected function paramParse(string $log, ?int $priority = null, ?string $message = null, ?array $place = null): string|bool
    {
        try {
            return \preg_replace_callback(
                '/\{\{(\w+)\}\}/',
                function (array $found) use ($priority, $message, &$place): string {
                    $name = $found[1];
                    if (\in_array($name, ['function', 'line', 'file', 'class'], true)) {
                        $place ??= self::callerPlace();

                        return $place[$name];
                    }

                    return $this->schemeValue($name, $priority, $message) ?? $found[0];
                },
                $log,
            ) ?? false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return string|null Null for a name that is not known
     */
    private function schemeValue(string $name, ?int $priority, ?string $message): ?string
    {
        return match ($name) {
            'datetime' => \date($this->datetime),
            'separator' => $this->separator,
            'after' => $this->after,
            'before' => $this->before,
            'message' => $message ?? $this->message,
            'prefix' => $this->priorityParse($priority),
            'request_id' => $this->getRequestId(),
            'server_id' => $this->serverId,
            'ip' => self::visitorAddress(),
            'date' => \date('d_m_Y'),
            'date_file' => $this->datetimeFile,
            'timezone' => \date_default_timezone_get(),
            'system_user' => \get_current_user(),
            'os' => \PHP_OS,
            'os_family' => \PHP_OS_FAMILY,
            'pid' => (string) (\getmypid() ?: 0),
            'gid' => (string) (\getmygid() ?: 0),
            'uid' => (string) (\getmyuid() ?: 0),
            'node' => (string) (\getmyinode() ?: 0),
            'server' => \json_encode(self::redactMap($_SERVER), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '[]',
            'getallheaders' => self::requestHeaders(),
            'php_version' => \PHP_VERSION,
            'php_version_id' => (string) \PHP_VERSION_ID,
            'php_major_version' => (string) \PHP_MAJOR_VERSION,
            'php_minor_version' => (string) \PHP_MINOR_VERSION,
            'php_release_version' => (string) \PHP_RELEASE_VERSION,
            'php_extra_version' => \PHP_EXTRA_VERSION,
            'php_sapi' => \PHP_SAPI,
            'php_binary' => \PHP_BINARY,
            'php_prefix' => \PHP_PREFIX,
            'php_datadir' => \PHP_DATADIR,
            'php_extension_dir' => \PHP_EXTENSION_DIR,
            'php_session_active' => (string) \PHP_SESSION_ACTIVE,
            'php_libdir' => \PHP_LIBDIR,
            'php_sysconfdir' => \PHP_SYSCONFDIR,
            'php_localstatedir' => \PHP_LOCALSTATEDIR,
            'php_config_file_path' => \PHP_CONFIG_FILE_PATH,
            'default_include_path' => \DEFAULT_INCLUDE_PATH,
            'pear_install_dir' => \PEAR_INSTALL_DIR,
            'pear_extension_dir' => \PEAR_EXTENSION_DIR,
            'DIRECTORY_SEPARATOR' => \DIRECTORY_SEPARATOR,
            default => null,
        };
    }

    private static function requestHeaders(): string
    {
        $headers = \PHP_SAPI !== 'cli' && \function_exists('getallheaders') ? (array) \getallheaders() : [];

        return \json_encode(self::redactMap($headers), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '[]';
    }

    /**
     * @param array<string, mixed>|object $context
     */
    protected function contextParse(string $scheme, array|object $context): string
    {
        if (\is_array($context) && $context === []) {
            return $scheme;
        }

        $safeContext = \is_array($context) ? self::redactMap($context) : $context;
        $contextJsonEncode = \json_encode($safeContext, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}';

        if (\is_object($context)) {
            foreach (\get_object_vars($context) as $key => $value) {
                if (\is_scalar($value) || $value instanceof Stringable) {
                    $scheme = \str_replace("{{{$key}}}", (string) $value, $scheme);
                }
            }
        }

        return \sprintf('%s %s %s', $scheme, $this->separator, $contextJsonEncode);
    }

    /**
     * @param array<int|string, mixed> $map
     * @return array<int|string, mixed>
     */
    private static function redactMap(array $map): array
    {
        $sanitized = [];
        foreach ($map as $key => $val) {
            $lowKey = \strtolower((string) $key);
            $isSensitive = \array_any(
                self::SENSITIVE_TOKENS,
                static fn(string $token): bool => \str_contains($lowKey, $token),
            );
            $sanitized[$key] = $isSensitive
                ? '[REDACTED]'
                : (\is_array($val)
                    ? self::redactMap($val)
                    : (\is_string($val) ? LogSecretMask::clean($val)
                    : ($val instanceof Throwable
                        ? \sprintf('[%s] %s (%s:%d)', $val::class, LogSecretMask::clean($val->getMessage()), $val->getFile(), $val->getLine())
                        : $val)));
        }

        return $sanitized;
    }

    protected function priorityParse(?int $priority = null): string
    {
        return self::LEVEL_NAMES[$priority ?? $this->priority] ?? self::LEVEL_NAMES[self::PRIORITY_NORMAL];
    }

    protected function validatePriority(?int $priority = null): bool
    {
        return isset(self::LEVEL_NAMES[$priority ?? $this->priority]);
    }

    private function sanitizeFileName(string $raw): string
    {
        return \str_replace(
            ["\x22", "\x2A", "\x2F", "\x3A", "\x3C", "\x3E", "\x3F", "\x5C", "\x7C"],
            '-',
            $raw,
        );
    }

    /**
     * Strips ASCII control characters from file paths without corrupting Windows/UNC backslashes.
     */
    private function filterFileName(string $raw): string
    {
        return \preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $raw) ?? $raw;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function setParams(array $params): self
    {
        if (\count($this->params) >= 64) {
            \array_shift($this->params);
        }
        $this->params[] = $params;
        return $this;
    }

    public function getDatetime(): string
    {
        return $this->datetime;
    }

    public function setDatetime(string $datetime): self
    {
        $this->datetime = $datetime;
        return $this;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function setMessage(string $message): self
    {
        $this->message = $message;
        return $this;
    }

    public function setLogScheme(string $logScheme): self
    {
        $this->logScheme = $logScheme;
        return $this;
    }

    public function getLogScheme(): string
    {
        return $this->logScheme;
    }

    public function setStopScheme(string $stopScheme): self
    {
        $this->stopScheme = $stopScheme;
        return $this;
    }

    public function setStartScheme(string $startScheme): self
    {
        $this->startScheme = $startScheme;
        return $this;
    }

    private function logLifecycleEvent(string $event): bool
    {
        return $this->saveLog(
            self::PRIORITY_INFO,
            \date(\DATE_ATOM) . " - APPLICATION is [{$event}]",
            [],
            '{{message}} | {{php_version}}|{{os}}|{{os_family}}|::|{{system_user}}|{{pid}}|{{gid}}|{{uid}}|{{node}}',
            true,
        );
    }

    public function __destruct()
    {
        $this->releaseGlobalHandlersInternal();
        // A folder removed in the meantime (temporary projects, tests) must not come back only for the closing entry.
        $writesToFile = !\in_array($this->driverMode, ['null', 'stdout', 'native'], true);
        if (!$writesToFile || (isset($this->currentLogPath) && \is_dir(\dirname($this->filterFileName($this->currentLogPath))))) {
            try {
                $this->writeSummaries($this->repeatedEntries?->finish() ?? []);
            } catch (Throwable) {
                // The summary is written at the end of another request.
            }
            $this->saveLog(self::PRIORITY_INFO, '', [], $this->stopScheme);
            if ($this->logsLifecycle) {
                $this->logLifecycleEvent('STOP');
            }
        }

        if ($this->systemLogOpened) {
            $this->systemLogOpened = false;
            \closelog();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getParams(): array
    {
        return $this->params;
    }
}
