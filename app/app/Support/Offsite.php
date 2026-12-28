<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Copie hors site « à la volée » vers un partage SMB (le travail est fait par nvr-core, fichiers chiffrés avant l'envoi).
 * Ici : réglages (mot de passe et clé de chiffrement chiffrés en base, jamais renvoyés au navigateur), mise en file des éléments verrouillés, lecture de l'état.
 */
final class Offsite
{
    /** Même motif que les routes de service des fichiers : rien d'autre ne peut entrer dans la file. */
    private const EVENT_FILE = '#^ev/cam\d{1,6}/\d{8}T\d{6}Z_\d{1,12}(?:_t|_b)?\.(?:jpg|mp4)$#';

    private const SEGMENT_FILE = '#^rec/cam\d{1,6}/[A-Za-z0-9_./-]{1,120}\.mp4$#';

    public static function enabled(): bool
    {
        return Settings::get('offsite_enabled', '0') === '1' && Settings::has('offsite_host') && Settings::has('offsite_key');
    }

    /** @return array{host:string,port:int,user:string,share:string,folder:string,kbps:int,enabled:bool,has_password:bool,has_key:bool} (jamais de secret) */
    public static function view(): array
    {
        return ['host' => (string) Settings::get('offsite_host', ''), 'port' => (int) Settings::get('offsite_port', '445'), 'user' => (string) Settings::get('offsite_user', ''),
            'share' => (string) Settings::get('offsite_share', ''), 'folder' => (string) Settings::get('offsite_folder', ''), 'kbps' => (int) Settings::get('offsite_kbps', '0'),
            'enabled' => Settings::get('offsite_enabled', '0') === '1', 'has_password' => Settings::has('offsite_password'), 'has_key' => Settings::has('offsite_key')];
    }

    /** Envoyé à nvr-core à chaque synchronisation (en mémoire seulement). null = copie coupée. */
    public static function forCore(): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        return ['enabled' => true, 'host' => (string) Settings::get('offsite_host'), 'port' => (int) Settings::get('offsite_port', '445'), 'user' => (string) Settings::get('offsite_user'),
            'password' => (string) Settings::get('offsite_password'), 'share' => (string) Settings::get('offsite_share'), 'folder' => (string) Settings::get('offsite_folder', ''),
            'key' => (string) Settings::get('offsite_key'), 'kbps' => (int) Settings::get('offsite_kbps', '0')];
    }

    /** Fichiers d'un événement (image, vignette, image annotée, clip) : mis en file dès le verrouillage. */
    public static function enqueueEvent(object $e): void
    {
        if (! self::enabled()) {
            return;
        }
        foreach (['image_path', 'thumb_path', 'bbox_image_path', 'clip_path'] as $k) {
            $p = $e->{$k} ?? null;
            if (is_string($p) && preg_match(self::EVENT_FILE, $p) === 1) {
                self::push($p);
            }
        }
    }

    /** Segments verrouillés d'une plage (appelé après avoir posé le verrou). */
    public static function enqueueSegments(int $cameraId, string $from, string $to): void
    {
        if (! self::enabled()) {
            return;
        }
        foreach (DB::table('segments')->where('camera_id', $cameraId)->where('locked', true)->where('start_at', '<', $to)->where('end_at', '>', $from)->limit(2000)->pluck('path') as $p) {
            if (is_string($p) && preg_match(self::SEGMENT_FILE, $p) === 1) {
                self::push($p);
            }
        }
    }

    private static function push(string $path): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s.v');
        DB::table('offsite_files')->insertOrIgnore(['root' => 'vol', 'path' => $path, 'kind' => str_starts_with($path, 'rec/') ? 'segment' : 'event', 'prio' => 2, 'state' => 'pending',
            'attempts' => 0, 'queued_at' => $now, 'next_try_at' => $now]);
    }

    /** @return array<string,mixed> */
    public static function state(string $key): array
    {
        $v = DB::table('offsite_state')->where('k', $key)->value('v');
        $j = is_string($v) ? json_decode($v, true) : null;

        return is_array($j) ? $j : [];
    }

    /** Alertes calculées par nvr-core (une seule règle) + disparition du service lui-même. @return list<string> */
    public static function alerts(): array
    {
        if (Settings::get('offsite_enabled', '0') !== '1') {
            return [];
        }
        $s = self::state('status');
        $at = $s['at'] ?? null;
        if (! $at || now('UTC')->getTimestamp() - \Carbon\CarbonImmutable::parse($at, 'UTC')->getTimestamp() > 15 * 60) {
            return ['le service de copie hors site ne répond plus (nvr-core arrêté ou en panne)'];
        }

        return array_values(array_filter(array_map('strval', $s['alerts'] ?? [])));
    }

    /** Messages lisibles pour les codes courts de nvr-core. */
    public const CODES = [
        'network' => 'Serveur injoignable (adresse, port 445, pare-feu ou Tailscale ?).',
        'auth' => 'Utilisateur ou mot de passe refusé par le serveur.',
        'share' => 'Ce partage n\'existe pas sur le serveur.',
        'perm' => 'Accès refusé : ce compte n\'a pas le droit d\'écrire à cet endroit.',
        'notfound' => 'Dossier introuvable.',
        'full' => 'Plus de place sur la destination.',
        'protocol' => 'Réponse inattendue du serveur.',
        'exists' => 'Cet élément existe déjà.',
        'config' => 'La copie hors site n\'est pas configurée.',
    ];
}
