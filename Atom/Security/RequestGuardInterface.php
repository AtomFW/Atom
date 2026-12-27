<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;

/**
 * Refuses unwanted visitors before anything else happens with their request. The module `AccessGuard` provides it as
 * `Atom::$app->accessGuard`.
 */
interface RequestGuardInterface
{
    /**
     * @throws ForbiddenException When the visitor is blocked
     */
    public function enforceRequest(Request $request, ?Response $response = null): mixed;
}
