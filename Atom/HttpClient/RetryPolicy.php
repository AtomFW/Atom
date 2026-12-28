<?php

declare(strict_types=1);

namespace Atom\HttpClient;

/**
 * Decides whether and when a failed request is sent again.
 *
 * Requests that may have side effects (POST, PATCH) are repeated only when the server surely has not received them,
 * when they carry an `Idempotency-Key` header, or when `$anyMethod` is on.
 */
final readonly class RetryPolicy
{
    private const array IDEMPOTENT_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'];

    /** Could not resolve the proxy or host, could not connect: nothing has been sent */
    private const array NOTHING_SENT_ERRORS = [
        \CURLE_COULDNT_RESOLVE_PROXY,
        \CURLE_COULDNT_RESOLVE_HOST,
        \CURLE_COULDNT_CONNECT,
        96, // CURLE_QUIC_CONNECT_ERROR
    ];

    /** Broken or timed out connections worth another attempt */
    private const array TRANSIENT_ERRORS = [
        ...self::NOTHING_SENT_ERRORS,
        16, // CURLE_HTTP2
        \CURLE_PARTIAL_FILE,
        \CURLE_OPERATION_TIMEOUTED,
        \CURLE_SSL_CONNECT_ERROR,
        \CURLE_GOT_NOTHING,
        \CURLE_SEND_ERROR,
        \CURLE_RECV_ERROR,
        92, // CURLE_HTTP2_STREAM
        95, // CURLE_HTTP3
    ];

    /**
     * @param int $retries Additional attempts after the first one (`0` = never retry)
     * @param float $baseDelay Seconds before the first retry, doubled each time
     * @param float $maxDelay Upper limit of one pause; a longer `Retry-After` gives the response back instead of waiting
     * @param list<int> $statuses HTTP statuses worth another attempt
     */
    public function __construct(
        public int $retries = 0,
        public float $baseDelay = 0.1,
        public float $maxDelay = 10.0,
        public array $statuses = [408, 425, 429, 500, 502, 503, 504],
        public bool $anyMethod = false,
        public bool $jitter = true,
    ) {
    }

    /**
     * Seconds to wait before the next attempt, or `null` when the result is final.
     */
    public function delayAfter(HttpRequest $request, int $attempt, int $errno, ?HttpResponse $response): ?float
    {
        if ($attempt > $this->retries) {
            return null;
        }

        if ($response === null) {
            if (!\in_array($errno, self::TRANSIENT_ERRORS, true)) {
                return null;
            }
            if (!\in_array($errno, self::NOTHING_SENT_ERRORS, true) && !$this->isRepeatable($request)) {
                return null;
            }
            return $this->backoff($attempt);
        }

        if (!\in_array($response->status, $this->statuses, true) || !$this->isRepeatable($request)) {
            return null;
        }

        $requested = $response->retryAfter();
        if ($requested !== null) {
            return $requested <= $this->maxDelay ? $requested : null;
        }

        return $this->backoff($attempt);
    }

    public function forAnyMethod(): self
    {
        return clone($this, ['anyMethod' => true]);
    }

    private function isRepeatable(HttpRequest $request): bool
    {
        return $this->anyMethod
            || \in_array($request->method, self::IDEMPOTENT_METHODS, true)
            || $request->header('Idempotency-Key') !== null;
    }

    private function backoff(int $attempt): float
    {
        $delay = \min($this->maxDelay, $this->baseDelay * (2 ** \min($attempt - 1, 30)));

        // Between 50% and 100% of the pause, so that many clients do not return at the same moment.
        return $this->jitter ? $delay * (0.5 + \random_int(0, 500) / 1000) : $delay;
    }
}
