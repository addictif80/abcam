<?php

namespace App\Http\Middleware;

use App\Support\Setup;
use Closure;
use Illuminate\Http\Request;

/** Tant que l'assistant n'est pas terminé, tout renvoie vers /installation ; ensuite /installation disparaît (404). */
class EnsureInstalled
{
    public function handle(Request $request, Closure $next)
    {
        $done = Setup::isDone();
        $isSetup = $request->is('installation', 'installation/*');
        if (! $done && ! $isSetup && ! $request->is('healthz')) {
            return redirect('/installation');
        }
        if ($done && $isSetup) {
            abort(404);
        }

        return $next($request);
    }
}
