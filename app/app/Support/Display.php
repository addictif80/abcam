<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Écran d'affichage appairé (tablette / télévision). Le cookie `nvr_display` (chiffré, HttpOnly, Secure, sans expiration) contient « identifiant.jeton » ;
 * seule l'empreinte du jeton est en base. Il n'ouvre QUE : la configuration de l'écran, les alertes (sans fichier) et les flux des caméras choisies (secondaire ; principal si autorisé).
 * Tout le reste du site exige une session d'utilisateur : ce cookie n'y donne aucun accès.
 */
final class Display
{
    public const COOKIE = 'nvr_display';

    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';        // sans 0 O 1 I L : lisible de loin

    public const SIZES = ['auto', 1, 4, 6, 9, 16];

    public const ROTATE = [0, 10, 15, 30, 60];

    /** Cookie d'écran : 10 ans demandés ; les navigateurs plafonnent (Chrome : 400 jours), d'où le renouvellement à chaque lecture de la configuration (toutes les 30 s) : tant que l'écran est allumé, il ne s'éteint jamais. */
    public static function cookie(string $value): \Symfony\Component\HttpFoundation\Cookie
    {
        return cookie(self::COOKIE, $value, 60 * 24 * 365 * 10, '/', null, true, true, false, 'lax');
    }

    public static function newCode(): string
    {
        $c = '';
        for ($i = 0; $i < 8; $i++) {
            $c .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $c;
    }

    public static function normalizeCode(string $c): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c) ?? '');
    }

    public static function formatCode(string $c): string
    {
        return substr($c, 0, 4).'-'.substr($c, 4, 4);
    }

    /** @return array{0:string,1:string} [jeton en clair, empreinte] */
    public static function mint(): array
    {
        $t = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return [$t, hash('sha256', $t)];
    }

    /** @return array{size:string|int,rotate_s:int,allow_main:bool,clock:bool,names:bool} */
    public static function config(?array $raw): array
    {
        $r = is_array($raw) ? $raw : [];
        $size = $r['size'] ?? 'auto';
        $size = in_array($size, self::SIZES, true) ? $size : (is_numeric($size) && in_array((int) $size, self::SIZES, true) ? (int) $size : 'auto');

        return ['size' => $size, 'rotate_s' => in_array($rot = (int) ($r['rotate_s'] ?? 0), self::ROTATE, true) ? $rot : 0, 'allow_main' => (bool) ($r['allow_main'] ?? false),
            'clock' => (bool) ($r['clock'] ?? true), 'names' => (bool) ($r['names'] ?? true)];
    }

    /** Écran identifié par le cookie, ou null (cookie absent, faux, révoqué, hors réseau autorisé). Met à jour « vu pour la dernière fois » au plus une fois par minute. */
    public static function fromRequest(Request $request): ?object
    {
        $v = $request->cookie(self::COOKIE);
        if (! is_string($v) || ! preg_match('/^(\d{1,12})\.([A-Za-z0-9_-]{43})$/', $v, $m)) {
            return null;
        }
        $d = DB::table('displays')->where('id', (int) $m[1])->first();
        if (! $d || $d->revoked_at !== null || ! hash_equals((string) $d->token_hash, hash('sha256', $m[2]))) {
            return null;
        }
        if (! self::ipAllowed($d, (string) $request->ip())) {
            return null;
        }
        $now = now('UTC');
        if (! $d->last_seen_at || $now->getTimestamp() - \Carbon\CarbonImmutable::parse($d->last_seen_at, 'UTC')->getTimestamp() >= 60 || $d->last_ip !== $request->ip()) {
            DB::table('displays')->where('id', $d->id)->update(['last_seen_at' => $now, 'last_ip' => substr((string) $request->ip(), 0, 45), 'last_ua' => substr(preg_replace('/[\x00-\x1f]/', '', (string) $request->userAgent()), 0, 120)]);
            $d->last_ip = $request->ip();
        }

        return $d;
    }

    public static function ipAllowed(object $d, string $ip): bool
    {
        $nets = array_values(array_filter(array_map('trim', explode(',', (string) ($d->networks ?? '')))));

        return $nets === [] || IpUtils::checkIp($ip, $nets);
    }

    /** Caméras de l'écran qui existent encore et sont activées. @return list<int> */
    public static function cameraIds(object $d): array
    {
        $want = array_map('intval', json_decode((string) $d->camera_ids, true) ?: []);
        if ($want === []) {
            return [];
        }

        return DB::table('cameras')->whereIn('id', $want)->where('enabled', true)->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    public static function purgeExpired(): void
    {
        DB::table('display_pairings')->where('expires_at', '<', now('UTC'))->delete();
    }
}
