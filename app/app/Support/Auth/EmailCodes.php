<?php

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Code de connexion envoyé par e-mail : 6 chiffres, valable 10 minutes, À USAGE UNIQUE, empreinte HMAC en base (jamais le code),
 * 5 essais par code, 3 envois par défi avec 30 s entre deux, un seul défi actif par personne.
 */
final class EmailCodes
{
    public const TTL = 600;
    public const MAX_ATTEMPTS = 5;
    public const MAX_SENDS = 3;
    public const RESEND_DELAY = 30;

    public static function hash(string $code): string
    {
        return hash_hmac('sha256', 'login-code|'.$code, (string) config('app.key'));
    }

    /** Crée (ou remplace) le défi et renvoie le code en clair, à envoyer. Les envois précédents du même défi restent comptés. */
    public static function issue(User $u): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = now('UTC');
        $old = DB::table('login_codes')->where('user_id', $u->id)->first();
        $fresh = ! $old || $old->used_at !== null || $old->expires_at < $now->format('Y-m-d H:i:s');
        $row = ['code_hash' => self::hash($code), 'expires_at' => $now->copy()->addSeconds(self::TTL)->format('Y-m-d H:i:s'), 'attempts' => 0,
            'sends' => $fresh ? 1 : $old->sends + 1, 'last_sent_at' => $now->format('Y-m-d H:i:s'), 'used_at' => null];
        DB::table('login_codes')->updateOrInsert(['user_id' => $u->id], $row + ($fresh ? ['created_at' => $now->format('Y-m-d H:i:s')] : []));

        return $code;
    }

    /** Un renvoi est-il permis ? @return string|null raison du refus */
    public static function resendBlocked(User $u): ?string
    {
        $c = DB::table('login_codes')->where('user_id', $u->id)->first();
        if (! $c || $c->used_at !== null || $c->expires_at < now('UTC')->format('Y-m-d H:i:s')) {
            return null;                                                           // défi expiré : un nouveau départ est permis (c'est un nouveau défi)
        }
        if ($c->sends >= self::MAX_SENDS) {
            return 'Nombre d\'envois atteint : reconnectez-vous pour recevoir un nouveau code.';
        }
        if (strtotime($c->last_sent_at.' UTC') + self::RESEND_DELAY > now()->timestamp) {
            return 'Patientez quelques secondes avant de redemander un code.';
        }

        return null;
    }

    /** @return 'ok'|'bad'|'locked'|'expired' */
    public static function verify(User $u, string $code): string
    {
        $c = DB::table('login_codes')->where('user_id', $u->id)->first();
        $now = now('UTC')->format('Y-m-d H:i:s');
        if (! $c || $c->used_at !== null || $c->expires_at < $now) {
            return 'expired';
        }
        if ($c->attempts >= self::MAX_ATTEMPTS) {
            return 'locked';
        }
        // Chaque essai est compté AVANT la comparaison : des requêtes parallèles ne peuvent pas dépasser la limite.
        $n = DB::table('login_codes')->where('id', $c->id)->where('attempts', $c->attempts)->update(['attempts' => $c->attempts + 1]);
        if ($n !== 1) {
            return 'bad';
        }
        if (! hash_equals($c->code_hash, self::hash($code))) {
            return 'bad';
        }

        // Usage unique, atomique : un seul gagnant même si le bon code est soumis deux fois en parallèle.
        return DB::table('login_codes')->where('id', $c->id)->whereNull('used_at')->update(['used_at' => $now]) === 1 ? 'ok' : 'expired';
    }
}
