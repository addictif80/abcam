<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Super-administrateur = compte LOCAL de rôle admin (annuaire, SMTP, comptes). Un administrateur issu de l'annuaire est refusé. */
class RequireSuperAdmin
{
    private const FRESH_SECONDS = 1800;     // 30 min après une VRAIE connexion (mot de passe + code)

    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->user() && $request->user()->isSuperAdmin(), 403);
        // Ré-authentification récente exigée : une session rétablie par la connexion persistante (cookie) ne suffit pas à modifier l'annuaire ou le SMTP.
        if (now()->timestamp - (int) $request->session()->get('auth.fresh_at', 0) > self::FRESH_SECONDS) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Reconnectez-vous (mot de passe et code) pour modifier les accès.'], 403)
                : response()->view('admin.reauth', [], 403);
        }

        return $next($request);
    }
}
