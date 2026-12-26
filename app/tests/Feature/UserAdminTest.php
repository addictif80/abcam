<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\CameraAccess;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrua'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $mk = fn ($l, $src, $role) => User::create(['login' => $l, 'name' => $l, 'source' => $src, 'role' => $role, 'password' => 'un-mot-de-passe-long', 'email' => "$l@example.com", 'groups_checked_at' => now()]);
    $this->super = $mk('secours', 'local', 'admin');
    $this->ladmin = $mk('ladmin', 'ldap', 'admin');
    $this->bob = $mk('bob', 'ldap', 'user');
    $this->dave = $mk('dave', 'ldap', 'viewer');
    $this->localUser = $mk('local-user', 'local', 'user');
    $this->c1 = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->c2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
    $this->rights = fn (array $rows) => ['rights' => array_map(fn ($r) => $r + ['view' => false, 'ptz' => false, 'export' => false], $rows)];
});

it('page Utilisateurs : administrateurs seulement', function () {
    $this->get('/utilisateurs')->assertRedirect('/connexion');
    ($this->as)($this->bob);
    $this->get('/utilisateurs')->assertForbidden();
    ($this->as)($this->ladmin);
    $this->get('/utilisateurs')->assertOk()->assertSee('id="users"', false);
    ($this->as)($this->super);
    $html = $this->get('/utilisateurs')->assertOk()->getContent();
    expect($html)->not->toContain('password')->and(preg_match('/<script(?![^>]*\bsrc=)/', $html))->toBe(0);
    $js = file_get_contents(public_path('js/users.js'));
    preg_match_all('/getElementById\(\'([A-Za-z0-9_]+)\'\)/', $js, $m);
    expect(array_values(array_filter(array_unique($m[1]), fn ($id) => ! str_contains($html, 'id="'.$id.'"'))))->toBe([]);
});

it('droits par caméra : enregistrés, appliqués immédiatement par CameraAccess', function () {
    ($this->as)($this->ladmin);
    expect(CameraAccess::can($this->bob, $this->c1->id, 'view'))->toBeFalse();
    $this->postJson("/utilisateurs/{$this->bob->id}/droits", ($this->rights)([['camera_id' => $this->c1->id, 'view' => true, 'ptz' => true], ['camera_id' => $this->c2->id, 'export' => true]]))->assertOk()->assertJsonPath('count', 2);
    $b = $this->bob->fresh();
    expect(CameraAccess::can($b, $this->c1->id, 'view'))->toBeTrue()->and(CameraAccess::can($b, $this->c1->id, 'ptz'))->toBeTrue()->and(CameraAccess::can($b, $this->c1->id, 'export'))->toBeFalse();
    expect(CameraAccess::can($b, $this->c2->id, 'view'))->toBeTrue()->and(CameraAccess::can($b, $this->c2->id, 'export'))->toBeTrue();      // PTZ / export impliquent « voir »
    $this->postJson("/utilisateurs/{$this->bob->id}/droits", ($this->rights)([['camera_id' => $this->c1->id, 'view' => true]]))->assertOk();
    expect(CameraAccess::can($this->bob->fresh(), $this->c2->id, 'view'))->toBeFalse()->and(DB::table('camera_user')->where('user_id', $this->bob->id)->count())->toBe(1);
    $this->postJson("/utilisateurs/{$this->bob->id}/droits", ($this->rights)([]))->assertOk();
    expect(DB::table('camera_user')->where('user_id', $this->bob->id)->count())->toBe(0);
    expect(DB::table('audit_log')->where('action', 'rights_changed')->count())->toBe(3);
});

it('un lecteur n\'obtient jamais PTZ ni export, quoi qu\'on envoie', function () {
    ($this->as)($this->super);
    $this->postJson("/utilisateurs/{$this->dave->id}/droits", ($this->rights)([['camera_id' => $this->c1->id, 'view' => true, 'ptz' => true, 'export' => true]]))->assertOk();
    $row = DB::table('camera_user')->where('user_id', $this->dave->id)->first();
    expect((bool) $row->can_view)->toBeTrue()->and((bool) $row->can_ptz)->toBeFalse()->and((bool) $row->can_export)->toBeFalse();
});

it('validation : caméra inconnue, doublon, formats', function (array $payload) {
    ($this->as)($this->super);
    $this->postJson("/utilisateurs/{$this->bob->id}/droits", $payload)->assertStatus(422);
})->with([
    [['rights' => [['camera_id' => 999, 'view' => true, 'ptz' => false, 'export' => false]]]],
    [['rights' => [['camera_id' => 1, 'view' => true, 'ptz' => false, 'export' => false], ['camera_id' => 1, 'view' => true, 'ptz' => false, 'export' => false]]]],
    [['rights' => 'x']], [['rights' => [['camera_id' => 1, 'view' => 'oui', 'ptz' => false, 'export' => false]]]], [[]],
]);

