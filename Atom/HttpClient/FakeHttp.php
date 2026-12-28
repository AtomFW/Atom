<?php

declare(strict_types=1);

namespace Atom\HttpClient;

use Atom\HttpClient\Exception\HttpClientException;
use Closure;
use LogicException;
use Throwable;

/**
 * Replaces the network in tests: returns prepared responses and records what has been sent.
 */
final class FakeHttp
{
    private const int MAX_RECORDED = 10_000;

    /** @var list<HttpRequest> */
    private array $sent = [];

    /** @var array<string, int> Position in response lists */
    private array $positions = [];

    /**
     * @param array<string, mixed>|Closure(HttpRequest): mixed $responses
     */
    public function __construct(private readonly array|Closure $responses)
    {
    }

    /**
     * @internal
     */
    public function respond(HttpRequest $request): HttpResponse|Throwable
    {
        if (\count($this->sent) < self::MAX_RECORDED) {
            $this->sent[] = $request;
        }

        if ($this->responses instanceof Closure) {
            return self::toResult(($this->responses)($request));
        }

        foreach ($this->responses as $pattern => $answer) {
            if (!self::matches((string) $pattern, $request)) {
                continue;
            }
            if ($answer instanceof Closure) {
                $answer = $answer($request);
            } elseif (\is_array($answer) && $answer !== [] && \array_is_list($answer)) {
                // A list answers successive requests; its last element repeats.
                $position = $this->positions[$pattern] ?? 0;
                $this->positions[$pattern] = $position + 1;
                $answer = $answer[\min($position, \count($answer) - 1)];
            }
            return self::toResult($answer);
        }

        return new HttpClientException(
            "HTTP is faked and no prepared response matches {$request->method} {$request->safeUrl()}.",
        );
    }

    /**
     * Requests sent so far, optionally only those matching a pattern (`'POST https://api.example/*'`) or a callback.
     *
     * @param string|(callable(HttpRequest): bool)|null $filter
     * @return list<HttpRequest>
     */
    public function sent(string|callable|null $filter = null): array
    {
        if ($filter === null) {
            return $this->sent;
        }

        return \array_values(\array_filter(
            $this->sent,
            static fn(HttpRequest $request): bool => \is_string($filter)
                ? self::matches($filter, $request)
                : (bool) $filter($request),
        ));
    }

    /**
     * @param string|callable(HttpRequest): bool $filter
     */
    public function assertSent(string|callable $filter, ?int $times = null): void
    {
        $count = \count($this->sent($filter));
        if ($times === null ? $count === 0 : $count !== $times) {
            $expected = $times === null ? 'at least one' : (string) $times;
            throw new LogicException("Expected {$expected} matching HTTP request(s), {$count} sent.");
        }
    }

    public function assertNothingSent(): void
    {
        if ($this->sent !== []) {
            throw new LogicException('Expected no HTTP requests, ' . \count($this->sent) . ' sent.');
        }
    }

    private static function matches(string $pattern, HttpRequest $request): bool
    {
        if (\preg_match('/^([A-Z]+)\s+(.+)$/', $pattern, $parts) === 1) {
            if ($parts[1] !== $request->method) {
                return false;
            }
            $pattern = $parts[2];
        }

        $regex = '~^' . \str_replace('\*', '.*', \preg_quote($pattern, '~')) . '$~Ds';

        // Without `?` in the pattern the query string does not matter.
        return \preg_match($regex, \str_contains($pattern, '?') ? $request->url : $request->safeUrl()) === 1;
    }

    private static function toResult(mixed $answer): HttpResponse|Throwable
    {
        return match (true) {
            $answer instanceof HttpResponse, $answer instanceof Throwable => $answer,
            \is_int($answer) => HttpResponse::make('', $answer),
            default => HttpResponse::make($answer ?? ''),
        };
    }
}
