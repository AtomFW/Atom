<?php

declare(strict_types=1);

namespace Atom\Modules\Audit\Check;

use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Finding;
use Override;

/**
 * Routes open to everybody by mistake, as in `route:review`. They are known only in a running application (`--app`).
 */
final readonly class RoutesCheck implements AuditCheckInterface
{
    #[Override]
    public function area(): string
    {
        return 'routes';
    }

    #[Override]
    public function check(AuditContext $context): iterable
    {
        if ($context->app === null) {
            yield Finding::info('Routes were not checked.', 'Add --app to start the application and check them.', 'public/index.php');

            return;
        }
        foreach ($context->app->router->review() as $route) {
            if ($route['access']->isOpen() && !$route['access']->isPublic) {
                yield Finding::warning(
                    'The route needs no permission and is not marked as public.',
                    "Add ['permission' => '...'], or ['public' => true] when everybody may use it.",
                    "{$route['method']} {$route['address']}",
                );
            }
        }
    }
}
