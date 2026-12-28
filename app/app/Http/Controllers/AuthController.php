<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Audit;
use App\Support\Auth\Devices;
use App\Support\Auth\EmailCodes;
use App\Support\Invitations;
use App\Support\Auth\RecoveryCodes;
use App\Support\Directory\Directory;
use App\Support\Directory\DirectoryRefused;
use App\Support\Directory\DirectoryUnavailable;
use App\Support\Directory\Identity;
use App\Support\Mail\MailSender;
use App\Support\Mail\MailUnavailable;
use App\Support\Settings;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Connexion en deux étapes.
 *  - Compte LOCAL (super-administrateur de secours) : mot de passe Argon2id + code TOTP, toujours.
 *  - Compte de l'ANNUAIRE (LDAP) : mot de passe vérifié par bind, puis code à usage unique envoyé par e-mail (sauf appareil de confiance) ;
 *    codes de récupération si l'e-mail est inaccessible.
 * Un compte local de même identifiant l'emporte toujours : un annuaire ne peut pas usurper le compte de secours.
 */
class AuthController extends Controller
{
    private const PENDING_TTL = 300;      // 5 min entre mot de passe et code TOTP
    private const PENDING_TTL_EMAIL = 600; // 10 min : la durée de validité du code envoyé par e-mail
    private const USER_MAX = 5;           // échecs par compte avant blocage
    private const IP_MAX = 20;            // échecs par IP
    private const LOCK_SECONDS = 900;     // 15 min

