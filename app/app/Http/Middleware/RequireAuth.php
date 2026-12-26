<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Audit;
use App\Support\Auth\Devices;
use App\Support\Auth\UserGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Session valide, compte actif (relu en base à chaque requête), durée absolue bornée, accès toujours accordé par l'annuaire (comptes LDAP).
 * Sans session valide, un appareil à connexion persistante reconnu rétablit la session (jeton renouvelé).
 */
class RequireAuth
{
    private const MAX_SESSION_SECONDS = 43200; // 12 h

    public function handle(Request $request, Closure $next)
    {
        $user = Auth::user();
        $expired = $user && now()->timestamp - (int) $request->session()->get('auth.at', 0) > self::MAX_SESSION_SECONDS;
        if ($user && ($user->isDisabled() || $expired || ! UserGuard::valid($user))) {
            Audit::record('session_ended', $user->id, $user->login, $expired ? 'expirée' : 'accès retiré ou compte désactivé');
            Auth::logout();
            $request->session()->invalidate();
            $user = null;
        }
        if (! $user && ($resumed = Devices::resume($request))) {
            if (UserGuard::valid($resumed)) {
                Auth::login($resumed);
                $request->session()->regenerate();
                $request->session()->put('auth.at', now()->timestamp);
                Audit::record('login_persistent', $resumed->id, $resumed->login);
                $user = $resumed;
            } else {
                Devices::forget();
            }
        }
        if (! $user) {
            if ($request->isMethod('GET') && ! $request->expectsJson()) {
                $request->session()->put('url.intended', $request->getRequestUri());          // un lien de notification doit mener à l'événement après la connexion
            }

            return $request->expectsJson() ? response()->json(['error' => 'unauthenticated'], 401) : redirect('/connexion');
        }

        return $next($request)->header('Cache-Control', 'private, no-store');
    }
}
