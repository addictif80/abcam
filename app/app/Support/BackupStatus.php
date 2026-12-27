<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** État de la sauvegarde hors site, écrit par le service nvr-backup (jamais de secret dedans) ; demandes d'action déposées pour le service. */
final class BackupStatus
{
    public const ACTIONS = ['run', 'check', 'restore-test', 'verify'];

    public const STALE_HOURS = 36;

    /** @return array<string,mixed> */
    public static function read(): array
    {
        $f = (string) config('nvr.backup_status_file');
        $raw = is_file($f) && is_readable($f) ? @file_get_contents($f) : false;
        $j = $raw ? json_decode($raw, true) : null;

        return is_array($j) ? $j : [];
    }

    /** Même règle que nvr_core.backup.alerts (testée des deux côtés). @return list<string> */
    public static function alerts(array $s, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        if (empty($s['configured'])) {
            return [];
        }
        $out = [];
        $b = $s['backup'] ?? [];
        $last = $b['last_ok_at'] ?? null;
        $age = $last ? ($now->getTimestamp() - CarbonImmutable::parse($last, 'UTC')->getTimestamp()) / 3600 : null;
        if ($age === null || $age > self::STALE_HOURS) {
            $out[] = 'aucune sauvegarde réussie depuis '.($age === null ? 'toujours' : (int) $age.' h');
        }
        if (($b['ok'] ?? null) === false) {
            $out[] = 'dernière sauvegarde en échec ('.($b['error'] ?? '?').')';
        }
        foreach (['check' => 'contrôle du dépôt', 'restore_test' => 'essai de restauration'] as $k => $label) {
            if (($s[$k]['ok'] ?? null) === false) {
                $out[] = "$label en échec (".($s[$k]['error'] ?? '?').')';
            }
        }
        $i = $s['integrity'] ?? [];
        if (($i['ok'] ?? null) === false) {
            $out[] = 'INTÉGRITÉ : '.(empty($i['chain_ok']) ? 'chaîne rompue' : (empty($i['anchor_ok']) ? 'ancre hors site absente de la chaîne' : (int) ($i['mismatched_n'] ?? 0).' fichier(s) modifié(s), '.(int) ($i['missing_n'] ?? 0).' disparu(s)'));
        }

        return $out;
    }

    /** Dépose une demande pour le service (jamais d'exécution ici : le processus web n'a aucun droit). @return bool false si déjà demandée ou dossier inaccessible */
    public static function request(string $action): bool
    {
        if (! in_array($action, self::ACTIONS, true)) {
            return false;
        }
        $dir = (string) config('nvr.backup_request_dir');
        if (! is_dir($dir) || ! is_writable($dir)) {
            return false;
        }
        $f = $dir.'/'.$action;
        if (file_exists($f)) {
            return false;
        }

        return @file_put_contents($f, now('UTC')->format('c')."\n", LOCK_EX) !== false;
    }
}
