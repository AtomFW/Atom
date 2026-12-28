<?php

declare(strict_types=1);

namespace Atom\Log;

use Atom\Config\Settings;
use Atom\Security\LocalSalt;
use SensitiveParameter;
use Stringable;
use Throwable;

/**
 * Stateless, memory-safe (`O(1)`) log anonymizer & path normalizer preparing logs for AI agents
 * and external diagnostics without exposing server paths, database names, DB passwords, DB IPs/hosts,
 * usernames, client IPs, emails, or secrets.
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
        'server_addr',
        'db_ip',
        'db_host',
        'mysql_host',
        'redis_host',
        'dbname',
        'database',
        'db_name',
        'db_database',
        'db_schema',
        'email',
        'user_email',
        'mail',
        'username',
        'user',
        'db_user',
        'db_username',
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

    private const array SYSTEM_SQL_SCHEMAS = [
        'information_schema',
        'performance_schema',
    ];

    private string $normalizedRootSlash;
    private string $normalizedRootLower;
    /** Empty when the salt is the one drawn by this installation. */
    private string $hmacKey;

    /** @var list<string> */
    private array $knownDbNames;

    /** @var list<string> */
    private array $knownDbHosts;

    /** @var list<string> */
    private array $knownSecrets;

    /**
     * @param string $salt Empty means the one drawn by this installation
     * @param list<string> $knownDbNames Configured database names to pseudonymize (`db#<hash>`)
     * @param list<string> $knownDbHosts Configured database hosts/IPs to anonymize (`ip#<hash>` / `host#<hash>`)
     * @param list<string> $knownSecrets Configured database/cache passwords to redact (`[REDACTED_SECRET]`)
     */
    public function __construct(
        string $projectRoot,
        #[SensitiveParameter]
        string $salt = '',
        public bool $relativePaths = true,
        public bool $anonymizeSensitive = true,
        array $knownDbNames = [],
        array $knownDbHosts = [],
        #[SensitiveParameter]
        array $knownSecrets = [],
    ) {
        $resolved = $projectRoot !== '' ? (\realpath($projectRoot) ?: $projectRoot) : '';
        $cleanSlash = \rtrim(\str_replace('\\', '/', $resolved), '/');
        $this->normalizedRootSlash = $cleanSlash !== '' ? $cleanSlash . '/' : '';
        $this->normalizedRootLower = \strtolower($this->normalizedRootSlash);
        $this->hmacKey = $salt !== '' ? self::keyOf($salt) : '';

        $this->knownDbNames = self::normalizeDistinctList($knownDbNames);
        $this->knownDbHosts = self::normalizeDistinctList($knownDbHosts);
        $this->knownSecrets = self::normalizeDistinctList($knownSecrets, trimValues: false);
    }

    /**
     * Extracts configured database names, hosts/IPs, and non-empty passwords from an Atom `database`
     * configuration array so `T4LOG` and `LogStream` can scrub them even in unstructured errors.
     *
     * @param array<string, mixed> $dbConfig
     * @return array{dbNames: list<string>, dbHosts: list<string>, secrets: list<string>}
     */
    public static function extractDatabaseTargets(#[SensitiveParameter] array $dbConfig): array
    {
        $dbNames = [];
        $dbHosts = [];
        $secrets = [];

        $collectFromConnection = static function (array $conn) use (&$dbNames, &$dbHosts, &$secrets): void {
            foreach (['dbname', 'database'] as $dbKey) {
                $val = $conn[$dbKey] ?? null;
                if (\is_string($val) && \trim($val) !== '') {
                    $dbNames[] = \trim($val);
                }
            }

            $host = $conn['host'] ?? null;
            if (\is_string($host) && \trim($host) !== '') {
                $dbHosts[] = \trim($host);
            }

            $pwd = $conn['password'] ?? null;
            if (\is_string($pwd) && $pwd !== '') {
                $secrets[] = $pwd;
            }

            $dsn = $conn['dsn'] ?? null;
            if (\is_string($dsn) && $dsn !== '') {
                if (\preg_match('/\bdbname=([^;\s]+)/i', $dsn, $dm) === 1 && \trim($dm[1]) !== '') {
                    $dbNames[] = \trim($dm[1]);
                }
                if (\preg_match('/\bhost=([^;\s]+)/i', $dsn, $hm) === 1 && \trim($hm[1]) !== '') {
                    $dbHosts[] = \trim($hm[1]);
                }
                if (\preg_match('/\bpassword=([^;\s]+)/i', $dsn, $pm) === 1) {
                    $secrets[] = $pm[1];
                }
            }
        };

        if (\is_array($dbConfig['driver'] ?? null)) {
            $collectFromConnection($dbConfig['driver']);
        }

        if (\is_array($dbConfig['choices'] ?? null)) {
            foreach ($dbConfig['choices'] as $choice) {
                if (\is_array($choice)) {
                    $collectFromConnection($choice);
                }
            }
        }

        $redisDefault = Settings::of($dbConfig)->section('redis')->all()['default'] ?? null;
        if (\is_array($redisDefault)) {
            if (\is_string($redisDefault['host'] ?? null) && \trim($redisDefault['host']) !== '') {
                $dbHosts[] = \trim($redisDefault['host']);
            }
            if (\is_string($redisDefault['password'] ?? null) && $redisDefault['password'] !== '') {
                $secrets[] = $redisDefault['password'];
            }
        }

        return [
            'dbNames' => self::normalizeDistinctList($dbNames),
            'dbHosts' => self::normalizeDistinctList($dbHosts),
            'secrets' => self::normalizeDistinctList($secrets, trimValues: false),
        ];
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
     * Anonymizes free-form text (messages, stack snippets, MySQL/PDO/SQL/DSN errors) by normalizing
     * project paths and pseudonymizing/redacting DB names, DB passwords, DB hosts/IPs, client IPs,
     * emails, tokens, DSN credentials, and OS paths.
     */
    public function sanitizeText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $output = $text;

        // 1. Strip project root prefix first so project directory names matching DB_DATABASE (e.g. `newatom`)
        //    never interfere with relative path resolution (`\\timonix\newatom\Atom\Atom.php` -> `Atom/Atom.php`).
        if ($this->relativePaths && $this->normalizedRootSlash !== '') {
            $nativeRoot = \str_replace('/', '\\', $this->normalizedRootSlash);
            $escapedNative = \str_replace('\\', '\\\\', $nativeRoot);

            $output = \str_ireplace(
                [$escapedNative, $nativeRoot, $this->normalizedRootSlash],
                ['', '', ''],
                $output,
            );
        }

        if ($this->anonymizeSensitive) {
            // 2. Scrub any explicitly configured non-empty DB/Redis passwords first
            if ($this->knownSecrets !== []) {
                $output = \str_replace(
                    $this->knownSecrets,
                    \array_fill(0, \count($this->knownSecrets), '[REDACTED_SECRET]'),
                    $output,
                );
            }

            // 3. Database & cache URI DSNs (`mysql://user:pass@host:3306/dbname`, `redis://:secret@10.0.0.5:6379/0`, etc.)
            $output = \preg_replace_callback(
                '/\b((?:mysql|mariadb|mysqli|pgsql|postgres(?:ql)?|sqlsrv|mssql|oci|mongodb(?:\+srv)?|rediss?|amqps?):\/\/)(?:([^\/\s:@?#"\\\']*)(?::([^\/\s@?#"\\\']*))?@)?(\[[0-9a-fA-F:#]+\]|[A-Za-z0-9.\-_#]+)(:\d+)?(\/[A-Za-z0-9_\-.#]+)?/i',
                function (array $m): string {
                    $scheme = $m[1];
                    $hasUserPart = $m[2] !== '' || $m[3] !== '' || \str_contains($m[0], '@');
                    $authPart = '';
                    if ($hasUserPart) {
                        $rawUser = $m[2];
                        $hasPass = \str_contains(\substr($m[0], \strlen($scheme)), ':') && \strpos($m[0], '@') !== false;
                        $userToken = $rawUser === ''
                            ? ''
                            : (\str_starts_with($rawUser, '[REDACTED') ? $rawUser : '[REDACTED_USER]');
                        $authPart = $hasPass && $m[3] !== ''
                            ? $userToken . ':[REDACTED_SECRET]@'
                            : ($userToken !== '' ? $userToken . '@' : '');
                    }

                    $hostToken = $this->anonymizeHostOrIp($m[4]);
                    $portPart = $m[5] ?? '';
                    $pathPart = $m[6] ?? '';
                    if ($pathPart !== '' && $pathPart !== '/') {
                        $rawDbSeg = \substr($pathPart, 1);
                        $isRedisNumericDb = \stripos($scheme, 'redis') === 0 && \ctype_digit($rawDbSeg);
                        $pathPart = $isRedisNumericDb ? $pathPart : ('/' . $this->anonymizeDbName($rawDbSeg));
                    }

                    return $scheme . $authPart . $hostToken . $portPart . $pathPart;
                },
                $output,
            ) ?? $output;

            // Generic URI credentials (`https://user:pass@host`, `ftp://user:pass@host`)
            $output = \preg_replace(
                '/\b([a-zA-Z][a-zA-Z0-9+.\-]*:\/\/)([^\/\s:@]*):([^\/\s@]+)@/i',
                '$1[REDACTED_USER]:[REDACTED_SECRET]@',
                $output,
            ) ?? $output;

            // 4. Unredacted PDO / MySQLi constructor calls in stack traces:
            //    `PDO->__construct('mysql:host=...;dbname=...', 'user', 'secret')`
            $output = \preg_replace_callback(
                '/\b(PDO(?:->|::)__construct\s*\(\s*)([\'"])(.*?)\2(\s*,\s*)([\'"])(.*?)\5(\s*,\s*)([\'"])(.*?)\8/s',
                fn(array $m): string => $m[1]
                    . $m[2] . $this->sanitizePdoDsn($m[3]) . $m[2]
                    . $m[4] . $m[5] . ($m[6] !== '' ? $this->pseudonymize('user', $m[6]) : '') . $m[5]
                    . $m[7] . $m[8] . '[REDACTED_SECRET]' . $m[8],
                $output,
            ) ?? $output;

            //    `mysqli_connect('host', 'user', 'secret', 'dbname')` / `mysqli->__construct(...)`
            $output = \preg_replace_callback(
                '/\b((?:mysqli_connect|mysqli_real_connect|mysqli(?:->|::)__construct)\s*\(\s*)([\'"])(.*?)\2(\s*,\s*)([\'"])(.*?)\5(\s*,\s*)([\'"])(.*?)\8(?:(\s*,\s*)([\'"])(.*?)\11)?/s',
                fn(array $m): string => $m[1]
                    . $m[2] . $this->anonymizeHostOrIp($m[3]) . $m[2]
                    . $m[4] . $m[5] . ($m[6] !== '' ? $this->pseudonymize('user', $m[6]) : '') . $m[5]
                    . $m[7] . $m[8] . '[REDACTED_SECRET]' . $m[8]
                    . (isset($m[12]) && $m[12] !== ''
                        ? ($m[10] . $m[11] . $this->anonymizeDbName($m[12]) . $m[11])
                        : (($m[10] ?? '') . ($m[11] ?? '') . ($m[11] ?? ''))),
                $output,
            ) ?? $output;

            // 5. Semicolon PDO DSN strings (`mysql:host=10.0.0.5;port=3306;dbname=newatom;user=root;password=secret`)
            $output = \preg_replace_callback(
                '/\b(?:mysql|mariadb|pgsql|sqlsrv|oci|dblib):[A-Za-z0-9_]+=[^\s\'"`,)]+/i',
                fn(array $m): string => $this->sanitizePdoDsn($m[0]),
                $output,
            ) ?? $output;

            // 6. Standalone key=value & JSON DB password / DB name / DB host fields & SQL `IDENTIFIED BY`
            $output = \preg_replace(
                '/\bIDENTIFIED\s+BY\s+(?:PASSWORD\s+)?(\'(?:\'\'|\\\\\'|[^\'])*\'|"(?:""|\\\\"|[^"])*")/i',
                "IDENTIFIED BY '[REDACTED_SECRET]'",
                $output,
            ) ?? $output;

            $output = \preg_replace_callback(
                '/("(?:db_password|db_pass|mysql_pwd|mysql_root_password|password|passwd|pwd)"\s*:\s*")([^"\\\\]*(?:\\\\.[^"\\\\]*)*)(")/i',
                static fn(array $m): string => \str_starts_with($m[2], '[REDACTED')
                    ? $m[0]
                    : ($m[1] . '[REDACTED_SECRET]' . $m[3]),
                $output,
            ) ?? $output;

            $output = \preg_replace_callback(
                '/(?<=^|[\s;,(])(--password|(?:db_password|db_pass|mysql_pwd|mysql_root_password|password|passwd|pwd))\s*=\s*(\'[^\']*\'|"[^"]*"|[^\s;,\'")\]\}]+)/i',
                static fn(array $m): string => \str_contains($m[2], '[REDACTED')
                    ? $m[0]
                    : ($m[1] . '=[REDACTED_SECRET]'),
                $output,
            ) ?? $output;

            $output = \preg_replace_callback(
                '/("(?:dbname|db_database|db_name|db_schema)"\s*:\s*")([A-Za-z0-9_\-.#$]+)(")/i',
                fn(array $m): string => $m[1] . $this->anonymizeDbName($m[2]) . $m[3],
                $output,
            ) ?? $output;

            $output = \preg_replace_callback(
                '/\b(dbname|db_database|db_name|db_schema)\s*=\s*([\'"]?)([A-Za-z0-9_\-.#$]+)\2/i',
                fn(array $m): string => $m[1] . '=' . $m[2] . $this->anonymizeDbName($m[3]) . $m[2],
                $output,
            ) ?? $output;

            $output = \preg_replace_callback(
                '/\b(db_host|mysql_host|db_ip)\s*=\s*([\'"]?)(\[[0-9a-fA-F:#]+\]|[A-Za-z0-9.\-_#:]+)\2/i',
                fn(array $m): string => $m[1] . '=' . $m[2] . $this->anonymizeHostOrIp($m[3]) . $m[2],
                $output,
            ) ?? $output;

            // 7. MySQL / MariaDB Error Patterns:
            //    7a. `Access denied for user 'user'@'host_or_ip'` / `command denied to user 'user'@'host_or_ip'`
            $output = \preg_replace_callback(
                '/\b((?:Access|command)\s+denied\s+(?:for|to)\s+user\s+)([\'"`])([^\'"`]*)\2@([\'"`])([^\'"`]+)\4/i',
                fn(array $m): string => $m[1]
                    . $m[2] . ($m[3] !== '' ? $this->pseudonymize('user', $m[3]) : 'anonymous') . $m[2]
                    . '@'
                    . $m[4] . $this->anonymizeHostOrIp($m[5]) . $m[4],
                $output,
            ) ?? $output;

            //    7b. Explicit selected/target database names in MySQL/SQL errors:
            //        `Unknown database 'db'`, `to database 'db'`, `Can't create database 'db'`, `Can't drop database 'db'`, `Database 'db'`
            $output = \preg_replace_callback(
                '/\b(Unknown\s+database|to\s+database|Can\'t\s+(?:create|drop)\s+database|Database|Schema)\s+([\'"`])([A-Za-z0-9_\-.#$]+)\2/i',
                fn(array $m): string => $m[1] . ' ' . $m[2] . $this->anonymizeDbName($m[3]) . $m[2],
                $output,
            ) ?? $output;

            //        `CREATE DATABASE [IF NOT EXISTS] db`, `DROP DATABASE [IF EXISTS] db`, ``USE `db` ``
            $output = \preg_replace_callback(
                '/\b((?:CREATE|DROP|ALTER)\s+(?:DATABASE|SCHEMA)(?:\s+IF\s+(?:NOT\s+)?EXISTS)?)\s+([`\'"]?)([A-Za-z0-9_\-#$]+)\2/i',
                fn(array $m): string => $m[1] . ' ' . $m[2] . $this->anonymizeDbName($m[3]) . $m[2],
                $output,
            ) ?? $output;

            $output = \preg_replace_callback(
                '/\b(USE)\s+(`|\')([A-Za-z0-9_\-#$]+)\2/i',
                fn(array $m): string => $m[1] . ' ' . $m[2] . $this->anonymizeDbName($m[3]) . $m[2],
                $output,
            ) ?? $output;

            //    7c. Schema-qualified table references in MySQL errors & SQL statements:
            //        e.g. ``foreign key constraint fails (`newatom_test`.`#sql-1bfc_b`, ...``
            //             ``REFERENCES `newatom_test`.`servers` ``
            //             ``Table 'newatom_test.users' doesn't exist``
            //             ``for table 'newatom_test.users'`` / ``Can't create table `newatom_test`.`users` ``
            $output = \preg_replace_callback(
                '/\b(foreign\s+key\s+constraint\s+fails\s*\(\s*|REFERENCES\s+|(?:for|into|from|update|join)\s+table\s+|Can\'t\s+create\s+table\s+|Table\s+|View\s+)`([A-Za-z0-9_\-#$]+)`\.`([A-Za-z0-9_\-#$]+)`/i',
                fn(array $m): string => $m[1] . '`' . $this->anonymizeDbName($m[2]) . '`.`' . $m[3] . '`',
                $output,
            ) ?? $output;

            //        SQL DML/DDL qualified ``INTO `db`.`table` ``, ``FROM `db`.`table` ``, ``ALTER TABLE `db`.`table` ``
            $output = \preg_replace_callback(
                '/\b(INTO|FROM|UPDATE|JOIN|(?:CREATE|ALTER|DROP|TRUNCATE)\s+TABLE(?:\s+IF\s+(?:NOT\s+)?EXISTS)?)\s+`([A-Za-z0-9_\-#$]+)`\.`([A-Za-z0-9_\-#$]+)`/i',
                fn(array $m): string => $m[1] . ' `' . $this->anonymizeDbName($m[2]) . '`.`' . $m[3] . '`',
                $output,
            ) ?? $output;

            //        Single-quoted `'db.table'` in MySQL errors: `Table 'newatom.users' doesn't exist`, `for table 'newatom.users'`
            $output = \preg_replace_callback(
                '/\b(Table|View|for\s+table|PROCEDURE|FUNCTION)\s+([\'"`])([A-Za-z0-9_\-#$]+)\.([A-Za-z0-9_\-#$]+)\2/i',
                fn(array $m): string => $m[1] . ' ' . $m[2] . $this->anonymizeDbName($m[3]) . '.' . $m[4] . $m[2],
                $output,
            ) ?? $output;

            //        InnoDB internal `./dbname/table` paths in MySQL errors (`Error on rename of './newatom/users'`)
            $output = \preg_replace_callback(
                '/(\'|\")\.\/([A-Za-z0-9_\-#$]+)\/([A-Za-z0-9_\-#$.]+)\1/',
                fn(array $m): string => $m[1] . './' . $this->anonymizeDbName($m[2]) . '/' . $m[3] . $m[1],
                $output,
            ) ?? $output;

            //    7d. MySQL server host / IP in connection errors:
            //        `Can't connect to MySQL server on '10.20.30.40:3306'`, `Unknown MySQL server host 'db.local'`,
            //        `Host '10.20.30.40' is not allowed to connect` / `is blocked`
            $output = \preg_replace_callback(
                '/\b(Can\'t\s+connect\s+to\s+(?:local\s+)?MySQL\s+server\s+on|Unknown\s+MySQL\s+server\s+host)\s+([\'"])([^\'"]+)\2/i',
                fn(array $m): string => $m[1] . ' ' . $m[2] . $this->anonymizeHostOrIp($m[3]) . $m[2],
                $output,
            ) ?? $output;

            $output = \preg_replace_callback(
                '/\b(Host)\s+([\'"])([^\'"]+)\2(\s+is\s+(?:not\s+allowed\s+to\s+connect|blocked\s+because))/i',
                fn(array $m): string => $m[1] . ' ' . $m[2] . $this->anonymizeHostOrIp($m[3]) . $m[2] . $m[4],
                $output,
            ) ?? $output;

            // 8. Redact Bearer / Basic / API key / JWT tokens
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

            // 9. Pseudonymize email addresses deterministically (`email#a1b2c3d4e5`)
            $output = \preg_replace_callback(
                '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/',
                fn(array $m): string => $this->pseudonymize('email', \strtolower($m[0])),
                $output,
            ) ?? $output;

            // 10. Pseudonymize IPv4 and IPv6 addresses (`ip#a1b2c3d4e5` / `ip#loopback`)
            $output = \preg_replace_callback(
                '/\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b/',
                fn(array $m): string => $this->anonymizeIp($m[0]),
                $output,
            ) ?? $output;

            $output = \preg_replace_callback(
                '/\[([0-9a-fA-F:]{2,39})\]/',
                fn(array $m): string => \filter_var($m[1], \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false
                    ? ('[' . $this->anonymizeIp($m[1]) . ']')
                    : $m[0],
                $output,
            ) ?? $output;

            $output = \preg_replace_callback(
                '/(?<![A-Za-z0-9_:\\\\])(?:(?:[0-9a-fA-F]{1,4}:){2,7}[0-9a-fA-F]{1,4}|(?:[0-9a-fA-F]{1,4}:){1,7}:[0-9a-fA-F:]*|::(?:[0-9a-fA-F]{1,4}:)*[0-9a-fA-F]{1,4}|::1)(?![A-Za-z0-9_:])/',
                fn(array $m): string => \filter_var($m[0], \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false
                    ? $this->anonymizeIp($m[0])
                    : $m[0],
                $output,
            ) ?? $output;

            // 11. Scrub any remaining configured DB hostnames and DB names that appeared outside standard quotes
            foreach ($this->knownDbHosts as $knownHost) {
                if (\strtolower($knownHost) === 'localhost') {
                    continue;
                }
                $quotedHost = \preg_quote($knownHost, '/');
                $replacement = $this->anonymizeHostOrIp($knownHost);
                $output = \preg_replace(
                    '/(?<![A-Za-z0-9_\/\\\\.\-#])' . $quotedHost . '(?![A-Za-z0-9_\/\\\\.\-])/',
                    $replacement,
                    $output,
                ) ?? $output;
            }

            foreach ($this->knownDbNames as $knownDb) {
                if (\in_array(\strtolower($knownDb), self::SYSTEM_SQL_SCHEMAS, true)) {
                    continue;
                }
                $quotedDb = \preg_quote($knownDb, '/');
                $replacement = $this->anonymizeDbName($knownDb);

                // Match inside quotes/backticks (`'newatom'`, `` `newatom` ``) or standalone non-path token
                $output = \preg_replace(
                    '/([`\'"])' . $quotedDb . '\1/',
                    '$1' . $replacement . '$1',
                    $output,
                ) ?? $output;

                $output = \preg_replace(
                    '/(?<![A-Za-z0-9_\/\\\\.\-#`\'":])' . $quotedDb . '(?![A-Za-z0-9_\/\\\\.\-`\'":])/',
                    $replacement,
                    $output,
                ) ?? $output;
            }
        }

        if ($this->relativePaths) {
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

        return LogSecretMask::clean($output);
    }

    /**
     * Anonymizes a database/schema identifier into a deterministic correlation tag (`db#<10-hex>`).
     * Idempotent when called on an already-anonymized `db#...` identifier.
     */
    public function anonymizeDbName(string $dbName): string
    {
        $trimmed = \trim($dbName, " \t\n\r\0\x0B`'\"");
        if ($trimmed === '') {
            return 'db#unknown';
        }

        if (!$this->anonymizeSensitive) {
            return $trimmed;
        }

        if (
            self::isAlreadyPseudonymized($trimmed)
            || \str_starts_with($trimmed, '[REDACTED')
            || \in_array(\strtolower($trimmed), self::SYSTEM_SQL_SCHEMAS, true)
        ) {
            return $trimmed;
        }

        return $this->pseudonymize('db', $trimmed);
    }

    /**
     * Anonymizes a database/server host or IP (with optional `:port` or `[IPv6]:port`) into `ip#...` or `host#...`.
     */
    public function anonymizeHostOrIp(string $hostOrIp): string
    {
        $trimmed = \trim($hostOrIp);
        if ($trimmed === '') {
            return 'host#unknown';
        }

        if (!$this->anonymizeSensitive) {
            return $trimmed;
        }

        if ($trimmed === '%' || self::isAlreadyPseudonymized($trimmed) || \str_starts_with($trimmed, '[REDACTED')) {
            return $trimmed;
        }

        // Already bracketed pseudonym (`[ip#...]`)
        if (\preg_match('/^\[ip#[0-9a-f]{10}\](?::\d{1,5})?$/', $trimmed) === 1 || \preg_match('/^\[ip#loopback\](?::\d{1,5})?$/', $trimmed) === 1) {
            return $trimmed;
        }

        // Bracketed IPv6 (`[2001:db8::1]` or `[2001:db8::1]:3306`)
        if (\preg_match('/^\[([0-9a-fA-F:]+)\](:\d{1,5})?$/', $trimmed, $v6m) === 1) {
            $portSuffix = $v6m[2] ?? '';
            if (\filter_var($v6m[1], \FILTER_VALIDATE_IP) !== false) {
                return '[' . $this->anonymizeIp($v6m[1]) . ']' . $portSuffix;
            }
        }

        // Pure IPv4 or unbracketed IPv6
        if (\filter_var($trimmed, \FILTER_VALIDATE_IP) !== false) {
            return $this->anonymizeIp($trimmed);
        }

        // `host_or_ipv4:port` (single colon + numeric port)
        if (\preg_match('/^([^\s:]+):(\d{1,5})$/', $trimmed, $hpm) === 1) {
            $hostPart = $hpm[1];
            $portPart = $hpm[2];
            if (self::isAlreadyPseudonymized($hostPart)) {
                return $trimmed;
            }
            $anonHost = \filter_var($hostPart, \FILTER_VALIDATE_IP) !== false
                ? $this->anonymizeIp($hostPart)
                : $this->pseudonymize('host', \strtolower($hostPart));

            return $anonHost . ':' . $portPart;
        }

        // Unix socket path in MySQL connection errors (`/var/run/mysqld/mysqld.sock`)
        if (\str_contains($trimmed, '/') || \str_contains($trimmed, '\\')) {
            return $this->normalizePath($trimmed);
        }

        return $this->pseudonymize('host', \strtolower($trimmed));
    }

    /**
     * Anonymizes an IP address into a deterministic correlation tag (`ip#<10-hex>`) so multi-request
     * incidents from the same client or DB server remain correlatable without exposing real IPs.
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

        if (self::isAlreadyPseudonymized($trimmed)) {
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

        if (self::isAlreadyPseudonymized($rawValue)) {
            return $rawValue;
        }

        $key = $this->hmacKey !== '' ? $this->hmacKey : self::keyOf(LocalSalt::of(LocalSalt::AGENT_LOG));
        $digest = \substr(\hash_hmac('sha256', $prefix . '|' . $rawValue, $key), 0, 10);

        return $prefix . '#' . $digest;
    }

    private static function keyOf(#[SensitiveParameter] string $salt): string
    {
        return \hash_hkdf('sha256', $salt, 32, 'atom-log-anonymizer-v1');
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
                if (\is_string($value) || $value instanceof Stringable) {
                    $strVal = (string) $value;
                    $prefix = $this->classifyPseudonymPrefix($keyStr);
                    $clean[$key] = match ($prefix) {
                        'ip' => $this->anonymizeIp($strVal),
                        'host' => $this->anonymizeHostOrIp($strVal),
                        'db' => $this->anonymizeDbName($strVal),
                        default => $this->pseudonymize($prefix, $strVal),
                    };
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

    private function sanitizePdoDsn(string $dsn): string
    {
        $colonPos = \strpos($dsn, ':');
        if ($colonPos === false) {
            return $dsn;
        }

        $driverPrefix = \substr($dsn, 0, $colonPos + 1);
        $rest = \substr($dsn, $colonPos + 1);

        $segments = \explode(';', $rest);
        $sanitizedSegments = [];

        foreach ($segments as $segment) {
            $eqPos = \strpos($segment, '=');
            if ($eqPos === false) {
                $sanitizedSegments[] = $segment;
                continue;
            }

            $paramKey = \trim(\substr($segment, 0, $eqPos));
            $paramVal = \substr($segment, $eqPos + 1);
            $lowerParam = \strtolower($paramKey);

            $cleanVal = match ($lowerParam) {
                'password', 'passwd', 'pwd' => '[REDACTED_SECRET]',
                'dbname', 'database' => $this->anonymizeDbName($paramVal),
                'host', 'server', 'data source' => $this->anonymizeHostOrIp($paramVal),
                'user', 'username', 'uid' => $paramVal !== '' ? $this->pseudonymize('user', $paramVal) : '',
                'unix_socket' => $this->normalizePath($paramVal),
                default => $paramVal,
            };

            $sanitizedSegments[] = $paramKey . '=' . $cleanVal;
        }

        return $driverPrefix . \implode(';', $sanitizedSegments);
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
            \str_contains($lowerKey, 'dbname')
                || \str_contains($lowerKey, 'database')
                || \str_contains($lowerKey, 'db_name')
                || \str_contains($lowerKey, 'schema') => 'db',
            \str_contains($lowerKey, 'ip') || \str_contains($lowerKey, 'addr') => 'ip',
            \str_contains($lowerKey, 'mail') => 'email',
            \str_contains($lowerKey, 'host') || \str_contains($lowerKey, 'server') => 'host',
            \str_contains($lowerKey, 'phone') => 'phone',
            default => 'user',
        };
    }

    private static function isAlreadyPseudonymized(string $value): bool
    {
        return \preg_match('/^(?:ip|db|host|user|email|phone)#(?:[0-9a-f]{10}|loopback|unknown)$/', $value) === 1;
    }

    /**
     * @param array<int|string, mixed> $items
     * @return list<string>
     */
    private static function normalizeDistinctList(#[SensitiveParameter] array $items, bool $trimValues = true): array
    {
        $unique = [];
        foreach ($items as $item) {
            if (!\is_string($item)) {
                continue;
            }
            $val = $trimValues ? \trim($item) : $item;
            if ($val === '') {
                continue;
            }
            $unique[$val] = $val;
        }

        $list = \array_values($unique);
        \usort($list, static fn(string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return $list;
    }
}
