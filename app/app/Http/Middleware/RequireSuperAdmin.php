<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Super-administrateur = compte LOCAL de rôle admin (annuaire, SMTP, comptes). Un administrateur issu de l'annuaire est refusé. */
class RequireSuperAdmin
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->user() && $request->user()->isSuperAdmin(), 403);

        return $next($request);
    }
}
