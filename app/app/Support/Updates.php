<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Mises à jour : le processus web n'exécute RIEN et n'a aucun droit root. Il lit l'état écrit par le service root `nvr-update` et dépose une demande (action + version validée)
 * dans un dossier surveillé par systemd ; le service revalide tout (propriétaire du fichier, taille, version existante, plus récente, descendante de la version installée).
 */
final class Updates
{
    public const VERSION_RE = '/^v\d{1,4}\.\d{1,4}\.\d{1,4}$/D';                 // « D » : pas de saut de ligne final toléré

    /** @return array<string,mixed> */
    public static function status(): array
    {
        $f = rtrim((string) config('nvr.update_state_dir'), '/').'/status.json';
        $raw = is_file($f) && is_readable($f) ? @file_get_contents($f) : false;
        $j = $raw ? json_decode($raw, true) : null;

        return is_array($j) ? $j : [];
    }

    private static function requestFile(): string
    {
        return rtrim((string) config('nvr.update_req_dir'), '/').'/request.json';
    }

    public static function pending(): bool
    {
        return is_file(self::requestFile());
    }

    public static function running(?array $st = null): bool
    {
        $st ??= self::status();

        return ($st['state'] ?? null) === 'running' || self::pending();
    }

    /** Dépose une demande. @return bool false si une demande est déjà en attente ou si le dossier est inaccessible */
    public static function request(string $action, ?string $version, string $by): bool
    {
        if (! in_array($action, ['check', 'apply'], true) || ($action === 'apply' && ($version === null || preg_match(self::VERSION_RE, $version) !== 1))) {
            return false;
        }
        $dir = rtrim((string) config('nvr.update_req_dir'), '/');
        if (! is_dir($dir) || ! is_writable($dir) || self::pending()) {
            return false;
        }
        $tmp = $dir.'/.req-'.bin2hex(random_bytes(6));
        $body = json_encode(['action' => $action, 'version' => $action === 'apply' ? $version : null, 'by' => preg_replace('/[^A-Za-z0-9._@-]/', '', $by), 'at' => now('UTC')->format('Y-m-d\TH:i:s\Z')]);
        if (@file_put_contents($tmp, $body, LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0640);

        return @rename($tmp, self::requestFile());                                // atomique : le service ne voit jamais un fichier à moitié écrit
    }

    /** @return list<string> alertes pour les administrateurs : résultat d'une mise à jour, nouvelle version. */
    public static function alerts(?array $st = null): array
    {
        $st ??= self::status();
        $out = [];
        $r = $st['run'] ?? [];
        if (in_array($st['state'] ?? null, ['failed', 'rolled_back'], true) && ! empty($r['id'])) {
            $out['run-'.$r['id']] = $st['state'] === 'failed'
                ? 'Mise à jour '.($r['version'] ?? '').' : ÉCHEC et retour arrière impossible — intervention manuelle nécessaire.'
                : 'Mise à jour '.($r['version'] ?? '').' annulée automatiquement (retour à la version précédente) : '.mb_substr((string) ($r['error'] ?? ''), 0, 160);
        }
        if (! empty($st['available']['version'])) {
            $out['avail-'.$st['available']['version']] = 'Nouvelle version '.$st['available']['version'].' disponible (Administration → Mises à jour).';
        }

        return $out;
    }

    public static function stale(?array $st = null): bool
    {
        $at = ($st ?? self::status())['checked_at'] ?? null;

        return ! $at || CarbonImmutable::now('UTC')->diffInHours(CarbonImmutable::parse($at, 'UTC'), true) > 48;
    }
}
