<?php

declare(strict_types=1);

namespace Atom\HttpClient\Webhook;

/**
 * How the sender signs its webhooks.
 */
enum WebhookScheme: string
{
    /** Standard Webhooks: `webhook-id`, `webhook-timestamp`, `webhook-signature` (also sent by Atom) */
    case Standard = 'standard';

    /** `X-Hub-Signature-256: sha256=<hex>` */
    case GitHub = 'github';

    /** `Stripe-Signature: t=<timestamp>,v1=<hex>` */
    case Stripe = 'stripe';

    /** HMAC of the body (hex or Base64) in a header of your choice */
    case Hmac = 'hmac';
}
