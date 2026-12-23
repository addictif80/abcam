<?php

namespace App\Support;

final class Net
{
    /** Plages privées autorisées pour les caméras (RFC 1918 uniquement ; pas Internet, pas CGNAT/Tailscale). */
    private const PRIVATE = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];

    /** Plages acceptées pour désactiver la vérification TLS LDAP : privées + Tailscale. */
    private const TRUSTED_LINK = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10'];

    public static function validCidr(string $cidr): bool
    {
        if (! preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $cidr, $m)) {
            return false;
        }

        return filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && (int) $m[2] >= 0 && (int) $m[2] <= 32;
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        if (! self::validCidr($cidr) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        [$net, $bits] = explode('/', $cidr);
        $mask = (int) $bits === 0 ? 0 : (~0 << (32 - (int) $bits)) & 0xFFFFFFFF;

        return (ip2long($ip) & $mask) === (ip2long($net) & $mask);
    }

    /** Un sous-réseau est « privé autorisé » s'il est entièrement contenu dans une plage RFC 1918 et pas plus large qu'un /16. */
    public static function isAllowedScanSubnet(string $cidr): bool
    {
        if (! self::validCidr($cidr)) {
            return false;
        }
        [$net, $bits] = explode('/', $cidr);
        if ((int) $bits < 16) {
            return false;
        }
        foreach (self::PRIVATE as $range) {
            if (self::inCidr($net, $range)) {
                return true;
            }
        }

        return false;
    }

    public static function isTrustedLinkHost(string $ip): bool
    {
        foreach (self::TRUSTED_LINK as $range) {
            if (self::inCidr($ip, $range)) {
                return true;
            }
        }

        return false;
    }
}
