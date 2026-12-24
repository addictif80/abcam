<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\CameraAccess;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrcam'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Settings::set('domain', 'cam.exemple.fr');
    $mk = fn (string $l, string $role) => User::create(['login' => $l, 'name' => $l, 'role' => $role, 'password' => 'un-mot-de-passe-long']);
    $this->admin = $mk('admin', 'admin');
    $this->user = $mk('user', 'user');
    $this->viewer = $mk('viewer', 'viewer');
    $this->cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam->setCredentials('compte', 'secret-camera');
    $this->cam2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    DB::table('camera_user')->insert([
        ['camera_id' => $this->cam->id, 'user_id' => $this->user->id, 'can_view' => true, 'can_ptz' => true, 'can_export' => false],
        ['camera_id' => $this->cam->id, 'user_id' => $this->viewer->id, 'can_view' => true, 'can_ptz' => true, 'can_export' => true],
    ]);
    $this->asUser = fn (User $u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
});

it('chiffre les identifiants et ne les expose jamais', function () {
    expect(DB::table('cameras')->where('id', $this->cam->id)->value('credentials'))->toStartWith('v2:k1:')->not->toContain('secret-camera');
    expect(json_encode($this->cam->fresh()->toArray()))->not->toContain('secret-camera')->not->toContain('credentials');
    expect($this->cam->fresh()->credentialsPlain())->toBe(['u' => 'compte', 'p' => 'secret-camera']);
});

it('applique les droits par caméra et par rôle (refus par défaut)', function (string $who, string $ability, int $camKey, bool $expected) {
    $cam = $camKey === 1 ? $this->cam : $this->cam2;
    expect(CameraAccess::can($this->$who, $cam->id, $ability))->toBe($expected);
})->with([
    ['admin', 'view', 1, true], ['admin', 'ptz', 2, true], ['admin', 'export', 1, true],
    ['user', 'view', 1, true], ['user', 'ptz', 1, true], ['user', 'export', 1, false], ['user', 'view', 2, false],
    ['viewer', 'view', 1, true], ['viewer', 'ptz', 1, false], ['viewer', 'export', 1, false], ['viewer', 'view', 2, false],
]);

it('refuse caméra inexistante, désactivée, droit inconnu, compte désactivé', function () {
    expect(CameraAccess::can($this->admin, 99999))->toBeFalse();
    expect(CameraAccess::can($this->admin, $this->cam->id, 'delete'))->toBeFalse();
    $this->cam->update(['enabled' => false]);
    expect(CameraAccess::can($this->admin, $this->cam->id))->toBeFalse();
    $this->cam->update(['enabled' => true]);
    $this->admin->update(['disabled_at' => now()]);
    expect(CameraAccess::can($this->admin->fresh(), $this->cam->id))->toBeFalse();
    expect(CameraAccess::can(null, $this->cam->id))->toBeFalse();
});

it('liste uniquement les caméras visibles', function () {
    expect(CameraAccess::visibleIds($this->admin))->toBe([$this->cam->id, $this->cam2->id]);
    expect(CameraAccess::visibleIds($this->user))->toBe([$this->cam->id]);
});

function streamAuth(?string $src, ?string $origin = null)
{
    $h = ['X-Stream-Src' => (string) $src, 'Accept' => 'application/json'];
    if ($origin) {
        $h['Origin'] = $origin;
    }

    return test()->withHeaders($h)->get('/internal/auth/stream');
}

it('auth_request : 401 sans session', function () {
    streamAuth("cam{$this->cam->id}_main")->assertStatus(401);
});

it('auth_request : 204 si droit, 403 sinon', function () {
    ($this->asUser)($this->user);
    streamAuth("cam{$this->cam->id}_main")->assertNoContent();
    streamAuth("cam{$this->cam->id}_sub")->assertNoContent();
    streamAuth("cam{$this->cam2->id}_main")->assertForbidden();
});

it('auth_request : refuse un nom de flux invalide', function (string $src) {
    ($this->asUser)($this->admin);
    streamAuth($src)->assertForbidden();
})->with(['exec:ls', 'cam1_main;x', 'cam1', 'cam_main', '../cam1_main', 'CAM1_MAIN', '']);

it('auth_request : refuse une origine étrangère, accepte le domaine du panel', function () {
    ($this->asUser)($this->admin);
    streamAuth("cam{$this->cam->id}_main", 'https://evil.example.org')->assertForbidden();
    streamAuth("cam{$this->cam->id}_main", 'https://cam.exemple.fr.evil.org')->assertForbidden();
    streamAuth("cam{$this->cam->id}_main", 'https://cam.exemple.fr')->assertNoContent();
    // Accès par un autre nom du même site (en-tête Host) : accepté ; origine d'un autre site : refusée
    test()->withHeaders(['X-Stream-Src' => "cam{$this->cam->id}_main", 'Origin' => 'https://nvr.tailnet.ts.net'])->get('https://nvr.tailnet.ts.net/internal/auth/stream')->assertNoContent();
    test()->withHeaders(['X-Stream-Src' => "cam{$this->cam->id}_main", 'Origin' => 'https://evil.example.org'])->get('https://nvr.tailnet.ts.net/internal/auth/stream')->assertForbidden();
});

it('auth_request : coupe immédiatement un compte désactivé', function () {
    ($this->asUser)($this->user);
    streamAuth("cam{$this->cam->id}_main")->assertNoContent();
    $this->user->update(['disabled_at' => now()]);
    app('auth')->forgetGuards();
    streamAuth("cam{$this->cam->id}_main")->assertStatus(401);
});

it('auth_request : session trop ancienne', function () {
    $this->actingAs($this->admin)->withSession(['auth.at' => now()->timestamp - 13 * 3600]);
    streamAuth("cam{$this->cam->id}_main")->assertStatus(401);
});
