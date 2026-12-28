<?php

namespace App\Support;

/**
 * Signalement des échecs d'authentification au journal système (journald, identifiant « nvr-auth ») : fail2ban les lit et bannit l'adresse source après plusieurs échecs.
 * Seuls figurent l'adresse IP et un identifiant nettoyé : JAMAIS de mot de passe, de code ni de jeton.
 */
final class Security
{
    /** Actions d'audit qui comptent comme un échec d'authentification ou une tentative sur un secret. */
    public const FAILURES = ['login_failed', 'login_blocked', 'login_code_failed', 'totp_failed', 'setup_token_failed', 'display_pair_failed', 'invitation_invalid'];

    /** @var (callable(string):void)|null remplacé par les tests */
    public static $sink = null;

    public static function failure(string $action, ?string $login = null): void
    {
        if (! in_array($action, self::FAILURES, true)) {
            return;
        }
        $ip = request()?->ip();
        $ip = is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'inconnue';
        $who = $login !== null ? preg_replace('/[^A-Za-z0-9._@-]/', '', mb_substr($login, 0, 64)) : '';
        $line = "failed kind=$action ip=$ip".($who !== '' ? " login=$who" : '');
        if (self::$sink) {
            (self::$sink)($line);

            return;
        }
        if (function_exists('openlog') && function_exists('syslog')) {
            @openlog('nvr-auth', LOG_PID, LOG_AUTH);
            @syslog(LOG_WARNING, $line);
            @closelog();
        }
    }
}
