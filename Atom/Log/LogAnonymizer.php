<?php

declare(strict_types=1);

namespace Atom\Log;

use SensitiveParameter;
use Stringable;
use Throwable;

/**
 * Stateless, memory-safe (`O(1)`) log anonymizer & path normalizer preparing logs for AI agents
 * and external diagnostics without exposing server paths, usernames, IPs, emails, or secrets.
 */
final readonly class LogAnonymizer
{
    private const array REDACT_KEYS = [
        'password',
        'passwd',
        'pwd',
        'secret',
        'token',
        'api_key',
        'apikey',
        'private_key',
        'authorization',
        'auth',
        'cookie',
        'set_cookie',
        'session',
        'session_id',
        'phpsessid',
        'dsn',
        'credit_card',
        'card_number',
        'cvv',
        'cvc',
        'ssn',
        'pesel',
        'nip',
    ];

    private const array PSEUDONYM_KEYS = [
        'ip',
        'client_ip',
        'remote_addr',
        'x_forwarded_for',
        'email',
        'user_email',
        'mail',
        'username',
        'user',
        'system_user',
        'host',
        'hostname',
        'server_name',
        'phone',
    ];

    private const array PATH_KEYS = [
        'file',
        'path',
        'filepath',
        'script',
        'script_filename',
        'document_root',
        'dir',
        'directory',
    ];

    private string $normalizedRootSlash;
    private string $normalizedRootLower;
    private string $hmacKey;

    public function __construct(
        string $projectRoot,
        #[SensitiveParameter]
        string $salt = 'atom-agent-log-salt',
        public bool $relativePaths = true,
        public bool $anonymizeSensitive = true,
    ) {
        $resolved = $projectRoot !== '' ? (\realpath($projectRoot) ?: $projectRoot) : '';
        $cleanSlash = \rtrim(\str_replace('\\', '/', $resolved), '/');
        $this->normalizedRootSlash = $cleanSlash !== '' ? $cleanSlash . '/' : '';
        $this->normalizedRootLower = \strtolower($this->normalizedRootSlash);
        $this->hmacKey = \hash_hkdf('sha256', $salt !== '' ? $salt : 'atom-agent-log-salt', 32, 'atom-log-anonymizer-v1');
    }

    /**
     * Converts an absolute path inside the project root into a clean relative forward-slash path
     * (`Atom/Atom.php`), and rewrites external OS paths to `[external]/<basename>`.
     */
    public function normalizePath(string $path): string
    {
        $trimmed = \trim($path);
        if ($trimmed === '' || $trimmed === 'null' || $trimmed === '[unknown]') {
            return $trimmed;
        }

        if (!$this->relativePaths) {
            return $trimmed;
        }

        $unified = \str_replace('\\', '/', $trimmed);

        if ($this->normalizedRootSlash !== '') {
            if (\str_starts_with(\strtolower($unified), $this->normalizedRootLower)) {
                $relative = \substr($unified, \strlen($this->normalizedRootSlash));
                return $relative !== '' ? $relative : '.';
            }
        }

        // External Windows drive path (`C:/...`), UNC path (`//server/share/...`), or Unix absolute path (`/...`)
        if (
            \preg_match('/^[a-zA-Z]:\//', $unified) === 1
            || \str_starts_with($unified, '//')
            || \str_starts_with($unified, '/')
        ) {
            $base = \basename($unified);
            return $base !== '' && $base !== '/' ? '[external]/' . $base : '[external]';
        }

        return $unified;
    }

    /**
     * Anonymizes free-form text (messages, stack snippets, SQL/DSN errors) by normalizing project paths
     * and pseudonymizing/redacting IPs, emails, tokens, DSN credentials, and OS paths.
     */
    public function sanitizeText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $output = $text;

        if ($this->anonymizeSensitive) {
            // Redact URI / DSN credentials (`mysql://user:pass@host`, `redis://:secret@host`, `https://user:pass@host`) BEFORE path normalization
            $output = \preg_replace(
                '/\b([a-zA-Z][a-zA-Z0-9+.\-]*:\/\/)([^\/\s:@]*):([^\/\s@]+)@/i',
                '$1[REDACTED_USER]:[REDACTED_SECRET]@',
                $output,
            ) ?? $output;

            // Redact Bearer / Basic / API key / JWT tokens
            $output = \preg_replace(
                '/\b(Bearer|Basic)\s+[A-Za-z0-9\-._~+\/]+=*/i',
                '$1 [REDACTED_TOKEN]',
                $output,
            ) ?? $output;

            $output = \preg_replace(
                '/\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\b/',
                '[REDACTED_JWT]',
                $output,
            ) ?? $output;

            $output = \preg_replace(
                '/\b(?:sk|pk|rk|ghp|gho|glpat|xoxb|xoxp)_[A-Za-z0-9_\-]{12,}\b/',
                '[REDACTED_API_KEY]',
                $output,
            ) ?? $output;

            // Pseudonymize email addresses deterministically (`email#a1b2c3d4`)
            $output = \preg_replace_callback(
                '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/',
                fn(array $m): string => $this->pseudonymize('email', \strtolower($m[0])),
                $output,
            ) ?? $output;

            // Pseudonymize IPv4 addresses (`ip#a1b2c3d4`)
            $output = \preg_replace_callback(
                '/\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b/',
                fn(array $m): string => $this->anonymizeIp($m[0]),
                $output,
            ) ?? $output;
        }

        if ($this->relativePaths && $this->normalizedRootSlash !== '') {
            $nativeRoot = \str_replace('/', '\\', $this->normalizedRootSlash);
            $escapedNative = \str_replace('\\', '\\\\', $nativeRoot);

            $output = \str_ireplace(
                [$escapedNative, $nativeRoot, $this->normalizedRootSlash],
                ['', '', ''],
                $output,
            );

            // Normalize backslashes in relative PHP/project file references (`Atom\HttpFoundation\Request.php` -> `Atom/HttpFoundation/Request.php`)
            $output = \preg_replace_callback(
                '/\b([A-Za-z0-9_\-]+(?:\\\\[A-Za-z0-9_\-.]+)+\.(?:php|sql|json|html|js|css|log|t4log))\b/',
                static fn(array $m): string => \str_replace('\\', '/', $m[1]),
                $output,
            ) ?? $output;

            // Mask remaining external Windows drive paths (`C:\Users\...\file.php` or `C:/.../file.php` — excluding URI schemes `://`) and UNC paths (`\\host\share\...`)
            $output = \preg_replace_callback(
                '/(?:(?<![a-zA-Z0-9_])[a-zA-Z]:(?:\\\\|\/(?!\/))|\\\\\\\\[a-zA-Z0-9._\-]+[\/\\\\])[a-zA-Z0-9._\-\/\\\\]+/',
                static fn(array $m): string => '[external]/' . \basename(\str_replace('\\', '/', $m[0])),
                $output,
            ) ?? $output;

            // Mask remaining external Unix system paths (`/usr/...`, `/var/...`, `/home/...`, `/etc/...`, `/opt/...`, `/tmp/...`)
            $output = \preg_replace_callback(
                '/(?<![a-zA-Z0-9_:])\/(?:usr|var|home|root|etc|opt|tmp|private|Users|Volumes)\/[a-zA-Z0-9._\-\/]+/',
                static fn(array $m): string => '[external]/' . \basename($m[0]),
                $output,
            ) ?? $output;
        }

        return $output;
    }

    /**
     * Anonymizes an IP address into a deterministic correlation tag (`ip#<10-hex>`) so multi-request
     * incidents from the same client remain correlatable by an agent without exposing real IP addresses.
     */
    public function anonymizeIp(string $ip): string
    {
        $trimmed = \trim($ip);
        if ($trimmed === '') {
            return 'ip#unknown';
        }

        if (!$this->anonymizeSensitive) {
            return $trimmed;
        }

        if ($trimmed === '127.0.0.1' || $trimmed === '::1') {
            return 'ip#loopback';
        }

        if (\filter_var($trimmed, \FILTER_VALIDATE_IP) === false) {
            return $this->sanitizeText($trimmed);
        }

        return $this->pseudonymize('ip', $trimmed);
    }

    /**
     * Produces a deterministic 10-hex HMAC pseudonym (`<prefix>#<hash>`) safe for agent correlation.
     */
    public function pseudonymize(string $prefix, string $rawValue): string
    {
        if (!$this->anonymizeSensitive) {
            return $rawValue;
        }

        $digest = \substr(\hash_hmac('sha256', $prefix . '|' . $rawValue, $this->hmacKey), 0, 10);

        return $prefix . '#' . $digest;
    }

    /**
     * Recursively sanitizes a structured context array (`O(1)` bounded depth) with relative paths,
     * secret redaction, and deterministic pseudonymization.
     *
     * @param array<int|string, mixed> $context
     * @return array<int|string, mixed>
     */
    public function sanitizeContext(array $context, int $depth = 0): array
    {
        if ($depth >= 6) {
            return ['_truncated' => true];
        }

        $clean = [];
        foreach ($context as $key => $value) {
            $keyStr = \strtolower((string) $key);

            if ($this->matchesAnyToken($keyStr, self::REDACT_KEYS)) {
                $clean[$key] = '[REDACTED]';
                continue;
            }

            if ($this->anonymizeSensitive && $this->matchesAnyToken($keyStr, self::PSEUDONYM_KEYS)) {
                if (\is_scalar($value) || $value instanceof Stringable) {
                    $strVal = (string) $value;
                    $clean[$key] = \str_contains($keyStr, 'ip') || \str_contains($keyStr, 'addr')
                        ? $this->anonymizeIp($strVal)
                        : $this->pseudonymize($this->classifyPseudonymPrefix($keyStr), $strVal);
                    continue;
                }
            }

            if ($this->matchesAnyToken($keyStr, self::PATH_KEYS) && (\is_string($value) || $value instanceof Stringable)) {
                $clean[$key] = $this->normalizePath((string) $value);
                continue;
            }

            $clean[$key] = $this->sanitizeValue($value, $depth + 1);
        }

        return $clean;
    }

    private function sanitizeValue(mixed $value, int $depth): mixed
    {
        if ($value === null || \is_bool($value) || \is_int($value) || \is_float($value)) {
            return $value;
        }

        if (\is_string($value)) {
            return $this->sanitizeText($value);
        }

        if ($value instanceof Throwable) {
            return [
                'exception' => $value::class,
                'message' => $this->sanitizeText($value->getMessage()),
                'file' => $this->normalizePath($value->getFile()),
                'line' => $value->getLine(),
                'code' => $value->getCode(),
            ];
        }

        if ($value instanceof Stringable) {
            return $this->sanitizeText((string) $value);
        }

        if (\is_array($value)) {
            return $this->sanitizeContext($value, $depth);
        }

        if (\is_object($value)) {
            return ['object' => $value::class];
        }

        return '[' . \get_debug_type($value) . ']';
    }

    /**
     * @param list<string> $tokens
     */
    private function matchesAnyToken(string $lowerKey, array $tokens): bool
    {
        return \array_any(
            $tokens,
            static fn(string $token): bool => $lowerKey === $token || \str_contains($lowerKey, $token),
        );
    }

    private function classifyPseudonymPrefix(string $lowerKey): string
    {
        return match (true) {
            \str_contains($lowerKey, 'mail') => 'email',
            \str_contains($lowerKey, 'host') || \str_contains($lowerKey, 'server') => 'host',
            \str_contains($lowerKey, 'phone') => 'phone',
            default => 'user',
        };
    }
}
