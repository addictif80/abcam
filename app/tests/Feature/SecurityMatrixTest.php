<?php

use App\Http\Middleware\RequireAuth;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

/**
 * Matrice de droits GÉNÉRÉE depuis la table des routes : toute nouvelle route est classée automatiquement, et une route PUBLIQUE nouvelle fait échouer ce test tant qu'elle n'est pas
 * relue et ajoutée à la liste ci-dessous. Garantit qu'aucune route ne soit oubliée sans contrôle d'accès.
 */
const PUBLIC_ROUTES = [
    'connexion', 'connexion/code', 'connexion/renvoyer', 'ecran', 'ecran/alertes', 'ecran/code', 'ecran/config', 'ecran/etat', 'healthz', 'installation', 'installation/jeton', 'installation/terminer',
    'internal/auth/stream', 'invitation/connexion', 'invitation/{token}', 'notif/image/{event}', 'push/cle', 'push/renouveler',
];

function kindOf($route): string
{
    $mw = $route->gatherMiddleware();
    $names = array_map(fn ($m) => is_string($m) ? $m : 'closure', $mw);
    if (array_filter($names, fn ($m) => $m === 'super' || str_contains($m, 'RequireSuperAdmin'))) {
        return 'super';
    }
    if (array_filter($names, fn ($m) => str_starts_with($m, 'role:') || str_contains($m, 'RequireRole'))) {
        return 'role';
    }
    if (in_array(RequireAuth::class, $names, true)) {
        return 'auth';
    }

    return 'public';
}

/** @return list<array{0:string,1:string,2:string}> [méthode, uri avec paramètres remplacés, type] */
function routes(): array
{
    $out = [];
    foreach (Route::getRoutes()->getRoutes() as $r) {
        $uri = $r->uri();
        $path = '/'.preg_replace('/\{[^}]+\}/', '1', $uri);
        foreach (array_diff($r->methods(), ['HEAD']) as $m) {
            $out[] = [$m, $path, kindOf($r), $uri];
        }
    }

    return $out;
}

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrsec'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Cache::flush();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $mk = fn ($l, $role, $src = 'local') => User::create(['login' => $l, 'name' => $l, 'source' => $src, 'role' => $role, 'password' => 'un-mot-de-passe-long', 'groups_checked_at' => now()]);
    $this->super = $mk('secours', 'admin'); $this->ladmin = $mk('ladmin', 'admin', 'ldap'); $this->user = $mk('usr', 'user', 'ldap'); $this->viewer = $mk('vue', 'viewer', 'ldap');
    $this->as = fn ($u, $fresh = null) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => $fresh ?? now()->timestamp]);
    $this->call2 = function (string $method, string $path) {
        return test()->call($method, $path, [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], '{}');
    };
});

it('les routes publiques sont exactement la liste relue (toute nouvelle route publique doit être examinée)', function () {
    $public = collect(routes())->where(2, 'public')->pluck(3)->unique()->sort()->values()->all();
    $expected = PUBLIC_ROUTES;
    sort($expected);
    expect($public)->toBe($expected);
});

it('aucune route publique qui modifie quelque chose n\'est sans limite de débit ou sans secret', function () {
    $sans = [];
    foreach (Route::getRoutes()->getRoutes() as $r) {
        if (kindOf($r) !== 'public' || array_diff($r->methods(), ['GET', 'HEAD']) === [] || $r->uri() === 'internal/auth/stream') {
            continue;
        }
        $mw = implode(' ', array_map(fn ($m) => is_string($m) ? $m : '', $r->gatherMiddleware()));
        if (! str_contains($mw, 'throttle:')) {
            $sans[] = $r->uri();
        }
    }
    expect($sans)->toBe([]);
});

it('anonyme : toute route non publique est refusée (jamais 2xx ni 5xx)', function () {
    $n = 0;
    foreach (routes() as [$m, $path, $kind, $uri]) {
        if ($kind === 'public') {
            continue;
        }
        $r = ($this->call2)($m, $path);
        expect($r->status())->toBeIn([302, 401, 403, 404, 405, 419], "$m $uri → ".$r->status());
        $n++;
    }
    expect($n)->toBeGreaterThan(100);
});

it('lecteur et utilisateur : refusés sur TOUTE route administrateur ou super-administrateur', function () {
    foreach ([$this->user, $this->viewer] as $u) {
        ($this->as)($u);
        foreach (routes() as [$m, $path, $kind, $uri]) {
            if (! in_array($kind, ['role', 'super'], true)) {
                continue;
            }
            if ($uri === 'mode' && $m === 'POST') {
                continue;                                                                                  // « mode » (Maison / Absent) : réservé aux rôles admin,user par un contrôle dédié
            }
            $r = ($this->call2)($m, $path);
            expect($r->status())->toBeIn([401, 403, 404, 405], "{$u->login} : $m $uri → ".$r->status());
        }
    }
});

it('administrateur de l\'annuaire : refusé sur TOUTE route super-administrateur', function () {
    ($this->as)($this->ladmin);
    foreach (routes() as [$m, $path, $kind, $uri]) {
        if ($kind !== 'super') {
            continue;
        }
        $r = ($this->call2)($m, $path);
        expect($r->status())->toBeIn([401, 403, 404, 405], "$m $uri → ".$r->status());
    }
});

it('connexion ancienne (session rétablie par cookie) : refusée sur toute route super-administrateur', function () {
    ($this->as)($this->super, now()->subHours(2)->timestamp);
    foreach (routes() as [$m, $path, $kind, $uri]) {
        if ($kind !== 'super') {
            continue;
        }
        $r = ($this->call2)($m, $path);
        expect($r->status())->toBeIn([401, 403, 404, 405], "$m $uri → ".$r->status());
    }
});

it('compte désactivé : plus aucune route', function () {
    $this->user->forceFill(['disabled_at' => now()])->save();
    ($this->as)($this->user);
    foreach (collect(routes())->whereIn(2, ['auth', 'role', 'super']) as [$m, $path, $kind, $uri]) {
        $r = ($this->call2)($m, $path);
        expect($r->status())->toBeIn([302, 401, 403, 404, 405], "$m $uri → ".$r->status());
    }
})->skip(fn () => ! \Illuminate\Support\Facades\Schema::hasColumn('users', 'disabled_at'), 'colonne de désactivation absente');

it('les routes de fichiers Laravel par défaut n\'existent plus (storage, up)', function () {
    $uris = collect(Route::getRoutes()->getRoutes())->map->uri()->all();
    expect($uris)->not->toContain('storage/{path}')->not->toContain('up');
});
