<?php

declare(strict_types=1);

namespace Atom\HttpClient\Webhook;

/**
 * Verified webhook received from another site.
 */
final readonly class WebhookMessage
{
    /**
     * @param string $id Identifier given by the sender, or a hash of the body
     * @param string $type Kind of event, when the sender states it (`X-GitHub-Event`, or `type` / `event` in the body)
     * @param bool $duplicate The same message has already been received: answer 2xx, but do not process it again
     */
    public function __construct(
        public string $source,
        public string $id,
        public string $type,
        public string $body,
        public bool $duplicate = false,
    ) {
    }

    /**
     * Decoded JSON body, or one value of it addressed with dots.
     */
    public function json(?string $path = null, mixed $default = null): mixed
    {
        $data = \json_decode($this->body, true);
        foreach ($path !== null && $path !== '' ? \explode('.', $path) : [] as $segment) {
            if (!\is_array($data) || !\array_key_exists($segment, $data)) {
                return $default;
            }
            $data = $data[$segment];
        }

        return $data;
    }
}
