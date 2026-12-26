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
Route::get('/internal/auth/stream', \App\Http\Controllers\StreamAuthController::class);

Route::middleware([EnsureInstalled::class])->group(function () {
    Route::get('/installation', [SetupController::class, 'show']);
    Route::post('/installation/jeton', [SetupController::class, 'unlock'])->middleware('throttle:5,1,setup-token:');
    Route::post('/installation/terminer', [SetupController::class, 'finish'])->middleware('throttle:10,1,setup-finish:');

    Route::get('/connexion', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/connexion', [AuthController::class, 'login'])->middleware('throttle:30,1,login-pw:');
    Route::get('/connexion/code', [AuthController::class, 'showCode']);
    Route::post('/connexion/code', [AuthController::class, 'verifyCode'])->middleware('throttle:30,1,login-code:');

    Route::middleware([RequireAuth::class])->group(function () {
        Route::get('/', [\App\Http\Controllers\LiveController::class, 'index']);
        Route::get('/live/layouts', [\App\Http\Controllers\LiveController::class, 'layouts']);
        Route::post('/live/layouts', [\App\Http\Controllers\LiveController::class, 'save'])->middleware('throttle:30,1,layout-save:');
        Route::post('/live/layouts/{id}/supprimer', [\App\Http\Controllers\LiveController::class, 'destroy'])->whereNumber('id');

        Route::prefix('ptz')->controller(\App\Http\Controllers\PtzController::class)->group(function () {
            Route::get('/{camera}/info', 'info');
            Route::post('/{camera}/move', 'move')->middleware('throttle:300,1,ptz-move:');
            Route::post('/{camera}/stop', 'stop')->middleware('throttle:300,1,ptz-stop:');
            Route::post('/{camera}/presets', 'storePreset')->middleware('throttle:20,1,ptz-preset:');
            Route::post('/presets/{preset}/goto', 'goto')->whereNumber('preset')->middleware('throttle:60,1,ptz-goto:');
            Route::post('/presets/{preset}/supprimer', 'deletePreset')->whereNumber('preset');
            Route::post('/presets/{preset}/repos', 'setRest')->whereNumber('preset');
            Route::get('/presets/{preset}/thumb', 'thumb')->whereNumber('preset');
        });
        Route::prefix('ptz')->controller(\App\Http\Controllers\PatrolController::class)->group(function () {
            Route::get('/{camera}/patrols', 'index');
            Route::post('/{camera}/patrols', 'save')->middleware('throttle:30,1,patrol-save:');
            Route::post('/{camera}/reglages', 'settings')->middleware('throttle:30,1,patrol-settings:');
            Route::post('/patrols/{patrol}/etat', 'toggle')->whereNumber('patrol')->middleware('throttle:60,1,patrol-toggle:');
            Route::post('/patrols/{patrol}/supprimer', 'destroy')->whereNumber('patrol')->middleware('throttle:30,1,patrol-delete:');
        });

        Route::get('/lecture', [\App\Http\Controllers\PlaybackController::class, 'page']);
        Route::get('/evenements', [\App\Http\Controllers\EventController::class, 'page']);
        Route::prefix('evenements')->controller(\App\Http\Controllers\EventController::class)->group(function () {
            Route::get('/liste', 'index')->middleware('throttle:240,1,ev-list:');
            Route::get('/recents', 'recent')->middleware('throttle:120,1,ev-recent:');
            Route::get('/{event}', 'show')->whereNumber('event')->middleware('throttle:240,1,ev-show:');
            Route::get('/{event}/{kind}', 'file')->whereNumber('event')->whereIn('kind', ['image', 'vignette', 'clip'])->middleware('throttle:1200,1,ev-file:');
            Route::post('/{event}/verrou', 'lock')->whereNumber('event')->middleware('throttle:60,1,ev-lock:');
        });
        Route::prefix('rec')->controller(\App\Http\Controllers\PlaybackController::class)->group(function () {
            Route::get('/{camera}/days', 'days')->whereNumber('camera')->middleware('throttle:120,1,rec-days:');
            Route::get('/{camera}/range', 'range')->whereNumber('camera')->middleware('throttle:240,1,rec-range:');
            Route::get('/seg/{segment}', 'file')->whereNumber('segment')->middleware('throttle:1200,1,rec-file:');
        });
        Route::prefix('rec')->controller(\App\Http\Controllers\RecordingToolsController::class)->group(function () {
            Route::get('/{camera}/frame', 'frame')->whereNumber('camera')->middleware('throttle:300,1,rec-frame:');
            Route::get('/{camera}/instantane', 'snapshot')->whereNumber('camera')->middleware('throttle:30,1,rec-snap:');
            Route::post('/{camera}/signets', 'addBookmark')->whereNumber('camera')->middleware('throttle:30,1,rec-bm-add:');
            Route::post('/signets/{bookmark}/supprimer', 'deleteBookmark')->whereNumber('bookmark')->middleware('throttle:60,1,rec-bm-del:');
            Route::post('/{camera}/verrou', 'lockRange')->whereNumber('camera')->middleware('throttle:30,1,rec-lock:');
            Route::post('/{camera}/exports', 'startExport')->whereNumber('camera')->middleware('throttle:10,1,rec-export:');
            Route::get('/exports/{export}', 'exportStatus')->whereNumber('export')->middleware('throttle:240,1,rec-export-st:');
            Route::get('/exports/{export}/fichier', 'exportFile')->whereNumber('export')->middleware('throttle:20,1,rec-export-dl:');
        });
        Route::middleware('role:admin')->controller(\App\Http\Controllers\RecordingAdminController::class)->group(function () {
            Route::post('/cameras/{camera}/enregistrement', 'camera')->whereNumber('camera')->middleware('throttle:30,1,rec-mode:');
            Route::post('/cameras/{camera}/detection', 'detection')->whereNumber('camera')->middleware('throttle:30,1,rec-detect:');
            Route::get('/cameras/{camera}/apercu', 'preview')->whereNumber('camera')->middleware('throttle:30,1,cam-preview:');
            Route::post('/stockage/retention', 'retention')->middleware('throttle:20,1,rec-retention:');
            Route::get('/stockage/etat', 'status');
        });

        Route::middleware('role:admin')->prefix('cameras')->controller(\App\Http\Controllers\CameraController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/scan', 'scanStart')->middleware('throttle:10,1,cam-scan:');
            Route::get('/scan/{id}', 'scanGet');
            Route::post('/probe', 'probe')->middleware('throttle:60,1,cam-probe:');
            Route::post('/snapshot', 'snapshot')->middleware('throttle:30,1,cam-snap:');
            Route::post('/', 'store')->middleware('throttle:20,1,cam-store:');
            Route::post('/{camera}/supprimer', 'destroy');
            Route::post('/{camera}/ip', 'updateIp');
        });
        Route::post('/deconnexion', [AuthController::class, 'logout']);
    });
});
