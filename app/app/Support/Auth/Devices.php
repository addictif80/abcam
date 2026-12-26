<?php

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;

/**
 * Appareils d'une personne : (1) connexion persistante, (2) « appareil de confiance » (pas de code par e-mail pendant 30 jours).
 * Cookie `nvr_dev` = « sélecteur.validateur » : le sélecteur (public) retrouve la ligne, le validateur (256 bits aléatoires) n'est conservé que haché.
 * Le validateur est RENOUVELÉ à chaque usage ; un sélecteur connu avec un mauvais validateur = jeton rejoué ou volé : l'appareil est révoqué.
 * La connexion persistante est glissante : 90 jours d'inactivité au plus. Le cookie est chiffré par Laravel, Secure, HttpOnly, SameSite=Lax.
 */
final class Devices
{
    public const COOKIE = 'nvr_dev';
    public const PERSIST_DAYS = 90;
    public const TRUST_DAYS = 30;

    private static function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s');
    }

    private static function hash(string $validator): string
    {
        return hash('sha256', $validator);
    }

    public static function label(string $ua): string
    {
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'OPR/') => 'Opera', str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => 'Chrome', str_contains($ua, 'Safari/') => 'Safari', default => 'Navigateur',
        };
        $os = match (true) {
            str_contains($ua, 'Android') => 'Android', str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS', str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS') => 'macOS', str_contains($ua, 'Linux') => 'Linux', default => 'système inconnu',
        };

        return mb_substr("$browser sur $os", 0, 120);
    }

    /** Ligne de l'appareil désigné par le cookie, sans contrôle du validateur (identification seulement). */
    private static function parse(Request $r): ?array
    {
        $v = $r->cookie(self::COOKIE);
        if (! is_string($v) || ! preg_match('/^([A-Za-z0-9]{24})\.([A-Za-z0-9]{43})$/', $v, $m)) {
            return null;
        }

        return [$m[1], $m[2]];
    }

    /** Appareil valide pour ce cookie : validateur correct, non révoqué. Un validateur faux sur un sélecteur connu révoque l'appareil. */
    public static function current(Request $r): ?object
    {
        [$sel, $val] = self::parse($r) ?? [null, null];
        if ($sel === null) {
            return null;
        }
        $d = DB::table('user_devices')->where('selector', $sel)->first();
        if (! $d || $d->revoked_at !== null) {
            return null;
        }
        if (! hash_equals($d->validator_hash, self::hash($val))) {
            DB::table('user_devices')->where('id', $d->id)->update(['revoked_at' => self::now()]);
            \App\Support\Audit::record('device_token_reuse', $d->user_id, null, 'jeton d\'appareil rejoué ou volé : appareil révoqué');
            self::forget();

            return null;
        }

        return $d;
    }

    private static function queue(string $selector, string $validator, int $days): void
    {
        Cookie::queue(Cookie::make(self::COOKIE, $selector.'.'.$validator, $days * 1440, '/', null, true, true, false, 'lax'));
    }

    public static function forget(): void
    {
        Cookie::queue(Cookie::forget(self::COOKIE));
    }

    private static function newValidator(): string
    {
        return substr(strtr(base64_encode(random_bytes(33)), '+/=', 'abc'), 0, 43);
    }

    /** Crée ou met à jour l'appareil courant de `$u`. @return object la ligne */
    public static function grant(User $u, Request $r, bool $persist, bool $trust): ?object
    {
        if (! $persist && ! $trust) {
            return null;
        }
        $cur = self::current($r);
        $cur = $cur && $cur->user_id === $u->id ? $cur : null;
        $validator = self::newValidator();
        $set = ['validator_hash' => self::hash($validator), 'last_used_at' => self::now(), 'ip' => $r->ip()];
        if ($persist) {
            $set['persist_until'] = now('UTC')->addDays(self::PERSIST_DAYS)->format('Y-m-d H:i:s');
        }
        if ($trust) {
            $set['trusted_until'] = now('UTC')->addDays(self::TRUST_DAYS)->format('Y-m-d H:i:s');
        }
        if ($cur) {
            DB::table('user_devices')->where('id', $cur->id)->update($set);
            $selector = $cur->selector;
            $id = $cur->id;
        } else {
            $selector = substr(strtr(base64_encode(random_bytes(18)), '+/=', 'abc'), 0, 24);
            $id = DB::table('user_devices')->insertGetId($set + ['user_id' => $u->id, 'selector' => $selector, 'label' => self::label((string) $r->userAgent()), 'created_at' => self::now()]);
        }
        $row = DB::table('user_devices')->where('id', $id)->first();
        self::queue($selector, $validator, $persist || $row->persist_until ? self::PERSIST_DAYS : self::TRUST_DAYS);

        return $row;
    }

    /** Connexion persistante : renvoie l'utilisateur et renouvelle le jeton, ou null. */
    public static function resume(Request $r): ?User
    {
        $d = self::current($r);
        if (! $d || $d->persist_until === null || $d->persist_until < self::now()) {
            return null;
        }
        $u = User::find($d->user_id);
        if (! $u || $u->isDisabled()) {
            return null;
        }
        $validator = self::newValidator();
        DB::table('user_devices')->where('id', $d->id)->update([
            'validator_hash' => self::hash($validator), 'last_used_at' => self::now(), 'ip' => $r->ip(),
            'persist_until' => now('UTC')->addDays(self::PERSIST_DAYS)->format('Y-m-d H:i:s'),
        ]);
        self::queue($d->selector, $validator, self::PERSIST_DAYS);

        return $u;
    }

    public static function trusted(User $u, Request $r): bool
    {
        $d = self::current($r);

        return $d !== null && $d->user_id === $u->id && $d->trusted_until !== null && $d->trusted_until > self::now();
    }

    /** @return \Illuminate\Support\Collection<int,object> */
    public static function listFor(User $u)
    {
        return DB::table('user_devices')->where('user_id', $u->id)->whereNull('revoked_at')->orderByDesc('last_used_at')->get();
    }

    public static function revoke(int $id, int $userId): bool
    {
        return DB::table('user_devices')->where('id', $id)->where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => self::now()]) === 1;
    }

    public static function revokeAll(int $userId): int
    {
        return DB::table('user_devices')->where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => self::now()]);
    }
}