    public function showLogin(Request $request)
    {
        if (Auth::check()) {
            return redirect('/');
        }

        return view('auth.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate(['login' => ['required', 'string', 'max:64'], 'password' => ['required', 'string', 'max:1000']]);
        $login = mb_strtolower(trim($data['login']));
        [$ipKey, $userKey] = $this->keys($request, $login);

        if ($this->locked($ipKey, $userKey)) {
            Audit::record('login_blocked', null, $login);

            return $this->tooMany();
        }
        $remember = $request->boolean('remember');
        $existing = User::where('login', $login)->first();

        if ($existing && $existing->source === 'local') {
            return $this->localLogin($request, $existing, $data['password'], $login, $remember, $ipKey, $userKey);
        }

        $dir = app(Directory::class);
        if (! $dir->enabled()) {
            Hash::check($data['password'], $this->dummyHash());                         // même temps de réponse qu'un vrai refus
            return $this->refuse($ipKey, $userKey, $login, null);
        }
        try {
            $identity = $dir->authenticate($login, $data['password']);
        } catch (DirectoryRefused) {
            return $this->refuse($ipKey, $userKey, $login, $existing?->id);
        } catch (DirectoryUnavailable $e) {
            Audit::record('ldap_unavailable', $existing?->id, $login, mb_substr($e->getMessage(), 0, 200));

            return back()->withInput(['login' => $login])->withErrors(['login' => 'L\'annuaire est momentanément injoignable. Réessayez, ou utilisez le compte local de secours.']);
        }
        // Réglage « invitation obligatoire » : un NOUVEAU compte de l'annuaire (jamais connecté) doit être passé par le lien d'une invitation qui lui est destinée.
        // Vérifié APRÈS le mot de passe : on ne renseigne personne sur l'existence d'un compte sans connaître son mot de passe.
        if (! $existing && Invitations::required() && ! (($i = Invitations::fromSession($request)) && Invitations::belongsTo($i, $identity->login, $identity->email))) {
            Audit::record('login_invite_required', null, $identity->login);

            return back()->withInput(['login' => $login])->withErrors(['login' => 'Un premier accès nécessite une invitation de l\'administrateur : demandez-en une, puis ouvrez le lien reçu par e-mail.']);
        }
        $user = $this->provision($identity);
        if ($user->isDisabled()) {
            return $this->refuse($ipKey, $userKey, $login, $user->id);
        }

        return $this->afterPassword($request, $user, $remember);
    }

    private function localLogin(Request $request, User $user, string $password, string $login, bool $remember, string $ipKey, string $userKey)
    {
        // Toujours une vérification de hachage, même sans compte : temps de réponse identique.
        $ok = Hash::check($password, $user->password ?? $this->dummyHash());
        if (! $ok || $user->isDisabled()) {
            return $this->refuse($ipKey, $userKey, $login, $user->id);
        }
        if (Hash::needsRehash($user->password)) {
            $user->password = $password;
            $user->save();
        }

        return $this->startPending($request, $user, 'totp', $remember);
    }

    /** Après un mot de passe valide d'un compte de l'annuaire : e-mail de confirmation, sauf appareil de confiance ou double authentification désactivée. */
    private function afterPassword(Request $request, User $user, bool $remember)
    {
        if (Settings::get('auth_ldap_2fa', '1') !== '1' || Devices::trusted($user, $request)) {
            return $this->complete($request, $user, $remember, false, Settings::get('auth_ldap_2fa', '1') === '1' ? 'appareil de confiance' : null);
        }
        if (! $user->email || ! app(MailSender::class)->configured()) {
            Audit::record('login_2fa_unavailable', $user->id, $user->login, $user->email ? 'SMTP non configuré' : 'aucune adresse e-mail dans l\'annuaire');

            return back()->withInput(['login' => $user->login])->withErrors(['login' => 'Impossible d\'envoyer le code de vérification (adresse e-mail ou service de messagerie manquant). Contactez l\'administrateur.']);
        }
        $err = $this->sendCode($user);
        if ($err) {
            return back()->withInput(['login' => $user->login])->withErrors(['login' => $err]);
        }

        return $this->startPending($request, $user, 'email', $remember);
    }

    private function sendCode(User $user): ?string
    {
        $code = EmailCodes::issue($user);
        try {
            app(MailSender::class)->send((string) $user->email, 'Votre code de connexion', "Votre code de connexion : $code\n\nIl est valable 10 minutes et ne peut servir qu'une fois.\n"
                ."Si vous n'êtes pas à l'origine de cette connexion, ne le communiquez à personne et prévenez l'administrateur.\n");
        } catch (MailUnavailable $e) {
            Audit::record('login_mail_failed', $user->id, $user->login, mb_substr($e->getMessage(), 0, 200));

            return 'L\'envoi du code par e-mail a échoué. Réessayez dans un instant ou contactez l\'administrateur.';
        }
        Audit::record('login_code_sent', $user->id, $user->login);

        return null;
    }

    private function startPending(Request $request, User $user, string $method, bool $remember)
    {
        $request->session()->regenerate();
        $request->session()->put('auth.pending', ['id' => $user->id, 'at' => now()->timestamp, 'method' => $method, 'remember' => $remember]);

        return redirect('/connexion/code');
    }

    public function showCode(Request $request)
    {
        $p = $this->pendingData($request);
        if (! $p) {
            return redirect('/connexion');
        }
        $user = User::find((int) $p['id']);

        return view('auth.code', ['method' => $p['method'] ?? 'totp', 'maskedEmail' => $user ? $this->mask((string) $user->email) : '']);
    }

    public function verifyCode(Request $request)
    {
        $request->validate(['code' => ['required', 'string', 'max:24']]);
        $user = $this->pending($request);
        if (! $user) {
            return redirect('/connexion');
        }
        $p = $request->session()->get('auth.pending');
        [$ipKey, $userKey] = $this->keys($request, (string) $user->login);
        if ($this->locked($ipKey, $userKey)) {
            return $this->tooMany();
        }
        $input = (string) $request->input('code');

        if (($p['method'] ?? 'totp') === 'email') {
            $accepted = false;
            if (RecoveryCodes::looksLikeOne($input)) {
                $accepted = RecoveryCodes::consume($user, $input);
                if ($accepted) {
                    Audit::record('login_recovery_code', $user->id, $user->login, RecoveryCodes::remaining($user).' code(s) restant(s)');
                }
            } else {
                $res = EmailCodes::verify($user, preg_replace('/\D/', '', $input));
                $accepted = $res === 'ok';
                if ($res === 'locked' || $res === 'expired') {
                    $this->fail($ipKey, $userKey);
                    Audit::record('login_code_'.$res, $user->id, $user->login);

                    return back()->withErrors(['code' => $res === 'locked' ? 'Trop d\'essais pour ce code. Reconnectez-vous pour en recevoir un nouveau.' : 'Ce code a expiré ou a déjà servi. Demandez-en un nouveau.']);
                }
            }
            if (! $accepted) {
                $this->fail($ipKey, $userKey);
                Audit::record('login_code_failed', $user->id, $user->login);

                return back()->withErrors(['code' => 'Code invalide.']);
            }

            return $this->complete($request, $user, (bool) ($p['remember'] ?? false), $request->boolean('trust'), null);
        }

        $secret = $user->totpSecret();
        $counter = $secret ? Totp::match($secret, $input) : null;
        // Anti-rejeu atomique : un code (compteur) ne sert qu'une fois, même en requêtes parallèles.
        $accepted = $counter !== null && User::where('id', $user->id)
            ->where(fn ($q) => $q->whereNull('totp_last_counter')->orWhere('totp_last_counter', '<', $counter))
            ->update(['totp_last_counter' => $counter]) === 1;

        if (! $accepted) {
            $this->fail($ipKey, $userKey);
            Audit::record('totp_failed', $user->id, $user->login);

            return back()->withErrors(['code' => 'Code invalide ou déjà utilisé.']);
        }

        return $this->complete($request, $user, (bool) ($p['remember'] ?? false), false, null);
    }

    /** Renvoie un code par e-mail (limité : 3 envois par défi, 30 s entre deux). */
    public function resend(Request $request)
    {
        $user = $this->pending($request);
        $p = $request->session()->get('auth.pending');
        if (! $user || ($p['method'] ?? '') !== 'email') {
            return redirect('/connexion');
        }
        if ($why = EmailCodes::resendBlocked($user)) {
            return back()->withErrors(['code' => $why]);
        }
        if ($err = $this->sendCode($user)) {
            return back()->withErrors(['code' => $err]);
        }

        return back()->with('status', 'Un nouveau code vient d\'être envoyé.');
    }

    private function complete(Request $request, User $user, bool $remember, bool $trust, ?string $how)
    {
        [, $userKey] = $this->keys($request, (string) $user->login);
        RateLimiter::clear($userKey);
        $request->session()->forget('auth.pending');
        $user->forceFill(['last_login_at' => now(), 'groups_checked_at' => $user->source === 'ldap' ? now() : null])->save();
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('auth.at', now()->timestamp);
        $request->session()->put('auth.fresh_at', now()->timestamp);          // vraie connexion (pas une session rétablie par cookie)
        Devices::grant($user, $request, $remember, $trust);
        Audit::record('login_ok', $user->id, $user->login, trim(($how ? $how.'; ' : '').($remember ? 'connexion persistante; ' : '').($trust ? 'appareil de confiance' : ''), '; '));

        // Invitation ouverte par le lien : les droits préparés s'appliquent maintenant, à CE compte seulement (identifiant et adresse e-mail identiques à l'invitation).
        $welcome = Invitations::acceptFromSession($request, $user);

        // Premier passage d'un compte de l'annuaire : on génère ses codes de récupération, affichés une seule fois sur « Mon compte ».
        if ($user->source === 'ldap' && ! RecoveryCodes::ever($user)) {
            $request->session()->flash('recovery_codes', RecoveryCodes::regenerate($user));
            if ($welcome) {
                $request->session()->flash('welcome_next', true);                       // après avoir noté les codes, la suite guidée
            }

            return redirect('/compte');
        }

        return $welcome ? redirect('/bienvenue') : redirect()->intended('/');
    }

    public function logout(Request $request)
    {
        Audit::record('logout', Auth::id(), Auth::user()?->login);
        if ($d = Devices::current($request)) {                    // se déconnecter coupe aussi la connexion persistante de CET appareil (la confiance 2FA reste)
            \Illuminate\Support\Facades\DB::table('user_devices')->where('id', $d->id)->update(['persist_until' => null]);
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/connexion');
    }

    // ---- utilitaires -------------------------------------------------------------------------------------------------------------

    /** Crée ou met à jour la fiche locale d'un compte de l'annuaire. Rôle, nom et e-mail viennent de l'annuaire ; jamais de mot de passe utilisable. */
    private function provision(Identity $id): User
    {
        $u = User::where('login', $id->login)->first();
        if (! $u) {
            $u = new User;
            $u->login = $id->login;
            $u->source = 'ldap';
            $u->password = bin2hex(random_bytes(24));              // inutilisable : l'authentification passe par l'annuaire
        }
        abort_if($u->source !== 'ldap', 403);
        $isNew = ! $u->exists;
        $u->forceFill(['name' => $id->name, 'email' => $id->email, 'role' => $id->role])->save();
        if ($isNew && Settings::get('default_camera_access', 'none') === 'view') {           // réglage de l'administrateur : nouveaux comptes en lecture sur les caméras existantes
            \Illuminate\Support\Facades\DB::table('camera_user')->insert(\App\Models\Camera::pluck('id')->map(fn ($c) => ['camera_id' => $c, 'user_id' => $u->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false])->all());
        }

        return $u;
    }

    private function pendingData(Request $request): ?array
    {
        $p = $request->session()->get('auth.pending');
        $ttl = is_array($p) && ($p['method'] ?? '') === 'email' ? self::PENDING_TTL_EMAIL : self::PENDING_TTL;
        if (! is_array($p) || now()->timestamp - (int) ($p['at'] ?? 0) > $ttl) {
            $request->session()->forget('auth.pending');

            return null;
        }

        return $p;
    }

    private function pending(Request $request): ?User
    {
        $p = $this->pendingData($request);

        return $p ? User::find((int) $p['id']) : null;
    }

    private function mask(string $email): string
    {
        [$l, $d] = array_pad(explode('@', $email, 2), 2, '');

        return $l === '' ? '' : mb_substr($l, 0, 1).str_repeat('•', max(2, min(6, mb_strlen($l) - 1))).'@'.$d;
    }

    private function refuse(string $ipKey, string $userKey, string $login, ?int $userId)
    {
        $this->fail($ipKey, $userKey);
        Audit::record('login_failed', $userId, $login);

        return back()->withInput(['login' => $login])->withErrors(['login' => 'Identifiant ou mot de passe incorrect.']);
    }

    /** @return array{0:string,1:string} */
    private function keys(Request $request, string $login): array
    {
        return ['login-ip:'.$request->ip(), 'login-user:'.sha1($login)];
    }

    private function locked(string $ipKey, string $userKey): bool
    {
        return RateLimiter::tooManyAttempts($ipKey, self::IP_MAX) || RateLimiter::tooManyAttempts($userKey, self::USER_MAX);
    }

    private function fail(string $ipKey, string $userKey): void
    {
        RateLimiter::hit($ipKey, self::LOCK_SECONDS);
        RateLimiter::hit($userKey, self::LOCK_SECONDS);
    }

    private function tooMany()
    {
        return back()->withErrors(['login' => 'Trop de tentatives. Réessayez dans quelques minutes.'])->setStatusCode(429);
    }

    private function dummyHash(): string
    {
        return cache()->rememberForever('auth.dummy_hash', fn () => Hash::make(bin2hex(random_bytes(16))));
    }
}
