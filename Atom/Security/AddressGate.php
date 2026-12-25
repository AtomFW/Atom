<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\Exception\NotFoundException;
use Atom\HttpFoundation\Request;
use Atom\Modules\AccessGuard\ClientFingerprint;

/**
 * Opens diagnostic pages only for chosen addresses. Everyone else gets the same answer as for a page that does not exist.
 */
final readonly class AddressGate
{
    public const string LOCAL_ONLY = '127.0.0.1,::1';

    /** @var list<string> */
    private array $rules;

    /**
     * @param list<string>|string $allowedIps Addresses and CIDR ranges
     */
    public function __construct(array|string $allowedIps = self::LOCAL_ONLY)
    {
        $rules = \is_array($allowedIps) ? $allowedIps : \explode(',', $allowedIps);
        $this->rules = \array_values(\array_filter(\array_map(\trim(...), $rules), static fn(string $rule): bool => $rule !== ''));
    }

    public function allows(Request $request): bool
    {
        // Behind an unknown proxy every visitor seems to come from the address of the proxy, often 127.0.0.1.
        if ($request->isForwardedByUnknownProxy()) {
            return false;
        }

        $ip = $request->getClientIp('', trustProxy: true);

        return \array_any($this->rules, static fn(string $rule): bool => ClientFingerprint::ipMatchesRule($ip, $rule));
    }

    /**
     * @throws NotFoundException
     */
    public function enforce(Request $request): void
    {
        if (!$this->allows($request)) {
            throw new NotFoundException();
        }
    }
}
