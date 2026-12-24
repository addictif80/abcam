<?php

namespace App\Http\Middleware;

use App\Support\Audit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Session valide, compte actif (relu en base à chaque requête), durée absolue bornée. */
class RequireAuth
{
    private const MAX_SESSION_SECONDS = 43200; // 12 h

    public function handle(Request $request, Closure $next)
    {
        $user = Auth::user();
        $expired = $user && now()->timestamp - (int) $request->session()->get('auth.at', 0) > self::MAX_SESSION_SECONDS;
        if (! $user || $user->isDisabled() || $expired) {
            if ($user) {
                Audit::record('session_ended', $user->id, $user->login, $expired ? 'expirée' : 'compte désactivé');
                Auth::logout();
                $request->session()->invalidate();
            }

            return $request->expectsJson() ? response()->json(['error' => 'unauthenticated'], 401) : redirect('/connexion');
        }

        return $next($request)->header('Cache-Control', 'private, no-store');
    }
}
