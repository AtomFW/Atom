<?php

declare(strict_types=1);

namespace Atom\HttpClient\Engine;

use Closure;
use CurlHandle;
use Throwable;

/**
 * One network exchange (a single attempt, without redirects or retries) driven by `CurlEngine`.
 *
 * @internal
 */
final class Transfer
{
    public ?CurlHandle $handle = null;
    public int $status = 0;
    public string $protocol = '';

    /** @var array<string, list<string>> Lower-case header name => values */
    public array $headers = [];

    public bool $started = false;
    public bool $aborted = false;
    public bool $queued = false;
    public int $errno = 0;
    public string $error = '';

    /** @var array<string, mixed> `curl_getinfo()` result */
    public array $info = [];

    /** Exception raised by one of our callbacks. It wins over the generic cURL error it causes. */
    public ?Throwable $failure = null;

    /**
     * @param array<int, mixed> $options cURL options
     * @param Closure(self): void $onDone Called outside of cURL callbacks, exactly once unless aborted
     * @param Closure(self): void $onStart Called once the final response headers are known
     * @param Closure(string, self): void $onBody Called for every decoded body chunk
     */
    public function __construct(
        public readonly array $options,
        public readonly string $hostKey,
        public readonly Closure $onDone,
        public readonly Closure $onStart,
        public readonly Closure $onBody,
        private readonly bool $challengeAuth = false,
    ) {
    }

    /**
     * Consumes one raw header line. A new status line (1xx, auth challenge) discards the previous block.
     */
    public function receiveHeader(string $line): void
    {
        if ($this->started) {
            return; // Trailers
        }

        $trimmed = \rtrim($line, "\r\n");

        if (\str_starts_with($trimmed, 'HTTP/')) {
            $parts = \explode(' ', $trimmed, 3);
            $this->protocol = \substr($parts[0], 5);
            $this->status = (int) ($parts[1] ?? 0);
            $this->headers = [];
            return;
        }

        if ($trimmed === '') {
            $challenged = $this->challengeAuth && ($this->status === 401 || $this->status === 407);
            if ($this->status >= 200 && !$challenged) {
                $this->start();
            }
            return;
        }

        $colon = \strpos($trimmed, ':');
        if ($colon !== false && $colon > 0) {
            $this->headers[\strtolower(\substr($trimmed, 0, $colon))][] = \trim(\substr($trimmed, $colon + 1));
        }
    }

    public function receiveBody(string $chunk): void
    {
        $this->start();
        ($this->onBody)($chunk, $this);
    }

    public function start(): void
    {
        if (!$this->started) {
            $this->started = true;
            ($this->onStart)($this);
        }
    }
}
