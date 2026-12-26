<?php

namespace App\Support\Push;

use App\Models\User;
use App\Support\Auth\Devices;
use App\Support\Crypto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Abonnements Web Push : le secret `auth` est chiffré, l'adresse n'est jamais renvoyée aux clients. */
final class Subscriptions
{
    public const MAX_PER_USER = 10;

    public static function hash(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    /** @param array<string,mixed> $in  @return list<string> erreurs */
    public static function validate(array $in): array
    {
        $e = [];
        $ep = $in['endpoint'] ?? null;
        $k = $in['keys'] ?? [];
        if (! is_string($ep) || ! PushEndpoint::valid($ep)) {
            $e[] = 'Adresse de notification refusée (service inconnu).';
        }
        if (! is_array($k) || ! is_string($k['p256dh'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]{80,90}$/', $k['p256dh'])) {
            $e[] = 'Clé de chiffrement invalide.';
        }
        if (! is_array($k) || ! is_string($k['auth'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]{16,24}$/', $k['auth'])) {
            $e[] = 'Secret d\'authentification invalide.';
        }
        $exp = $in['expirationTime'] ?? null;
        if ($exp !== null && ! is_numeric($exp)) {
            $e[] = 'Date d\'expiration invalide.';
        }

        return $e;
    }

    /** Enregistre (ou met à jour) l'abonnement de `$u`. Une même adresse ne peut appartenir qu'à une personne : la dernière à la présenter la reprend. */
    public static function upsert(User $u, array $in, Request $r): int
    {
        $hash = self::hash($in['endpoint']);
        $exp = isset($in['expirationTime']) && $in['expirationTime'] ? now('UTC')->setTimestamp((int) ($in['expirationTime'] / 1000))->format('Y-m-d H:i:s') : null;
        $row = ['user_id' => $u->id, 'endpoint' => $in['endpoint'], 'p256dh' => $in['keys']['p256dh'], 'auth' => Crypto::fromConfig()->encrypt($in['keys']['auth'], 'push_subscriptions.auth.'.$hash),
            'label' => Devices::label((string) $r->userAgent()), 'expires_at' => $exp, 'failures' => 0];
        $existing = DB::table('push_subscriptions')->where('endpoint_hash', $hash)->first();
        if ($existing) {
            DB::table('push_subscriptions')->where('id', $existing->id)->update($row);

            return $existing->id;
        }
        $id = DB::table('push_subscriptions')->insertGetId($row + ['endpoint_hash' => $hash]);
        $extra = DB::table('push_subscriptions')->where('user_id', $u->id)->orderByDesc('id')->pluck('id')->slice(self::MAX_PER_USER);
        if ($extra->isNotEmpty()) {
            DB::table('push_subscriptions')->whereIn('id', $extra)->delete();                      // on garde les plus récents
        }

        return $id;
    }

    /** @return array{endpoint:string,p256dh:string,auth:string}|null */
    public static function plain(int $id): ?array
    {
        $s = DB::table('push_subscriptions')->where('id', $id)->first();
        if (! $s) {
            return null;
        }
        $auth = Crypto::fromConfig()->decrypt($s->auth, 'push_subscriptions.auth.'.$s->endpoint_hash);

        return $auth ? ['endpoint' => $s->endpoint, 'p256dh' => $s->p256dh, 'auth' => $auth] : null;
    }
}