it('un administrateur de l\'annuaire ne touche ni aux administrateurs, ni aux comptes locaux, ni à lui-même ; le super-administrateur oui', function () {
    ($this->as)($this->ladmin);
    foreach ([$this->super, $this->localUser, $this->ladmin] as $t) {
        $this->postJson("/utilisateurs/{$t->id}/droits", ($this->rights)([]))->assertForbidden();
        $this->postJson("/utilisateurs/{$t->id}/etat", ['disabled' => true])->assertForbidden();
        $this->postJson("/utilisateurs/{$t->id}/appareils/retirer")->assertForbidden();
    }
    expect($this->super->fresh()->isDisabled())->toBeFalse();
    ($this->as)($this->super);
    $this->postJson("/utilisateurs/{$this->localUser->id}/etat", ['disabled' => true])->assertOk();
    $this->postJson("/utilisateurs/{$this->ladmin->id}/etat", ['disabled' => true])->assertOk();
    $this->postJson("/utilisateurs/{$this->super->id}/etat", ['disabled' => true])->assertForbidden();               // pas soi-même
    $this->postJson('/utilisateurs/9999/etat', ['disabled' => true])->assertNotFound();
});

it('désactiver un compte coupe sa session et retire ses appareils ; le réactiver le rétablit', function () {
    DB::table('user_devices')->insert(['user_id' => $this->bob->id, 'selector' => str_repeat('d', 24), 'validator_hash' => str_repeat('0', 64), 'label' => 'x', 'last_used_at' => now(), 'persist_until' => now()->addDays(5)]);
    ($this->as)($this->super);
    $this->postJson("/utilisateurs/{$this->bob->id}/etat", ['disabled' => true])->assertOk();
    expect(DB::table('user_devices')->whereNull('revoked_at')->count())->toBe(0);
    ($this->as)($this->bob->fresh());
    $this->get('/')->assertRedirect('/connexion');
    ($this->as)($this->super);
    $this->postJson("/utilisateurs/{$this->bob->id}/etat", ['disabled' => false])->assertOk();
    expect($this->bob->fresh()->isDisabled())->toBeFalse();
});

it('retirer les appareils d\'un compte', function () {
    DB::table('user_devices')->insert([['user_id' => $this->bob->id, 'selector' => str_repeat('a', 24), 'validator_hash' => str_repeat('0', 64), 'label' => 'x', 'last_used_at' => now(), 'persist_until' => now()->addDays(5)],
        ['user_id' => $this->bob->id, 'selector' => str_repeat('b', 24), 'validator_hash' => str_repeat('0', 64), 'label' => 'y', 'last_used_at' => now(), 'trusted_until' => now()->addDays(5)]]);
    ($this->as)($this->ladmin);
    $this->postJson("/utilisateurs/{$this->bob->id}/appareils/retirer")->assertOk()->assertJsonPath('revoked', 2);
});

it('accès par défaut des nouveaux comptes de l\'annuaire : réglable, appliqué à la première connexion seulement', function () {
    ($this->as)($this->ladmin);
    $this->postJson('/utilisateurs/defaut', ['default' => 'view'])->assertOk();
    $this->postJson('/utilisateurs/defaut', ['default' => 'tout'])->assertStatus(422);
    expect(Settings::get('default_camera_access'))->toBe('view');
    $dir = new FakeDirectory;
    $dir->users = ['nouveau' => ['pw' => 'nouveau-pw-ok', 'role' => 'user', 'email' => 'n@example.com']];
    app()->instance(\App\Support\Directory\Directory::class, $dir);
    Settings::set('auth_ldap_2fa', '0');
    $this->flushSession();
    $this->post('/connexion', ['login' => 'nouveau', 'password' => 'nouveau-pw-ok'])->assertRedirect();
    $n = User::where('login', 'nouveau')->first();
    expect(DB::table('camera_user')->where('user_id', $n->id)->count())->toBe(2)->and(CameraAccess::can($n, $this->c1->id, 'view'))->toBeTrue()->and(CameraAccess::can($n, $this->c1->id, 'ptz'))->toBeFalse();
    DB::table('camera_user')->where('user_id', $n->id)->delete();                                                      // l'administrateur retire ses droits : une reconnexion ne les rend pas
    $this->post('/deconnexion');
    $this->flushSession();
    $this->post('/connexion', ['login' => 'nouveau', 'password' => 'nouveau-pw-ok'])->assertRedirect();
    expect(DB::table('camera_user')->where('user_id', $n->id)->count())->toBe(0);
});
