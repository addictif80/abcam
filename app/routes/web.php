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

// Écrans d'affichage (tablette / télévision) : SANS compte ni session. Appairage par code, puis cookie d'écran révocable (voir App\Support\Display).
Route::middleware([EnsureInstalled::class])->withoutMiddleware([
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
])->prefix('ecran')->controller(\App\Http\Controllers\DisplayController::class)->group(function () {
    Route::get('/', 'page')->middleware('throttle:60,1,display-page:');
    Route::post('/code', 'code')->middleware('throttle:6,1,display-code:');
    Route::post('/etat', 'state')->middleware('throttle:60,1,display-state:');
    Route::get('/config', 'config')->middleware('throttle:60,1,display-config:');
    Route::get('/alertes', 'alerts')->middleware('throttle:120,1,display-alerts:');
});

Route::middleware([EnsureInstalled::class])->group(function () {
    Route::get('/installation', [SetupController::class, 'show']);
    Route::post('/installation/jeton', [SetupController::class, 'unlock'])->middleware('throttle:5,1,setup-token:');
    Route::post('/installation/terminer', [SetupController::class, 'finish'])->middleware('throttle:10,1,setup-finish:');

    // Invitation par e-mail : le lien n'authentifie personne ; réponse identique pour toute invitation invalide ; débit limité.
    Route::get('/invitation/{token}', [\App\Http\Controllers\InvitationController::class, 'show'])->where('token', '[A-Za-z0-9_-]{1,100}')->middleware('throttle:30,1,invite-show:');
    Route::post('/invitation/connexion', [\App\Http\Controllers\InvitationController::class, 'login'])->middleware('throttle:30,1,invite-login:');

    Route::get('/connexion', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/connexion', [AuthController::class, 'login'])->middleware('throttle:30,1,login-pw:');
    Route::get('/connexion/code', [AuthController::class, 'showCode']);
    Route::post('/connexion/code', [AuthController::class, 'verifyCode'])->middleware('throttle:30,1,login-code:');

    // Notifications : clé publique et renouvellement (service worker, sans session) ; le reste exige une session.
    Route::get('/push/cle', [\App\Http\Controllers\PushController::class, 'key'])->middleware('throttle:60,1,push-key:');
    Route::post('/push/renouveler', [\App\Http\Controllers\PushController::class, 'renew'])->middleware('throttle:10,1,push-renew:');
    // Image d'une notification : URL signée (relative, 5 minutes), sans session.
    Route::get('/notif/image/{event}', [\App\Http\Controllers\NotifImageController::class, 'show'])->whereNumber('event')->name('notif.image')->middleware(['signed:relative', 'throttle:120,1,notif-image:']);
    Route::post('/connexion/renvoyer', [AuthController::class, 'resend'])->middleware('throttle:10,1,login-resend:');

    Route::middleware([RequireAuth::class])->group(function () {
        Route::get('/mode', [\App\Http\Controllers\HouseModeController::class, 'show'])->middleware('throttle:120,1,house-show:');
        Route::post('/mode', [\App\Http\Controllers\HouseModeController::class, 'set'])->middleware(['role:admin,user', 'throttle:20,1,house-set:']);
        Route::middleware('role:admin')->prefix('modes')->controller(\App\Http\Controllers\HouseModeController::class)->group(function () {
            Route::get('/', 'page');
            Route::post('/planning', 'savePlanning')->middleware('throttle:20,1,house-plan:');
            Route::post('/cameras/{camera}', 'saveCamera')->whereNumber('camera')->middleware('throttle:30,1,house-cam:');
        });
        Route::prefix('push')->controller(\App\Http\Controllers\PushController::class)->group(function () {
            Route::post('/abonnement', 'subscribe')->middleware('throttle:20,1,push-sub:');
            Route::post('/desabonnement', 'unsubscribe')->middleware('throttle:20,1,push-unsub:');
            Route::post('/appareils/{device}/retirer', 'removeDevice')->whereNumber('device')->middleware('throttle:30,1,push-dev:');
            Route::post('/test', 'test')->middleware('throttle:5,1,push-test:');
        });
        Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'page']);
        Route::post('/notifications/reglages', [\App\Http\Controllers\NotificationController::class, 'save'])->middleware('throttle:30,1,notif-save:');
        Route::post('/notifications/pause', [\App\Http\Controllers\NotificationController::class, 'pause'])->middleware('throttle:30,1,notif-pause:');
        Route::get('/compte', [\App\Http\Controllers\AccountController::class, 'show']);
        Route::post('/compte/codes', [\App\Http\Controllers\AccountController::class, 'regenerateCodes'])->middleware('throttle:5,1,account-codes:');
        Route::post('/compte/appareils/autres/retirer', [\App\Http\Controllers\AccountController::class, 'revokeOthers'])->middleware('throttle:10,1,account-dev-all:');
        Route::post('/compte/appareils/{device}/retirer', [\App\Http\Controllers\AccountController::class, 'revokeDevice'])->whereNumber('device')->middleware('throttle:30,1,account-dev:');
        Route::middleware('role:admin')->prefix('utilisateurs')->controller(\App\Http\Controllers\UserAdminController::class)->group(function () {
            Route::get('/', 'page');
            Route::post('/defaut', 'saveDefault')->middleware('throttle:20,1,usr-default:');
            Route::post('/{user}/droits', 'saveRights')->whereNumber('user')->middleware('throttle:60,1,usr-rights:');
            Route::post('/{user}/etat', 'setState')->whereNumber('user')->middleware('throttle:30,1,usr-state:');
            Route::post('/{user}/appareils/retirer', 'revokeDevices')->whereNumber('user')->middleware('throttle:30,1,usr-devices:');
        });
        Route::middleware('super')->prefix('admin/acces')->controller(\App\Http\Controllers\AccessAdminController::class)->group(function () {
            Route::get('/', 'page');
            Route::post('/ldap', 'saveLdap')->middleware('throttle:20,1,adm-ldap-save:');
            Route::post('/ldap/test', 'testLdap')->middleware('throttle:10,1,adm-ldap-test:');
            Route::post('/ldap/test-connexion', 'testLdapLogin')->middleware('throttle:10,1,adm-ldap-login:');
            Route::post('/smtp', 'saveSmtp')->middleware('throttle:20,1,adm-smtp-save:');
            Route::post('/smtp/test', 'testSmtp')->middleware('throttle:5,1,adm-smtp-test:');
            Route::post('/politique', 'savePolicy')->middleware('throttle:20,1,adm-policy:');
        });
        Route::middleware('super')->prefix('admin/sauvegarde')->controller(\App\Http\Controllers\OffsiteAdminController::class)->group(function () {
            Route::get('/', 'page');
            Route::get('/etat', 'state')->middleware('throttle:60,1,adm-off-state:');
            // Navigation et essai : identifiants fournis dans la requête, rien n'est enregistré avant « Enregistrer ». Débit limité (un compte NAS peut se verrouiller).
            Route::post('/partages', 'shares')->middleware('throttle:10,1,adm-off-shares:');
            Route::post('/dossiers', 'folders')->middleware('throttle:30,1,adm-off-folders:');
            Route::post('/dossiers/creer', 'mkdir')->middleware('throttle:10,1,adm-off-mkdir:');
            Route::post('/essai', 'test')->middleware('throttle:6,1,adm-off-test:');
            Route::post('/enregistrer', 'save')->middleware('throttle:10,1,adm-off-save:');
            Route::post('/desactiver', 'disable')->middleware('throttle:10,1,adm-off-off:');
            Route::post('/cle', 'key')->middleware('throttle:5,1,adm-off-key:');
            Route::post('/action/{action}', 'action')->where('action', 'verify|restore-test|retry')->middleware('throttle:10,1,adm-off-action:');
        });
        // Personnes (reconnaissance de visages LOCALE) : consultation, noms, fusion, suppression = administrateurs ; réglages et « tout effacer » = super-administrateur, connexion récente.
        Route::middleware('role:admin')->prefix('personnes')->controller(\App\Http\Controllers\FacesAdminController::class)->group(function () {
            Route::get('/', 'page');
            Route::get('/liste', 'list')->middleware('throttle:120,1,faces-list:');
            Route::get('/{id}/vignette/{sample}', 'thumb')->whereNumber(['id', 'sample'])->middleware('throttle:600,1,faces-thumb:');
            Route::put('/{id}', 'rename')->whereNumber('id')->middleware('throttle:60,1,faces-name:');
            Route::post('/{id}/fusionner', 'merge')->whereNumber('id')->middleware('throttle:30,1,faces-merge:');
            Route::post('/echantillons/{sample}/separer', 'split')->whereNumber('sample')->middleware('throttle:30,1,faces-split:');
            Route::delete('/{id}', 'destroy')->whereNumber('id')->middleware('throttle:30,1,faces-del:');
        });
        Route::middleware('super')->prefix('personnes')->controller(\App\Http\Controllers\FacesAdminController::class)->group(function () {
            Route::post('/reglages', 'settings')->middleware('throttle:10,1,faces-set:');
            Route::post('/cameras/{camera}', 'camera')->whereNumber('camera')->middleware('throttle:30,1,faces-cam:');
            Route::post('/tout-effacer', 'eraseAll')->middleware('throttle:3,1,faces-erase:');
        });
        Route::get('/bienvenue', [\App\Http\Controllers\InvitationController::class, 'welcome'])->middleware('throttle:60,1,welcome:');
        // Invitations : administrateurs (un administrateur de l'annuaire n'invite que des comptes non administrateurs) ; l'obligation d'invitation : super-administrateur.
        Route::middleware('role:admin')->prefix('invitations')->controller(\App\Http\Controllers\InvitationAdminController::class)->group(function () {
            Route::get('/', 'page');
            Route::get('/liste', 'list')->middleware('throttle:120,1,inv-list:');
            Route::post('/', 'create')->middleware('throttle:20,1,inv-create:');
            Route::post('/{id}/renvoyer', 'resend')->whereNumber('id')->middleware('throttle:10,1,inv-resend:');
            Route::post('/{id}/revoquer', 'revoke')->whereNumber('id')->middleware('throttle:20,1,inv-revoke:');
        });
        Route::post('/invitations/obligation', [\App\Http\Controllers\InvitationAdminController::class, 'setRequired'])->middleware(['super', 'throttle:10,1,inv-required:']);
        Route::middleware('super')->prefix('admin/mises-a-jour')->controller(\App\Http\Controllers\UpdateAdminController::class)->group(function () {
            Route::get('/', 'page');
            Route::get('/etat', 'state')->middleware('throttle:120,1,adm-upd-state:');
            Route::post('/verifier', 'check')->middleware('throttle:6,1,adm-upd-check:');
            Route::post('/appliquer', 'apply')->middleware('throttle:3,1,adm-upd-apply:');
        });
        Route::middleware('super')->prefix('admin/ecrans')->controller(\App\Http\Controllers\DisplayAdminController::class)->group(function () {
            Route::get('/', 'page');
            Route::get('/etat', 'state')->middleware('throttle:60,1,adm-disp-state:');
            Route::post('/associer', 'associate')->middleware('throttle:10,1,adm-disp-pair:');         // 10 essais de code par minute et par compte
            Route::put('/{id}', 'update')->whereNumber('id')->middleware('throttle:30,1,adm-disp-upd:');
            Route::post('/{id}/revoquer', 'revoke')->whereNumber('id')->middleware('throttle:30,1,adm-disp-rev:');
            Route::delete('/{id}', 'destroy')->whereNumber('id')->middleware('throttle:30,1,adm-disp-del:');
        });
        Route::middleware('super')->prefix('admin/ia')->controller(\App\Http\Controllers\AiAdminController::class)->group(function () {
            Route::get('/', 'page');
            Route::post('/reglages', 'save')->middleware('throttle:20,1,adm-ai-save:');
            Route::post('/test', 'test')->middleware('throttle:6,1,adm-ai-test:');
            Route::post('/cameras/{camera}', 'camera')->whereNumber('camera')->middleware('throttle:30,1,adm-ai-cam:');
            Route::post('/cameras/{camera}/decision', 'decide')->whereNumber('camera')->middleware('throttle:30,1,adm-ai-decide:');
        });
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
        Route::prefix('light')->controller(\App\Http\Controllers\LightController::class)->group(function () {
            Route::get('/{camera}/info', 'info')->whereNumber('camera')->middleware('throttle:60,1,light-info:');
            Route::post('/{camera}/lumiere', 'light')->whereNumber('camera')->middleware('throttle:30,1,light-set:');
            Route::post('/{camera}/reglage', 'setup')->whereNumber('camera')->middleware(['role:admin', 'throttle:20,1,light-setup:']);
            Route::post('/{camera}/sirene', 'siren')->whereNumber('camera')->middleware('throttle:10,1,siren-set:');
        });
        Route::prefix('ptz')->controller(\App\Http\Controllers\PatrolController::class)->group(function () {
            Route::get('/{camera}/patrols', 'index');
            Route::post('/{camera}/patrols', 'save')->middleware('throttle:30,1,patrol-save:');
            Route::post('/{camera}/reglages', 'settings')->middleware('throttle:30,1,patrol-settings:');
            Route::post('/patrols/{patrol}/etat', 'toggle')->whereNumber('patrol')->middleware('throttle:60,1,patrol-toggle:');
            Route::post('/patrols/{patrol}/supprimer', 'destroy')->whereNumber('patrol')->middleware('throttle:30,1,patrol-delete:');
        });

        Route::post('/usage/ping', [\App\Http\Controllers\UsageController::class, 'ping'])->middleware('throttle:20,1,usage-ping:');
        Route::get('/statistiques', [\App\Http\Controllers\StatsController::class, 'page']);
        Route::get('/statistiques/donnees', [\App\Http\Controllers\StatsController::class, 'data'])->middleware('throttle:60,1,stats-data:');
        Route::get('/vue', [\App\Http\Controllers\SiteController::class, 'page']);
        Route::get('/vue/orientation', [\App\Http\Controllers\SiteController::class, 'orientation'])->middleware('throttle:150,1,site-pos:');
        Route::get('/vue/donnees', [\App\Http\Controllers\SiteController::class, 'data'])->middleware('throttle:60,1,site-data:');
        Route::post('/vue/cameras/{camera}', [\App\Http\Controllers\SiteController::class, 'place'])->whereNumber('camera')->middleware(['role:admin', 'throttle:60,1,site-place:']);
        Route::get('/lecture', [\App\Http\Controllers\PlaybackController::class, 'page']);
        Route::get('/evenements', [\App\Http\Controllers\EventController::class, 'page']);
        Route::prefix('evenements')->controller(\App\Http\Controllers\EventController::class)->group(function () {
            Route::get('/liste', 'index')->middleware('throttle:240,1,ev-list:');
            Route::get('/recents', 'recent')->middleware('throttle:120,1,ev-recent:');
            Route::get('/{event}', 'show')->whereNumber('event')->middleware('throttle:240,1,ev-show:');
            Route::get('/{event}/{kind}', 'file')->whereNumber('event')->whereIn('kind', ['image', 'vignette', 'clip', 'annotee'])->middleware('throttle:1200,1,ev-file:');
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
        // Purge TOTALE des enregistrements locaux : super-administrateur, connexion récente, confirmation à saisir (voir RecordingAdminController::purgeAll).
        Route::middleware('super')->controller(\App\Http\Controllers\RecordingAdminController::class)->group(function () {
            Route::post('/stockage/purger', 'purgeAll')->middleware('throttle:3,1,rec-purge:');
            Route::get('/stockage/purge-etat', 'purgeStatus')->middleware('throttle:60,1,rec-purge-st:');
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
