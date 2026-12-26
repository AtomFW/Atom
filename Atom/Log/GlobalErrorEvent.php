<?php

declare(strict_types=1);

namespace Atom\Log;

use Stringable;
use Throwable;

/**
 * Immutable, memory-bounded global error descriptor emitted by `T4LOG`.
 *
 * Intentionally stores only scalar values, bounded stack frame strings, and redacted context
 * (never retaining live `Throwable` object graphs or call arguments) to guarantee `O(1)` RAM usage
 * in long-running Swoole / OpenSwoole / FrankenPHP workers.
 */
final readonly class GlobalErrorEvent
{
    public const string KIND_EXCEPTION = 'exception';
    public const string KIND_PHP_ERROR = 'php_error';
    public const string KIND_FATAL_SHUTDOWN = 'fatal_shutdown';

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

    /**
     * @param int $priority Own level of Atom (`T4LOG::PRIORITY_*`)
     * @param int $severity Severity of PHP (`\E_*`), 0 for exceptions
     * @param list<string> $frames Bounded scalar stack trace summary (`file:line class::function`)
     * @param array<string, mixed> $context Sanitized & size-bounded metadata
     */
    public function __construct(
        public string $kind,
        public int $priority,
        public int $severity,
        public string $exceptionClass,
        public int|string $code,
        public string $message,
        public string $file,
        public int $line,
        public string $occurredAt,
        public string $source = 'uncaught',
        public array $frames = [],
        public array $context = [],
    ) {}

    /**
     * Builds a lightweight `GlobalErrorEvent` from any `Throwable` without retaining `$throwable` in memory.
     *
     * @param array<string, mixed> $context
     */
    public static function fromThrowable(
        Throwable $throwable,
        int $priority = T4LOG::PRIORITY_CRIT,
        string $source = 'uncaught',
        array $context = [],
        int $maxFrames = 12,
        int $maxStringBytes = 1024,
    ): self {
        $frameLimit = \clamp($maxFrames, 1, 64);
        $strLimit = \clamp($maxStringBytes, 64, 16_384);

        $rawTrace = $throwable->getTrace();
        $frames = [];
        $count = \min(\count($rawTrace), $frameLimit);

        for ($i = 0; $i < $count; $i++) {
            $frame = $rawTrace[$i];
            $fFile = (string) ($frame['file'] ?? '[internal]');
            $fLine = (int) ($frame['line'] ?? 0);
            $fClass = (string) ($frame['class'] ?? '');
            $fType = (string) ($frame['type'] ?? '');
            $fFunc = (string) ($frame['function'] ?? '{main}');
            $frames[] = \sprintf('%s:%d %s%s%s()', $fFile, $fLine, $fClass, $fType, $fFunc);
        }

        $previous = $throwable->getPrevious();
        if ($previous !== null) {
            $context['previous_exception'] = \sprintf(
                '%s: %s (%s:%d)',
                $previous::class,
                self::truncate($previous->getMessage(), 256),
                $previous->getFile(),
                $previous->getLine(),
            );
        }

        $rawCode = $throwable->getCode();
        $normalizedCode = \is_int($rawCode) || \is_string($rawCode) ? $rawCode : (string) $rawCode;

        return new self(
            kind: self::KIND_EXCEPTION,
            priority: $priority,
            severity: 0,
            exceptionClass: $throwable::class,
            code: $normalizedCode,
            message: self::truncate($throwable->getMessage(), $strLimit),
            file: $throwable->getFile(),
            line: $throwable->getLine(),
            occurredAt: \gmdate(\DATE_ATOM),
            source: $source,
            frames: $frames,
            context: self::sanitizeContext($context, $strLimit),
        );
    }

    /**
     * Builds a lightweight `GlobalErrorEvent` from a PHP runtime error or fatal shutdown record.
     *
     * @param array<string, mixed> $context
     */
    public static function fromPhpError(
        int $severity,
        string $message,
        string $file,
        int $line,
        int $priority,
        string $kind = self::KIND_PHP_ERROR,
        string $source = 'php_error',
        array $context = [],
        int $maxFrames = 8,
        int $maxStringBytes = 1024,
    ): self {
        $frameLimit = \clamp($maxFrames, 0, 32);
        $strLimit = \clamp($maxStringBytes, 64, 16_384);
        $frames = [];

        if ($kind !== self::KIND_FATAL_SHUTDOWN && $frameLimit > 0) {
            $bt = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, $frameLimit + 3);
            foreach (\array_slice($bt, 2, $frameLimit) as $frame) {
                $fFile = (string) ($frame['file'] ?? '[internal]');
                $fLine = (int) ($frame['line'] ?? 0);
                $fClass = (string) ($frame['class'] ?? '');
                $fType = (string) ($frame['type'] ?? '');
                $fFunc = (string) ($frame['function'] ?? '{main}');
                $frames[] = \sprintf('%s:%d %s%s%s()', $fFile, $fLine, $fClass, $fType, $fFunc);
            }
        }

        return new self(
            kind: $kind,
            priority: $priority,
            severity: $severity,
            exceptionClass: self::severityLabel($severity),
            code: $severity,
            message: self::truncate($message, $strLimit),
            file: $file,
            line: $line,
            occurredAt: \gmdate(\DATE_ATOM),
            source: $source,
            frames: $frames,
            context: self::sanitizeContext($context, $strLimit),
        );
    }

    public static function severityLabel(int $severity): string
    {
        return match ($severity) {
            \E_ERROR => 'E_ERROR',
            \E_WARNING => 'E_WARNING',
            \E_PARSE => 'E_PARSE',
            \E_NOTICE => 'E_NOTICE',
            \E_CORE_ERROR => 'E_CORE_ERROR',
            \E_CORE_WARNING => 'E_CORE_WARNING',
            \E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            \E_COMPILE_WARNING => 'E_COMPILE_WARNING',
            \E_USER_ERROR => 'E_USER_ERROR',
            \E_USER_WARNING => 'E_USER_WARNING',
            \E_USER_NOTICE => 'E_USER_NOTICE',
            \E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            \E_DEPRECATED => 'E_DEPRECATED',
            \E_USER_DEPRECATED => 'E_USER_DEPRECATED',
            default => 'PHP_ERROR_' . $severity,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'level' => T4LOG::LEVEL_NAMES[$this->priority] ?? T4LOG::LEVEL_NAMES[T4LOG::PRIORITY_NORMAL],
            'priority' => $this->priority,
            'severity' => $this->severity,
            'exception_class' => $this->exceptionClass,
            'code' => $this->code,
            'message' => $this->message,
            'file' => $this->file,
            'line' => $this->line,
            'occurred_at' => $this->occurredAt,
            'source' => $this->source,
            'frames' => $this->frames,
            'context' => $this->context,
        ];
    }

    /**
     * Produces a redacted, depth-bounded, scalar-safe array so context payloads cannot retain objects or bloat RAM.
     *
     * @param array<int|string, mixed> $context
     * @return array<string, mixed>
     */
    public static function sanitizeContext(array $context, int $maxStringBytes = 1024, int $depth = 0): array
    {
        if ($depth > 3 || $context === []) {
            return [];
        }

        $clean = [];
        $count = 0;

        foreach ($context as $key => $val) {
            if ($count >= 32) {
                $clean['_truncated_keys'] = true;
                break;
            }
            $count++;

            $strKey = (string) $key;
            $lowKey = \strtolower($strKey);
            $isSensitive = \array_any(
                self::SENSITIVE_TOKENS,
                static fn(string $token): bool => \str_contains($lowKey, $token),
            );

            if ($isSensitive) {
                $clean[$strKey] = '[REDACTED]';
                continue;
            }

            if ($val === null || \is_bool($val) || \is_int($val) || \is_float($val)) {
                $clean[$strKey] = $val;
            } elseif (\is_string($val)) {
                $clean[$strKey] = self::truncate($val, $maxStringBytes);
            } elseif ($val instanceof Stringable) {
                $clean[$strKey] = self::truncate((string) $val, $maxStringBytes);
            } elseif (\is_array($val)) {
                $clean[$strKey] = self::sanitizeContext($val, $maxStringBytes, $depth + 1);
            } elseif (\is_object($val)) {
                $clean[$strKey] = '[object ' . $val::class . ']';
            } else {
                $clean[$strKey] = '[' . \get_debug_type($val) . ']';
            }
        }

        return $clean;
    }

    /**
     * Shortens a text of an event and hides the secrets written in it.
     */
    public static function truncate(string $text, int $maxBytes): string
    {
        $text = LogSecretMask::clean($text);
        if (\strlen($text) <= $maxBytes) {
            return $text;
        }

        return \substr($text, 0, $maxBytes) . '...[truncated]';
    }
}
