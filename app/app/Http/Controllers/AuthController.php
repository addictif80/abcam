<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Audit;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    private const PENDING_TTL = 300;      // 5 min entre mot de passe et code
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

        $user = User::where('login', $login)->where('source', 'local')->first();
        // Toujours une vérification de hachage, même sans compte : temps de réponse identique.
        $ok = Hash::check($data['password'], $user?->password ?? $this->dummyHash());
        if (! $user || ! $ok || $user->isDisabled()) {
            $this->fail($ipKey, $userKey);
            Audit::record('login_failed', $user?->id, $login);

            return back()->withInput(['login' => $login])->withErrors(['login' => 'Identifiant ou mot de passe incorrect.']);
        }
        if (Hash::needsRehash($user->password)) {
            $user->password = $data['password'];
            $user->save();
        }

        $request->session()->regenerate();
        $request->session()->put('auth.pending', ['id' => $user->id, 'at' => now()->timestamp]);

        return redirect('/connexion/code');
    }

    public function showCode(Request $request)
    {
        return $this->pending($request) ? view('auth.code') : redirect('/connexion');
    }

    public function verifyCode(Request $request)
    {
        $request->validate(['code' => ['required', 'string', 'max:12']]);
        $user = $this->pending($request);
        if (! $user) {
            return redirect('/connexion');
        }
        [$ipKey, $userKey] = $this->keys($request, (string) $user->login);
        if ($this->locked($ipKey, $userKey)) {
            return $this->tooMany();
        }

        $secret = $user->totpSecret();
        $counter = $secret ? Totp::match($secret, (string) $request->input('code')) : null;
        // Anti-rejeu atomique : un code (compteur) ne sert qu'une fois, même en requêtes parallèles.
        $accepted = $counter !== null && User::where('id', $user->id)
            ->where(fn ($q) => $q->whereNull('totp_last_counter')->orWhere('totp_last_counter', '<', $counter))
            ->update(['totp_last_counter' => $counter, 'last_login_at' => now()]) === 1;

        if (! $accepted) {
            $this->fail($ipKey, $userKey);
            Audit::record('totp_failed', $user->id, $user->login);

            return back()->withErrors(['code' => 'Code invalide ou déjà utilisé.']);
        }

        RateLimiter::clear($userKey);
        $request->session()->forget('auth.pending');
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('auth.at', now()->timestamp);
        Audit::record('login_ok', $user->id, $user->login);

        return redirect()->intended('/');
    }

    public function logout(Request $request)
    {
        Audit::record('logout', Auth::id(), Auth::user()?->login);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/connexion');
    }

    private function pending(Request $request): ?User
    {
        $p = $request->session()->get('auth.pending');
        if (! is_array($p) || now()->timestamp - (int) ($p["at"] ?? 0) > self::PENDING_TTL) {
            $request->session()->forget('auth.pending');

            return null;
        }

        return User::find((int) $p['id']);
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
