<?php

declare(strict_types=1);

namespace Atom\HttpClient\Engine;

/**
 * Process-wide connection limits of the HTTP engine (`connections` section of `config/http.php`).
 */
final readonly class EngineSettings
{
    public int $maxConcurrent;
    public int $maxPerHost;
    public int $maxIdleConnections;
    public bool $persistentConnections;

    /**
     * @param bool|string $persistent `true`, `false`, or `'auto'` (only where PHP drops everything after each request)
     */
    public function __construct(
        int $maxConcurrent = 256,
        int $maxPerHost = 64,
        int $maxIdleConnections = 128,
        bool|string $persistent = 'auto',
    ) {
        $this->maxConcurrent = \clamp($maxConcurrent, 1, 10_000);
        $this->maxPerHost = \clamp($maxPerHost, 1, $this->maxConcurrent);
        $this->maxIdleConnections = \clamp($maxIdleConnections, 1, 10_000);

        $wanted = \is_string($persistent) && \strtolower(\trim($persistent)) !== 'auto'
            ? \filter_var($persistent, \FILTER_VALIDATE_BOOL)
            : $persistent;
        $this->persistentConnections = \is_bool($wanted)
            ? $wanted
            : \in_array(\PHP_SAPI, ['fpm-fcgi', 'cgi-fcgi', 'apache2handler', 'litespeed', 'frankenphp', 'cli-server'], true);
    }
}
