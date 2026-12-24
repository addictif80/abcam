<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\SetupController;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\RequireAuth;
use Illuminate\Support\Facades\Route;

// Santé : sans session, sans cookie, sans accès base (appelée en boucle par les sondes).
Route::get('/healthz', fn () => response()->json(['ok' => true]))->withoutMiddleware([
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
]);

// Sous-requête d'autorisation de Nginx (auth_request) pour les flux go2rtc. Inaccessible de l'extérieur (location `internal`).
// Refuse tout tant que les droits par caméra ne sont pas implémentés (prochain lot) : jamais de flux sans décision explicite.
Route::get('/internal/auth/stream', fn () => response('', 403));

Route::middleware([EnsureInstalled::class])->group(function () {
    Route::get('/installation', [SetupController::class, 'show']);
    Route::post('/installation/jeton', [SetupController::class, 'unlock'])->middleware('throttle:5,1');
    Route::post('/installation/terminer', [SetupController::class, 'finish'])->middleware('throttle:10,1');

    Route::get('/connexion', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/connexion', [AuthController::class, 'login'])->middleware('throttle:30,1');
    Route::get('/connexion/code', [AuthController::class, 'showCode']);
    Route::post('/connexion/code', [AuthController::class, 'verifyCode'])->middleware('throttle:30,1');

    Route::middleware([RequireAuth::class])->group(function () {
        Route::get('/', fn () => view('home'));
        Route::post('/deconnexion', [AuthController::class, 'logout']);
    });
});
