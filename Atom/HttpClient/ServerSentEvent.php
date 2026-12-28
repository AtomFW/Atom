<?php

declare(strict_types=1);

namespace Atom\HttpClient;

/**
 * One event of a `text/event-stream` response.
 */
final readonly class ServerSentEvent
{
    public function __construct(
        public string $data,
        public string $event = 'message',
        public string $id = '',
        public ?int $retryMs = null,
    ) {
    }

    public function json(): mixed
    {
        return \json_decode($this->data, true, 512, \JSON_THROW_ON_ERROR);
    }
}
