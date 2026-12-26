<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;

/**
 * Refuses requests with an `Authorization: Bearer` header, unless `APP_SECURITY_ALLOW_BEARER=true` is set in `.env`.
 *
 * A Bearer token works for everyone who has it, so an application has to agree to it on purpose. The value is looked for
 * in every header, because the modules can read the token from a header chosen in their configuration.
 */
final readonly class BearerGuard
{
    public function __construct(private bool $allowed = false)
    {
    }

    /**
     * Bearer tokens stay blocked when `config/app.php` does not have this setting.
     *
     * @param array<string, mixed> $appConfig
     */
    public static function fromConfig(array $appConfig): self
    {
        $security = \is_array($appConfig['security'] ?? null) ? $appConfig['security'] : [];

        return new self(\filter_var($security['allowBearer'] ?? false, \FILTER_VALIDATE_BOOL));
    }

    public function isAllowed(): bool
    {
        return $this->allowed;
    }

    /**
     * @throws ForbiddenException
     */
    public function enforce(Request $request): void
    {
        if (!$this->allowed && $request->hasBearerHeader()) {
            throw new ForbiddenException('Bearer tokens are not accepted by this server (APP_SECURITY_ALLOW_BEARER).');
        }
    }
}
