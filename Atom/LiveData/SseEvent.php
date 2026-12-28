<?php

declare(strict_types=1);

namespace Atom\LiveData;

use Atom\Config\Settings;
use Override;
use Stringable;
use Time\Duration;

/**
 * Immutable WHATWG `text/event-stream` (`EventSource`) frame value object (`final readonly`).
 *
 * Guarantees CRLF-injection safety across `id`, `event`, and `: comment` lines and splits multi-line
 * payloads into consecutive `data:` lines per the HTML Living Standard SSE specification.
 */
final readonly class SseEvent implements Stringable
{
    public function __construct(
        public ?string $data = null,
        public ?string $event = null,
        public ?string $id = null,
        public ?int $retryMs = null,
        public ?string $comment = null,
    ) {
    }

    /**
     * Creates a data event (arrays, objects, and scalars are automatically JSON-serialized when non-string).
     */
    public static function data(
        mixed $payload,
        ?string $event = null,
        ?string $id = null,
        int|Duration|null $retry = null,
        ?string $comment = null,
    ): self {
        $serialized = \is_string($payload)
            ? $payload
            : \json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        return new self(
            data: $serialized,
            event: $event !== null ? self::sanitizeSingleLine($event) : null,
            id: $id !== null ? self::sanitizeSingleLine($id) : null,
            retryMs: self::normalizeRetryMs($retry),
            comment: $comment !== null ? self::sanitizeSingleLine($comment) : null,
        );
    }

    /**
     * Creates a lightweight `: heartbeat` comment frame to keep proxies and TCP connections alive.
     */
    public static function heartbeat(string $comment = 'heartbeat'): self
    {
        return new self(comment: self::sanitizeSingleLine($comment));
    }

    /**
     * Creates a structured `event: error` SSE frame for `EventSource` error listeners.
     *
     * @param array<string, mixed> $extra
     */
    public static function error(
        string $message,
        string $code = 'stream_error',
        ?string $id = null,
        array $extra = [],
    ): self {
        return self::data(
            payload: [
                'ok' => false,
                'code' => $code,
                'message' => $message,
                ...$extra,
            ],
            event: 'error',
            id: $id,
        );
    }

    /**
     * Creates a graceful `event: close` frame instructing the client `EventSource` whether to stop or reconnect.
     */
    public static function close(string $reason = 'completed', ?string $id = null): self
    {
        return self::data(['status' => 'closed', 'reason' => $reason], event: 'close', id: $id);
    }

    /**
     * Serializes this event to its exact wire-level `text/event-stream` frame ending in `\n\n`.
     */
    public function toFrame(): string
    {
        $lines = [];

        if ($this->comment !== null && $this->comment !== '') {
            $lines[] = ': ' . self::sanitizeSingleLine($this->comment);
        }

        if ($this->id !== null && $this->id !== '') {
            $lines[] = 'id: ' . self::sanitizeSingleLine($this->id);
        }

        if ($this->event !== null && $this->event !== '') {
            $lines[] = 'event: ' . self::sanitizeSingleLine($this->event);
        }

        if ($this->retryMs !== null && $this->retryMs >= 0) {
            $lines[] = 'retry: ' . $this->retryMs;
        }

        if ($this->data !== null) {
            $normalized = \str_replace(["\r\n", "\r"], "\n", $this->data);
            foreach (\explode("\n", $normalized) as $dataLine) {
                $lines[] = 'data: ' . \str_replace("\0", '', $dataLine);
            }
        }

        if ($lines === []) {
            $lines[] = ': ping';
        }

        return \implode("\n", $lines) . "\n\n";
    }

    #[Override]
    public function __toString(): string
    {
        return $this->toFrame();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event,
            'data' => $this->data,
            'retry_ms' => $this->retryMs,
            'comment' => $this->comment,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            data: isset($raw['data']) && \is_string($raw['data']) ? $raw['data'] : null,
            event: isset($raw['event']) && \is_string($raw['event']) ? $raw['event'] : null,
            id: isset($raw['id']) && \is_scalar($raw['id']) ? (string) $raw['id'] : null,
            retryMs: isset($raw['retry_ms']) ? Settings::of($raw)->int('retry_ms') : null,
            comment: isset($raw['comment']) && \is_string($raw['comment']) ? $raw['comment'] : null,
        );
    }

    private static function sanitizeSingleLine(string $value): string
    {
        return \str_replace(["\r", "\n", "\0"], '', $value);
    }

    private static function normalizeRetryMs(int|Duration|null $retry): ?int
    {
        if ($retry === null) {
            return null;
        }
        if ($retry instanceof Duration) {
            return \max(0, (int) \round(($retry->seconds * 1000) + ($retry->nanoseconds / 1_000_000)));
        }

        return \max(0, $retry);
    }
}
