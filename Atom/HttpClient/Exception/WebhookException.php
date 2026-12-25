<?php

declare(strict_types=1);

namespace Atom\HttpClient\Exception;

/**
 * An incoming webhook was rejected. The exception code is the HTTP status to answer with.
 */
final class WebhookException extends HttpClientException
{
    public function status(): int
    {
        return (int) $this->getCode();
    }
}
