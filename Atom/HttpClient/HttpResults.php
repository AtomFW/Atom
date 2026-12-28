<?php

declare(strict_types=1);

namespace Atom\HttpClient;

use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use LogicException;
use Throwable;
use Traversable;

/**
 * Results of many requests under the keys the requests were given.
 *
 * Reading a key returns the response or throws the error of that request; one failure does not affect the others.
 *
 * @implements ArrayAccess<array-key, HttpResponse>
 * @implements IteratorAggregate<array-key, HttpResponse|Throwable>
 */
final readonly class HttpResults implements ArrayAccess, Countable, IteratorAggregate
{
    /**
     * @param array<array-key, HttpResponse|Throwable> $results
     */
    public function __construct(private array $results)
    {
    }

    public function get(int|string $key): HttpResponse
    {
        $result = $this->results[$key] ?? throw new LogicException("There is no request with the key '{$key}'.");
        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    /**
     * Every response received, whatever its status.
     *
     * @return array<array-key, HttpResponse>
     */
    public function responses(): array
    {
        return \array_filter($this->results, static fn(HttpResponse|Throwable $result): bool => $result instanceof HttpResponse);
    }

    /**
     * Responses with a 2xx status.
     *
     * @return array<array-key, HttpResponse>
     */
    public function successful(): array
    {
        return \array_filter($this->responses(), static fn(HttpResponse $response): bool => $response->ok());
    }

    /**
     * Requests which got no response (connection errors, timeouts, blocked addresses).
     *
     * @return array<array-key, Throwable>
     */
    public function errors(): array
    {
        return \array_filter($this->results, static fn(HttpResponse|Throwable $result): bool => $result instanceof Throwable);
    }

    /**
     * Whether every request ended with a 2xx status.
     */
    public function allOk(): bool
    {
        return \count($this->successful()) === \count($this->results);
    }

    /**
     * Throws the first error, including 4xx and 5xx statuses.
     *
     * @return $this
     */
    public function throw(): self
    {
        foreach ($this->results as $result) {
            if ($result instanceof Throwable) {
                throw $result;
            }
            $result->throw();
        }

        return $this;
    }

    /**
     * Decoded JSON of the successful responses, optionally one value of each (`json('data.price')`).
     *
     * @return array<array-key, mixed>
     */
    public function json(?string $path = null, mixed $default = null): array
    {
        return \array_map(static fn(HttpResponse $response): mixed => $response->json($path, $default), $this->successful());
    }

    /**
     * @template T
     * @param callable(HttpResponse, array-key): T $callback Called for every received response
     * @return array<array-key, T>
     */
    public function map(callable $callback): array
    {
        $mapped = [];
        foreach ($this->responses() as $key => $response) {
            $mapped[$key] = $callback($response, $key);
        }

        return $mapped;
    }

    #[\Override]
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->results);
    }

    #[\Override]
    public function count(): int
    {
        return \count($this->results);
    }

    #[\Override]
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->results[$offset]);
    }

    #[\Override]
    public function offsetGet(mixed $offset): HttpResponse
    {
        return $this->get($offset);
    }

    #[\Override]
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('HTTP results are read-only.');
    }

    #[\Override]
    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('HTTP results are read-only.');
    }
}
