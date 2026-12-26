<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Renouvellement d'abonnement envoyé par le service worker (pas de session ni de jeton CSRF) : authentifié par l'adresse ET le secret de l'ancien abonnement.
        $middleware->preventRequestForgery(except: ['push/renouveler']);
        $middleware->alias(['role' => \App\Http\Middleware\RequireRole::class, 'super' => \App\Http\Middleware\RequireSuperAdmin::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
