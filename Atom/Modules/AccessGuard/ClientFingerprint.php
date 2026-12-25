<?php

declare(strict_types=1);

namespace Atom\Modules\AccessGuard;

use Atom\HttpFoundation\Request;
use SensitiveParameter;

/**
 * Stateless client & TLS/HTTP signature fingerprinter (`O(1)` CPU/memory) + IPv4/IPv6 CIDR matcher.
 */
final readonly class ClientFingerprint
{
    /**
     * Extracts an explicit upstream/TLS fingerprint header (`X-Client-Fingerprint`, `X-JA4-Fingerprint`, `X-JA3-Fingerprint`)
     * when present, and computes a deterministic 32-hex HTTP client fingerprint hash from normalized client traits.
     *
     * @return array{explicit: string, computed: string, effective: string}
     */
    public static function resolve(
        Request $request,
        #[SensitiveParameter]
        string $salt = 'atom-access-guard-fp-v1',
    ): array {
        $explicitRaw = $request->getHeader('X-Client-Fingerprint')
            ?? $request->getHeader('X-JA4-Fingerprint')
            ?? $request->getHeader('X-JA3-Fingerprint')
            ?? $request->getHeader('X-Fingerprint')
            ?? '';

        $explicit = \strtolower(\trim((string) $explicitRaw));
        $computed = self::computeFromRequest($request, $salt);

        return [
            'explicit' => $explicit,
            'computed' => $computed,
            // A client could otherwise use the identifier of someone else.
            'effective' => $explicit !== '' && $request->isFromTrustedProxy() ? $explicit : $computed,
        ];
    }

    /**
     * Computes a deterministic 32-char hex client fingerprint from normalized HTTP client headers.
     */
    public static function computeFromRequest(
        Request $request,
        #[SensitiveParameter]
        string $salt = 'atom-access-guard-fp-v1',
    ): string {
        $ua = \strtolower(\trim($request->getUserAgent()));
        $acceptLang = \strtolower(\trim((string) ($request->getHeader('Accept-Language') ?? '')));
        $acceptEnc = \strtolower(\trim((string) ($request->getHeader('Accept-Encoding') ?? '')));
        $secChUa = \strtolower(\trim((string) ($request->getHeader('Sec-CH-UA') ?? '')));
        $secPlatform = \strtolower(\trim((string) ($request->getHeader('Sec-CH-UA-Platform') ?? '')));
        $secMobile = \strtolower(\trim((string) ($request->getHeader('Sec-CH-UA-Mobile') ?? '')));

        $material = \implode('|', [$ua, $acceptLang, $acceptEnc, $secChUa, $secPlatform, $secMobile]);
        $key = \hash_hkdf('sha256', $salt !== '' ? $salt : 'atom-access-guard-fp-v1', 32, 'atom-fp-v1');

        return \substr(\hash_hmac('sha256', $material, $key), 0, 32);
    }

    /**
     * Returns the ISO-3166-1 alpha-2 country code (`PL`, `US`, `T1` for Tor) found by the web server or by a trusted
     * proxy, or an empty text when nobody reliable gave it.
     */
    public static function resolveCountryCode(Request $request): string
    {
        $server = $request->getServerParams();
        foreach (['GEOIP_COUNTRY_CODE', 'GEOIP_COUNTRY_ISO_CODE', 'MM_COUNTRY_CODE'] as $key) {
            $code = self::normalizeCountry($server[$key] ?? null);
            if ($code !== '') {
                return $code;
            }
        }

        return $request->isFromTrustedProxy() ? self::claimedCountryCode($request) : '';
    }

    /**
     * Returns the country from the headers, which any client can send. Use it only to refuse, never to let in.
     */
    public static function claimedCountryCode(Request $request): string
    {
        foreach (['CF-IPCountry', 'CloudFront-Viewer-Country', 'X-Country-Code', 'X-Geo-Country', 'Fastly-Client-Country'] as $header) {
            $code = self::normalizeCountry($request->getHeader($header));
            if ($code !== '') {
                return $code;
            }
        }

        return '';
    }

    private static function normalizeCountry(mixed $raw): string
    {
        $code = \is_string($raw) ? \strtoupper(\trim($raw)) : '';

        return $code !== 'XX' && \preg_match('/^[A-Z0-9]{2}$/D', $code) === 1 ? $code : '';
    }

    /**
     * Returns the Autonomous System Number (`AS12345`) found by the web server or by a trusted proxy.
     */
    public static function resolveAsn(Request $request): string
    {
        $asn = self::normalizeAsn($request->getServerParams()['GEOIP_ASN'] ?? null);

        return $asn === '' && $request->isFromTrustedProxy() ? self::claimedAsn($request) : $asn;
    }

    /**
     * Returns the number from the headers, which any client can send. Use it only to refuse, never to let in.
     */
    public static function claimedAsn(Request $request): string
    {
        return self::normalizeAsn($request->getHeader('CF-IPAsn') ?? $request->getHeader('X-ASN'));
    }

    private static function normalizeAsn(mixed $raw): string
    {
        $clean = \is_scalar($raw) ? \strtoupper(\trim((string) $raw)) : '';

        return \preg_match('/^(?:AS)?(\d+)$/D', $clean, $match) === 1 ? 'AS' . $match[1] : '';
    }

    /**
     * Fast binary IPv4 & IPv6 exact IP or CIDR subnet matcher (`192.0.2.0/24`, `2001:db8::/32`, `203.0.113.5`).
     */
    public static function ipMatchesRule(string $clientIp, string $ipOrCidrRule): bool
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
