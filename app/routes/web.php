<?php

use App\Http\Controllers\SetupController;
use App\Http\Middleware\EnsureInstalled;
use Illuminate\Support\Facades\Route;

// Santé : sans session, sans cookie, sans accès base (appelée en boucle par les sondes).
Route::get('/healthz', fn () => response()->json(['ok' => true]))->withoutMiddleware([
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
]);

// Sous-requête d'autorisation de Nginx (auth_request) pour les flux go2rtc. Phase 0 : refuse tout.
// Phase 1 : session valide + droit sur la caméra demandée. Inaccessible de l'extérieur (location `internal`).
Route::get('/internal/auth/stream', fn () => response('', 403));

Route::middleware([EnsureInstalled::class])->group(function () {
    Route::get('/installation', [SetupController::class, 'show']);
    Route::post('/installation/jeton', [SetupController::class, 'unlock'])->middleware('throttle:5,1');
    Route::post('/installation/terminer', [SetupController::class, 'finish'])->middleware('throttle:10,1');

    Route::get('/', fn () => view('welcome'));
});
