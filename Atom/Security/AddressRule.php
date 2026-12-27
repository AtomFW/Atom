<?php

declare(strict_types=1);

namespace Atom\Security;

/**
 * Compares IPv4 and IPv6 addresses with an address or a CIDR range (`192.0.2.0/24`, `2001:db8::/32`, `203.0.113.5`).
 */
final readonly class AddressRule
{
    /**
     * Tells whether the address is the one from the rule or belongs to its range. A wrong address or rule never matches.
     */
    public static function matches(string $clientIp, string $ipOrCidrRule): bool
    {
        $ip = \trim($clientIp);
        $rule = \trim($ipOrCidrRule);
        if ($ip === '' || $rule === '') {
            return false;
        }

        if (!\str_contains($rule, '/')) {
            $ipBin = \filter_var($ip, \FILTER_VALIDATE_IP) !== false ? \inet_pton($ip) : false;
            $ruleBin = \filter_var($rule, \FILTER_VALIDATE_IP) !== false ? \inet_pton($rule) : false;
            if (\is_string($ipBin) && \is_string($ruleBin)) {
                return $ipBin === $ruleBin;
            }
            return \strcasecmp($ip, $rule) === 0;
        }

        [$subnet, $bitsStr] = \explode('/', $rule, 2);
        $subnet = \trim($subnet);
        $bitsStr = \trim($bitsStr);
        if (!\ctype_digit($bitsStr) || \filter_var($ip, \FILTER_VALIDATE_IP) === false || \filter_var($subnet, \FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $ipBin = \inet_pton($ip);
        $subBin = \inet_pton($subnet);
        if (!\is_string($ipBin) || !\is_string($subBin) || \strlen($ipBin) !== \strlen($subBin)) {
            return false;
        }

        $maxBits = \strlen($ipBin) * 8;
        $prefixBits = \clamp((int) $bitsStr, 0, $maxBits);
        if ($prefixBits === 0) {
            return true;
        }

        $fullBytes = \intdiv($prefixBits, 8);
        $remBits = $prefixBits % 8;

        if ($fullBytes > 0 && \substr($ipBin, 0, $fullBytes) !== \substr($subBin, 0, $fullBytes)) {
            return false;
        }

        if ($remBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remBits)) & 0xFF;
        return ((\ord($ipBin[$fullBytes]) & $mask) === (\ord($subBin[$fullBytes]) & $mask));
    }
}
