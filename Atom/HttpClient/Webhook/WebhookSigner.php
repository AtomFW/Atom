<?php

declare(strict_types=1);

namespace Atom\HttpClient\Webhook;

use Atom\HttpClient\Exception\HttpClientException;
use Atom\HttpClient\HttpRequest;
use SensitiveParameter;

/**
 * Signatures according to the Standard Webhooks specification.
 */
final readonly class WebhookSigner
{
    public static function sign(HttpRequest $request, #[SensitiveParameter] string $secret, ?string $id = null): HttpRequest
    {
        if ($request->body !== null && !\is_string($request->body)) {
            throw new HttpClientException('A webhook must have a JSON or text body.');
        }

        $id ??= 'msg_' . \bin2hex(\random_bytes(16));
        $timestamp = \time();

        return $request
            ->withHeader('webhook-id', $id)
            ->withHeader('webhook-timestamp', (string) $timestamp)
            ->withHeader('webhook-signature', self::signature($id, $timestamp, (string) $request->body, $secret));
    }

    public static function signature(string $id, int $timestamp, string $body, #[SensitiveParameter] string $secret): string
    {
        return 'v1,' . \base64_encode(\hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", self::key($secret), true));
    }

    /**
     * Secrets written as `whsec_<Base64>` are decoded, others are used as they are.
     */
    private static function key(#[SensitiveParameter] string $secret): string
    {
        $key = \str_starts_with($secret, 'whsec_') ? \base64_decode(\substr($secret, 6), true) : $secret;
        if ($key === false || $key === '') {
            throw new HttpClientException('The webhook secret is empty or malformed.');
        }

        return $key;
    }
}
