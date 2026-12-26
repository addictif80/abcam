<?php

namespace App\Support;

final class Net
{
    /** Plages privées autorisées pour les caméras (RFC 1918 uniquement ; pas Internet, pas CGNAT/Tailscale). */
    private const PRIVATE = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];

    /** Plages acceptées pour désactiver la vérification TLS LDAP : privées + Tailscale. */
    private const TRUSTED_LINK = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '127.0.0.0/8'];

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

    /**
     * Un hôte (IP littérale ou nom) est « lien de confiance » si TOUTES ses adresses sont privées, Tailscale (100.64.0.0/10, fd7a:115c:a1e0::/48), loopback ou ULA.
     * Sert de garde-fou : on n'accepte de désactiver la vérification TLS (LDAP, SMTP) que pour un serveur joint par un réseau privé, jamais par Internet.
     * Un nom qui ne se résout pas, ou qui pointe aussi vers une adresse publique, est refusé.
     */
    public static function hostIsTrustedLink(string $host): bool
    {
        $host = trim($host, '[]');
        if ($host === '' || strlen($host) > 253) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::addrTrusted($host);
        }
        if (! preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $host)) {
            return false;
        }
        $addrs = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
            $addrs[] = $r['ip'] ?? $r['ipv6'] ?? null;
        }
        if ($addrs === [] && strcasecmp($host, 'localhost') === 0) {
            $addrs = ['127.0.0.1'];
        }
        $addrs = array_filter($addrs);

        return $addrs !== [] && ! array_filter($addrs, fn ($a) => ! self::addrTrusted($a));
    }

    private static function addrTrusted(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return self::isTrustedLinkHost($ip);
        }
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return false;
        }

        return $bin === inet_pton('::1') || (ord($bin[0]) & 0xFE) === 0xFC;      // loopback ou ULA fc00::/7 (dont Tailscale fd7a:115c:a1e0::/48)
    }
}
