<?php

declare(strict_types=1);

namespace Atom\Modules\WebPush;

use Atom\Atom;
use Atom\Modules\Contract\Module;

/**
 * Messages shown by browsers also when the page is closed. The keys are in `config/app.php` (`webPush`).
 */
final class WebPush extends Module
{
    /**
     * Sender with the keys of the application.
     */
    public function sender(): WebPushAdapter
    {
        $app = Atom::$app->config->get('app');
        $config = \is_array($app['webPush'] ?? null) ? $app['webPush'] : [];

        return new WebPushAdapter([
            'VAPID' => [
                'subject' => (string) ($config['mail'] ?? ''),
                'publicKey' => (string) ($config['publicKey'] ?? ''),
                'privateKey' => (string) ($config['privateKey'] ?? ''),
            ],
        ]);
    }

    /**
     * Browsers that agreed to messages.
     *
     * @param string|null $file Null means `runtime/temp/subscriptions.json`
     */
    public function subscriptions(?string $file = null): PushSubscriptionStore
    {
        return new PushSubscriptionStore($file ?? Atom::$ROOT_DIR . 'runtime/temp/subscriptions.json');
    }
}
