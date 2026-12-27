<?php

declare(strict_types=1);

namespace Atom\Modules\WebPush;

use Atom\Atom;
use Atom\Config\Settings;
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
        $settings = Settings::of(Atom::$app->config->get('app'))->section('webPush');

        return new WebPushAdapter([
            'VAPID' => [
                'subject' => $settings->string('mail'),
                'publicKey' => $settings->string('publicKey'),
                'privateKey' => $settings->string('privateKey'),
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
