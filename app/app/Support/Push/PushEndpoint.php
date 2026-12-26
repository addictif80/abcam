<?php

namespace App\Support\Push;

/**
 * Adresse d'un service de notification (FCM, Mozilla, Apple, Microsoft). Le serveur POSTe vers cette adresse : c'est une requête sortante pilotée par le client,
 * donc liste fermée de services connus, HTTPS, port 443, jamais d'IP littérale ni d'identifiants dans l'URL (sinon on pourrait viser le réseau interne).
 */
final class PushEndpoint
{
    private const SUFFIXES = ['fcm.googleapis.com', 'android.googleapis.com', 'push.services.mozilla.com', 'push.apple.com', 'notify.windows.com', 'push.microsoft.com'];

    public static function valid(string $url): bool
    {
        if (strlen($url) > 700 || preg_match('/[\x00-\x20\x7f"\'<>\\\\]/', $url)) {
            return false;
        }
        $p = parse_url($url);
        if (! is_array($p) || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) {
            return false;
        }
        $host = strtolower((string) ($p['host'] ?? ''));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false || str_contains($host, '[')) {
            return false;
        }
        $extra = array_filter(array_map('trim', explode(',', (string) config('nvr.push_extra_hosts', ''))));      // essais uniquement (serveur de test local) : tout port, nom seulement
        if (in_array($host, $extra, true)) {
            return true;
        }
        if (isset($p['port']) && (int) $p['port'] !== 443) {
            return false;
        }
        foreach (self::SUFFIXES as $s) {
            if ($host === $s || str_ends_with($host, '.'.$s)) {
                return true;
            }
        }

        return false;
    }
}
