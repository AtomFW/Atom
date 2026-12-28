<?php

declare(strict_types=1);

namespace Atom\HttpClient;

use Atom\Async\Exception\AsyncTimeoutException;
use Atom\Async\Future;
use Atom\HttpClient\Engine\CurlEngine;
use Atom\HttpClient\Exception\HttpClientException;
use Atom\HttpClient\Exception\RequestException;
use Atom\HttpClient\Exception\TimeoutException;
use Closure;
use Generator;
use IteratorAggregate;
use Throwable;
use Time\Duration;

/**
 * Response read while it is still arriving, with constant memory use.
 *
 * When the reader is slower than the network, the transfer is paused instead of filling the memory.
 *
 * @implements IteratorAggregate<int, string>
 */
final class HttpStream implements IteratorAggregate
{
    private const int PAUSE_ABOVE_BYTES = 1_048_576;
    private const int RESUME_BELOW_BYTES = 262_144;
    private const int MAX_LINE_BYTES = 16_777_216;

    private string $buffer = '';
    private bool $ended = false;
    private bool $paused = false;
    private ?Throwable $error = null;

    /** @var Future<mixed>|null */
    private ?Future $waiter = null;

    /**
     * @internal Created by `HttpClient::stream()`.
     *
     * @param HttpResponse $response Status and headers; its body is empty
     * @param Closure(bool): void $flow Pauses (`true`) or resumes (`false`) the transfer
     * @param Closure(): void $abort
     */
    public function __construct(
        public readonly HttpResponse $response,
        private readonly CurlEngine $engine,
        private readonly float $idleTimeout,
        private readonly Closure $flow,
        private readonly Closure $abort,
    ) {
    }

    public function __destruct()
    {
        $this->close();
    }

    public function status(): int
    {
        return $this->response->status;
    }

    public function ok(): bool
    {
        return $this->response->ok();
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->response->header($name, $default);
    }

    /**
     * Throws for 4xx and 5xx; the exception contains the (short) error body.
     *
     * @return $this
     */
    public function throw(): self
    {
        if ($this->response->failed()) {
            throw new RequestException($this->response->with(['body' => $this->body(1_048_576)]));
        }

        return $this;
    }

    /**
     * Next piece of the body, or `null` at the end.
     */
    public function read(): ?string
    {
        while ($this->buffer === '') {
            if ($this->ended) {
                if ($this->error !== null) {
                    throw $this->error;
                }
                return null;
            }
            $this->waitForData();
        }

        $chunk = $this->buffer;
        $this->buffer = '';
        $this->resumeIfDrained();

        return $chunk;
    }

    /**
     * @return Generator<int, string>
     */
    public function chunks(): Generator
    {
        while (($chunk = $this->read()) !== null) {
            yield $chunk;
        }
    }

    #[\Override]
    public function getIterator(): Generator
    {
        return $this->chunks();
    }

    /**
     * Lines without their line ending.
     *
     * @return Generator<int, string>
     */
    public function lines(): Generator
    {
        $rest = '';
        while (($chunk = $this->read()) !== null) {
            $lines = \explode("\n", $rest . $chunk);
            $rest = (string) \array_pop($lines);
            if (\strlen($rest) > self::MAX_LINE_BYTES) {
                $this->close();
                throw new HttpClientException('A line of the streamed response is too long.');
            }
            foreach ($lines as $line) {
                yield \rtrim($line, "\r");
            }
        }

        if ($rest !== '') {
            yield \rtrim($rest, "\r");
        }
    }

    /**
     * Decoded values of a newline-delimited JSON response (NDJSON).
     *
     * @return Generator<int, mixed>
     */
    public function jsonLines(): Generator
    {
        foreach ($this->lines() as $line) {
            if (\trim($line) !== '') {
                yield \json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
            }
        }
    }

    /**
     * Events of a Server-Sent Events response.
     *
     * @return Generator<int, ServerSentEvent>
     */
    public function events(): Generator
    {
        $data = [];
        $event = '';
        $id = '';
        $retry = null;
        $first = true;

        foreach ($this->lines() as $line) {
            if ($first) {
                $first = false;
                $line = \str_starts_with($line, "\u{FEFF}") ? \substr($line, 3) : $line;
            }

            if ($line === '') {
                if ($data !== []) {
                    yield new ServerSentEvent(\implode("\n", $data), $event !== '' ? $event : 'message', $id, $retry);
                }
                $data = [];
                $event = '';
                $retry = null;
                continue;
            }

            [$field, $value] = \explode(':', $line, 2) + [1 => ''];
            $value = \str_starts_with($value, ' ') ? \substr($value, 1) : $value;

            match ($field) {
                'data' => $data[] = $value,
                'event' => $event = $value,
                'id' => $id = \str_contains($value, "\0") ? $id : $value,
                'retry' => $retry = \ctype_digit($value) ? (int) $value : $retry,
                default => null, // Comment (keep-alive) or an unknown field
            };
        }
    }

    /**
     * The rest of the body as a string.
     */
    public function body(int $maxBytes = 67_108_864): string
    {
        $body = '';
        while (($chunk = $this->read()) !== null) {
            $body .= $chunk;
            if (\strlen($body) > $maxBytes) {
                $this->close();
                throw new Exception\ResponseTooLargeException("The response body is larger than {$maxBytes} bytes.");
            }
        }

        return $body;
    }

    /**
     * Ends the transfer early. Called automatically when the object is no longer used.
     */
    public function close(): void
    {
        if (!$this->ended) {
            $this->ended = true;
            ($this->abort)();
        }
    }

    /**
     * @internal
     */
    public function push(string $chunk): void
    {
        $this->buffer .= $chunk;
        if (!$this->paused && \strlen($this->buffer) >= self::PAUSE_ABOVE_BYTES) {
            $this->paused = true;
            ($this->flow)(true);
        }
        $this->wake();
    }

    /**
     * @internal
     */
    public function finish(?Throwable $error): void
    {
        if (!$this->ended) {
            $this->ended = true;
            $this->error = $error;
            $this->wake();
        }
    }

    private function waitForData(): void
    {
        $this->resumeIfDrained();
        if ($this->buffer !== '') {
            return;
        }

        $this->waiter = $this->engine->createFuture();
        try {
            $this->waiter->await(
                $this->idleTimeout > 0.0 ? Duration::fromNanoseconds((int) ($this->idleTimeout * 1e9)) : null,
            );
        } catch (AsyncTimeoutException) {
            $this->close();
            throw new TimeoutException("The streamed response has been silent for {$this->idleTimeout} s.");
        } finally {
            $this->waiter = null;
        }
    }

    private function wake(): void
    {
        $waiter = $this->waiter;
        if ($waiter !== null) {
            $this->waiter = null;
            $this->engine->postpone(static fn() => $waiter->resolve(true));
        }
    }

    private function resumeIfDrained(): void
    {
        if ($this->paused && !$this->ended && \strlen($this->buffer) <= self::RESUME_BELOW_BYTES) {
            $this->paused = false;
            ($this->flow)(false);
        }
    }
}
