<?php

declare(strict_types=1);

namespace Atom\HttpClient\Webhook;

use Atom\Config\Settings;
use Atom\HttpClient\Exception\HttpClientException;
use Atom\HttpClient\Exception\WebhookException;
use Atom\HttpFoundation\Request;
use Atom\Security\SharedCounter;
use Closure;
use Psr\SimpleCache\CacheInterface;
use SensitiveParameter;
use Throwable;

/**
 * Accepts webhooks sent by another site: checks the signature and age, and recognizes repeated deliveries.
 */
final readonly class WebhookReceiver
{
    /** How long a processed message is remembered. Senders usually give up repeating within a day. */
    private const int REMEMBER_SECONDS = 86_400;

    /** How long a process that stopped in the middle may block the same message. */
    private const int CLAIM_SECONDS = 10;

    /**
     * @param list<string> $secrets More than one while the secret is being changed
     * @param int $tolerance Largest allowed age of a message in seconds, when the scheme signs the time
     * @param string $header Signature header of the `hmac` scheme
     * @param (Closure(callable(): mixed): mixed)|null $defer
     * @param SharedCounter|null $claims Lets only one of several simultaneous deliveries of a message through
     */
    public function __construct(
        private string $source,
        private WebhookScheme $scheme,
        #[SensitiveParameter]
        private array $secrets,
        private int $tolerance = 300,
        private string $header = 'X-Signature',
        private int $maxBytes = 1_048_576,
        private ?CacheInterface $cache = null,
        private ?Closure $defer = null,
        private ?SharedCounter $claims = null,
    ) {
        if ($secrets === []) {
            throw new HttpClientException("The webhook source '{$source}' has no secret configured.");
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param (Closure(callable(): mixed): mixed)|null $defer
     */
    public static function fromConfig(
        string $source,
        #[SensitiveParameter]
        array $config,
        ?CacheInterface $cache = null,
        ?Closure $defer = null,
        ?SharedCounter $claims = null,
    ): self {
        $settings = Settings::of($config);
        $scheme = WebhookScheme::tryFrom(Settings::text($config['scheme'] ?? 'standard'))
            ?? throw new HttpClientException("The webhook source '{$source}' has an unknown scheme.");
        $secrets = \is_array($config['secret'] ?? null) ? $config['secret'] : [$config['secret'] ?? ''];
        $secrets = \array_map(\trim(...), Settings::texts($secrets));

        return new self(
            source: $source,
            scheme: $scheme,
            secrets: \array_values(\array_filter($secrets, static fn(string $secret): bool => $secret !== '')),
            tolerance: \max(1, $settings->int('tolerance', 300)),
            header: $settings->string('header', 'X-Signature'),
            maxBytes: \max(1, $settings->int('maxBytes', 1_048_576)),
            cache: $cache,
            defer: $defer,
            claims: $claims,
        );
    }

    /**
     * Verifies the request and returns its message. Check `duplicate` before processing it.
     *
     * @throws WebhookException With the HTTP status to answer in its code
     */
    public function receive(Request $request): WebhookMessage
    {
        if ($request->getContentLength() > $this->maxBytes) {
            throw new WebhookException('The webhook is too large.', 413);
        }

        $body = $request->getRawBody();
        if (\strlen($body) > $this->maxBytes) {
            throw new WebhookException('The webhook is too large.', 413);
        }

        $id = match ($this->scheme) {
            WebhookScheme::Standard => $this->verifyStandard($request, $body),
            WebhookScheme::GitHub => $this->verifyHmac($request->getHeader('X-Hub-Signature-256'), $body),
            WebhookScheme::Stripe => $this->verifyStripe($request, $body),
            WebhookScheme::Hmac => $this->verifyHmac($request->getHeader($this->header), $body),
        };

        $message = new WebhookMessage($this->source, $id, '', $body);
        $type = $request->getHeader('X-GitHub-Event') ?? $message->json('type') ?? $message->json('event');

        return new WebhookMessage(
            source: $this->source,
            id: $id,
            type: \is_string($type) ? $type : '',
            body: $body,
            duplicate: !$this->remember($id),
        );
    }

    /**
     * Verifies the request and processes the message after the response has been sent, so the sender does not wait.
     * Repeated deliveries are not processed again; when the handler fails, the next delivery is.
     *
     * @param callable(WebhookMessage): mixed $handler
     * @throws WebhookException
     */
    public function accept(Request $request, callable $handler): WebhookMessage
    {
        $message = $this->receive($request);
        if ($message->duplicate) {
            return $message;
        }

        $task = function () use ($handler, $message): void {
            try {
                $handler($message);
            } catch (Throwable $e) {
                $this->forget($message);
                throw $e;
            }
        };
        $this->defer !== null ? ($this->defer)($task) : $task();

        return $message;
    }

    /**
     * Lets the same message be processed again, for example after a failure.
     */
    public function forget(WebhookMessage $message): void
    {
        $this->cache?->delete($this->cacheKey($message->id));
    }

    private function verifyStandard(Request $request, string $body): string
    {
        $id = $request->getHeader('webhook-id') ?? '';
        $timestamp = $request->getHeader('webhook-timestamp') ?? '';
        $given = \preg_split('/\s+/', \trim($request->getHeader('webhook-signature') ?? '')) ?: [];
        if ($id === '' || !\ctype_digit($timestamp)) {
            throw self::rejected();
        }

        $this->requireMatch($given, static fn(string $secret): string => WebhookSigner::signature($id, (int) $timestamp, $body, $secret));
        $this->requireFresh((int) $timestamp);

        return $id;
    }

    private function verifyStripe(Request $request, string $body): string
    {
        $timestamp = '';
        $given = [];
        foreach (\explode(',', $request->getHeader('Stripe-Signature') ?? '') as $part) {
            [$name, $value] = \explode('=', \trim($part), 2) + [1 => ''];
            if ($name === 't') {
                $timestamp = $value;
            } elseif ($name === 'v1') {
                $given[] = $value;
            }
        }
        if (!\ctype_digit($timestamp)) {
            throw self::rejected();
        }

        $this->requireMatch($given, static fn(string $secret): string => \hash_hmac('sha256', $timestamp . '.' . $body, $secret));
        $this->requireFresh((int) $timestamp);

        $id = Settings::of(\json_decode($body, true))->all()['id'] ?? null;

        return \is_string($id) && $id !== '' ? $id : \hash('sha256', $body);
    }

    /**
     * These senders do not sign the time or the identifier, so the message is recognized by its body.
     */
    private function verifyHmac(?string $header, string $body): string
    {
        $given = \trim($header ?? '');
        $given = \str_starts_with($given, 'sha256=') ? \substr($given, 7) : $given;

        $this->requireMatch([\strtolower($given), $given], static fn(string $secret): array => [
            \hash_hmac('sha256', $body, $secret),
            \base64_encode(\hash_hmac('sha256', $body, $secret, true)),
        ]);

        return \hash('sha256', $body);
    }

    /**
     * @param list<string> $given
     * @param Closure(string): (string|list<string>) $expected
     */
    private function requireMatch(array $given, Closure $expected): void
    {
        foreach ($this->secrets as $secret) {
            foreach ((array) $expected($secret) as $signature) {
                foreach ($given as $candidate) {
                    if (\hash_equals($signature, $candidate)) {
                        return;
                    }
                }
            }
        }

        throw self::rejected();
    }

    private function requireFresh(int $timestamp): void
    {
        if (\abs(\time() - $timestamp) > $this->tolerance) {
            throw new WebhookException('The webhook is too old or comes from the future.', 401);
        }
    }

    /**
     * @return bool Whether the message is new
     */
    private function remember(string $id): bool
    {
        if ($this->cache === null) {
            return true;
        }

        $key = $this->cacheKey($id);
        if ($this->claims?->addOnce($key, self::CLAIM_SECONDS) === false) {
            return false;
        }

        try {
            if ($this->cache->has($key)) {
                return false;
            }
            $this->cache->set($key, 1, self::REMEMBER_SECONDS);

            return true;
        } finally {
            $this->claims?->forget($key);
        }
    }

    private function cacheKey(string $id): string
    {
        return 'webhook.' . \hash('sha256', $this->source . "\0" . $id);
    }

    private static function rejected(): WebhookException
    {
        return new WebhookException('The webhook signature is missing or invalid.', 401);
    }
}
