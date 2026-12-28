<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Invitations par e-mail pour des comptes de l'annuaire EXISTANTS. Le lien n'authentifie personne et n'ouvre aucun accès par lui-même : il sert à appliquer des droits par caméra
 * PRÉPARÉS quand le compte invité se connecte avec son mot de passe habituel (annuaire + code par e-mail). Usage unique, 48 h, jeton jamais stocké ni journalisé.
 */
final class Invitations
{
    public const TTL_HOURS = 48;

    public const MAX_SENDS = 5;

    public const RESEND_GAP_S = 300;

    private const SESSION_TTL_S = 3600;

    /** @return array{0:string,1:string} [jeton, empreinte] */
    public static function mint(): array
    {
        $t = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return [$t, hash('sha256', $t)];
    }

    public static function url(string $token): ?string
    {
        $domain = (string) Settings::get('domain', '');

        return preg_match('/^[A-Za-z0-9.-]{1,253}$/', $domain) === 1 ? 'https://'.$domain.'/invitation/'.$token : null;
    }

    public static function byToken(string $token): ?object
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) {
            return null;
        }

        return DB::table('invitations')->where('token_hash', hash('sha256', $token))->first();
    }

    public static function usable(?object $i): bool
    {
        return $i !== null && $i->used_at === null && $i->revoked_at === null && CarbonImmutable::parse($i->expires_at, 'UTC')->isFuture();
    }

    public static function status(object $i): string
    {
        return match (true) {
            $i->used_at !== null => 'used',
            $i->revoked_at !== null => 'revoked',
            ! CarbonImmutable::parse($i->expires_at, 'UTC')->isFuture() => 'expired',
            default => 'pending',
        };
    }

    public static function body(object $i, string $inviter, string $url): string
    {
        $name = trim(preg_replace('/[\x00-\x1f]/', ' ', (string) ($i->name ?: $i->login)));
        $by = trim(preg_replace('/[\x00-\x1f]/', ' ', $inviter));
        $until = CarbonImmutable::parse($i->expires_at, 'UTC')->setTimezone((string) config('nvr.timezone'))->format('d/m/Y à H:i');

        return "Bonjour $name,\n\n"
            ."$by vous invite à utiliser le système de vidéosurveillance de la maison (NVR).\n\n"
            ."Vous vous connectez avec votre compte habituel, celui de l'annuaire (identifiant : {$i->login}) : aucun nouveau mot de passe n'est créé. À chaque connexion sur un nouvel appareil, un code de vérification vous est envoyé à cette adresse.\n\n"
            ."Pour commencer : $url\n\n"
            ."Ce lien est valable jusqu'au $until (heure de Paris) et ne peut servir qu'une fois. Il ne donne accès à rien sans votre mot de passe.\n"
            ."Si vous n'attendiez pas ce message, ignorez-le : sans connexion de votre part, rien ne se passe.\n";
    }

    /** @return list<array{camera_id:int,ptz:bool,export:bool}> */
    public static function rights(object $i): array
    {
        $r = json_decode((string) $i->rights, true);

        return is_array($r) ? array_values(array_filter($r, fn ($x) => is_array($x) && isset($x['camera_id']))) : [];
    }

    // ---- session : l'invitation « ouverte » par le lien -------------------------------------------------------------------------------

    public static function remember(Request $request, object $i): void
    {
        $request->session()->put('invite', ['id' => (int) $i->id, 'at' => now()->timestamp]);
    }

    public static function fromSession(Request $request): ?object
    {
        $s = $request->session()->get('invite');
        if (! is_array($s) || now()->timestamp - (int) ($s['at'] ?? 0) > self::SESSION_TTL_S) {
            $request->session()->forget('invite');

            return null;
        }
        $i = DB::table('invitations')->find((int) $s['id']);

        return self::usable($i) ? $i : null;
    }

    /** Cette invitation est-elle bien celle de CE compte (identifiant ET adresse e-mail de l'annuaire) ? */
    public static function belongsTo(object $i, string $login, ?string $email): bool
    {
        return strcasecmp($i->login, $login) === 0 && $email !== null && strcasecmp($i->email, $email) === 0;
    }

    /**
     * Applique l'invitation à un compte qui vient de se connecter (mot de passe de l'annuaire + code). Ajoute les droits préparés (jamais d'autre droit retiré), marque l'invitation utilisée.
     * @return string ok | mismatch | gone
     */
    public static function accept(User $user, object $i): string
    {
        if ($user->source !== 'ldap' || ! self::belongsTo($i, (string) $user->login, $user->email)) {
            return 'mismatch';
        }
        $claimed = DB::table('invitations')->where('id', $i->id)->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))
            ->update(['used_at' => now('UTC')]);                                   // atomique : un seul gagnant même si deux navigateurs se connectent en même temps
        if ($claimed !== 1) {
            return 'gone';
        }
        $viewer = $user->role === 'viewer';
        $known = DB::table('cameras')->pluck('id')->all();
        foreach (self::rights($i) as $r) {
            if (! in_array((int) $r['camera_id'], $known, true)) {
                continue;
            }
            $cur = DB::table('camera_user')->where('camera_id', $r['camera_id'])->where('user_id', $user->id)->first();
            $row = ['can_view' => true, 'can_ptz' => ! $viewer && (! empty($r['ptz']) || ($cur && $cur->can_ptz)), 'can_export' => ! $viewer && (! empty($r['export']) || ($cur && $cur->can_export))];
            DB::table('camera_user')->updateOrInsert(['camera_id' => (int) $r['camera_id'], 'user_id' => $user->id], $row);
        }
        Audit::record('invitation_accepted', $user->id, $user->login, 'invitation '.$i->id.', '.count(self::rights($i)).' caméra(s)');

        return 'ok';
    }

    /** Appelé à la fin d'une connexion réussie : applique l'invitation ouverte dans cette session, si elle est bien celle de ce compte. @return bool vrai si des droits ont été appliqués */
    public static function acceptFromSession(Request $request, User $user): bool
    {
        $i = self::fromSession($request);
        if (! $i) {
            return false;
        }
        $request->session()->forget('invite');
        $r = self::accept($user, $i);
        if ($r !== 'ok') {
            Audit::record('invitation_not_applied', $user->id, $user->login, 'invitation '.$i->id.' : '.$r);
        }

        return $r === 'ok';
    }

    public static function required(): bool
    {
        return Settings::get('invite_required', '0') === '1';
    }

    /** Supprime les invitations terminées depuis plus de 90 jours (adresses et noms ne sont pas gardés indéfiniment). */
    public static function purge(): int
    {
        $old = now('UTC')->subDays(90);

        return DB::table('invitations')->where(fn ($q) => $q->where('expires_at', '<', $old)->orWhere('used_at', '<', $old)->orWhere('revoked_at', '<', $old))->delete();
    }
}
