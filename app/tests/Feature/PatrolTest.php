<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\CoreClient;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrpat'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->core = new FakeCore;
    app()->instance(CoreClient::class, $this->core);
    $mk = fn ($l, $r) => User::create(['login' => $l, 'name' => $l, 'role' => $r, 'password' => 'un-mot-de-passe-long']);
    $this->admin = $mk('admin', 'admin');
    $this->user = $mk('user', 'user');
    $this->viewer = $mk('viewer', 'viewer');
    $this->cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam->setCredentials('cam', 'secret');
    $this->cam2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    DB::table('camera_user')->insert([
        ['camera_id' => $this->cam->id, 'user_id' => $this->user->id, 'can_view' => true, 'can_ptz' => true, 'can_export' => false],
        ['camera_id' => $this->cam->id, 'user_id' => $this->viewer->id, 'can_view' => true, 'can_ptz' => true, 'can_export' => false],
    ]);
    $mkp = fn ($cam, $n, $tok, $rest = false) => DB::table('ptz_presets')->insertGetId(['camera_id' => $cam, 'name' => $n, 'token' => $tok, 'is_rest' => $rest, 'created_at' => now(), 'updated_at' => now()]);
    $this->p1 = $mkp($this->cam->id, 'Portail', 't1');
    $this->p2 = $mkp($this->cam->id, 'Garage', 't2');
    $this->rest = $mkp($this->cam->id, 'Repos', 't0', true);
    $this->other = $mkp($this->cam2->id, 'Ailleurs', 'x1');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
    $this->payload = fn (array $o = []) => array_merge([
        'name' => 'Ronde', 'speed' => 0.5, 'enabled' => true,
        'steps' => [['preset_id' => $this->p1, 'dwell_s' => 10], ['preset_id' => $this->p2, 'dwell_s' => 30]],
        'windows' => [['days' => [1, 2, 3, 4, 5], 'start' => '08:00', 'end' => '18:00']],
    ], $o);
});

it('refuse toute gestion des patrouilles sans le droit PTZ', function () {
    $url = "/ptz/{$this->cam->id}/patrols";
    $this->getJson($url)->assertStatus(401);
    ($this->as)($this->viewer);
    $this->getJson($url)->assertForbidden();
    $this->postJson($url, ($this->payload)())->assertForbidden();
    ($this->as)($this->user);
    $this->postJson("/ptz/{$this->cam2->id}/patrols", ($this->payload)())->assertForbidden();
    $this->postJson("/ptz/{$this->cam->id}/reglages", ['resume_s' => 60, 'rest_after_s' => 0])->assertOk();
    expect(DB::table('patrols')->count())->toBe(0);
});

it('crée une patrouille, la liste et envoie le plan à nvr-core', function () {
    ($this->as)($this->user);
    $id = $this->postJson("/ptz/{$this->cam->id}/patrols", ($this->payload)())->assertCreated()->json('id');
    $list = $this->getJson("/ptz/{$this->cam->id}/patrols")->assertOk()->json();
    expect($list['patrols'][0])->toMatchArray(['id' => $id, 'name' => 'Ronde', 'enabled' => true])
        ->and($list['patrols'][0]['steps'])->toBe([['preset_id' => $this->p1, 'dwell_s' => 10], ['preset_id' => $this->p2, 'dwell_s' => 30]])
        ->and($list['patrols'][0]['windows'])->toBe([['days' => [1, 2, 3, 4, 5], 'start' => '08:00', 'end' => '18:00']])
        ->and($list['settings'])->toBe(['resume_s' => 60, 'rest_after_s' => 0]);
    $sync = collect($this->core->calls)->first(fn ($c) => $c[1] === '/sync');
    $plan = collect($sync[2]['cameras'])->firstWhere('id', $this->cam->id)['ptz_plan'];
    expect($plan['tz'])->toBe('Europe/Paris')->and($plan['rest_token'])->toBe('t0')->and($plan['resume_s'])->toBe(60)
        ->and($plan['patrols'][0]['steps'])->toBe([['token' => 't1', 'dwell' => 10], ['token' => 't2', 'dwell' => 30]])
        ->and($plan['patrols'][0]['windows'][0])->toBe(['days' => [1, 2, 3, 4, 5], 'start' => '08:00', 'end' => '18:00'])
        ->and($plan['patrols'][0]['speed'])->toBe(0.5);
});

it('valide strictement les données', function (array $override, int $status) {
    ($this->as)($this->user);
    $this->postJson("/ptz/{$this->cam->id}/patrols", ($this->payload)($override))->assertStatus($status);
    expect(DB::table('patrols')->count())->toBe($status === 201 ? 1 : 0);
})->with([
    'nom vide' => [['name' => ''], 422],
    'nom avec balise' => [['name' => '<b>x'], 422],
    'vitesse trop haute' => [['speed' => 2], 422],
    'pause trop courte' => [['steps' => [['preset_id' => 1, 'dwell_s' => 1]]], 422],
    'pause trop longue' => [['steps' => [['preset_id' => 1, 'dwell_s' => 4000]]], 422],
    'jour invalide' => [['windows' => [['days' => [0], 'start' => '08:00', 'end' => '18:00']]], 422],
    'heure invalide' => [['windows' => [['days' => [1], 'start' => '25:00', 'end' => '18:00']]], 422],
    'début = fin' => [['windows' => [['days' => [1], 'start' => '08:00', 'end' => '08:00']]], 422],
    'valide' => [[], 201],
    'plage de nuit valide' => [['windows' => [['days' => [5], 'start' => '22:00', 'end' => '06:00']]], 201],
]);

it('refuse une position d\'une autre caméra, un nom en double et plus de 8 patrouilles', function () {
    ($this->as)($this->user);
    $url = "/ptz/{$this->cam->id}/patrols";
    $this->postJson($url, ($this->payload)(['steps' => [['preset_id' => $this->other, 'dwell_s' => 10]]]))->assertStatus(422);
    $this->postJson($url, ($this->payload)())->assertCreated();
    $this->postJson($url, ($this->payload)())->assertStatus(422);                       // même nom
    for ($i = 1; $i < 8; $i++) {
        $this->postJson($url, ($this->payload)(['name' => "P$i"]))->assertCreated();
    }
    $this->postJson($url, ($this->payload)(['name' => 'Neuvième']))->assertStatus(422);
    expect(DB::table('patrols')->count())->toBe(8);
});

it('modifie, désactive et supprime une patrouille (et resynchronise à chaque fois)', function () {
    ($this->as)($this->user);
    $id = $this->postJson("/ptz/{$this->cam->id}/patrols", ($this->payload)())->json('id');
    $this->postJson("/ptz/{$this->cam->id}/patrols", ($this->payload)(['id' => $id, 'name' => 'Renommée', 'steps' => [['preset_id' => $this->p2, 'dwell_s' => 5]]]))->assertOk();
    expect(DB::table('patrols')->where('id', $id)->value('name'))->toBe('Renommée')->and(DB::table('patrol_steps')->where('patrol_id', $id)->count())->toBe(1);
    $this->postJson("/ptz/{$this->cam2->id}/patrols", ($this->payload)(['id' => $id]))->assertForbidden();   // jamais la patrouille d'une autre caméra
    $this->core->calls = [];
    $this->postJson("/ptz/patrols/$id/etat", ['enabled' => false])->assertOk();
    $sync = collect($this->core->calls)->first(fn ($c) => $c[1] === '/sync');
    expect(collect($sync[2]['cameras'])->firstWhere('id', $this->cam->id)['ptz_plan']['patrols'])->toBe([]);     // une patrouille désactivée n'est pas envoyée
    $this->postJson("/ptz/patrols/$id/supprimer")->assertOk();
    expect(DB::table('patrols')->count())->toBe(0)->and(DB::table('patrol_steps')->count())->toBe(0)->and(DB::table('patrol_windows')->count())->toBe(0);
    $this->postJson('/ptz/patrols/999/supprimer')->assertNotFound();
});

it('supprimer une position la retire des patrouilles ; sans étape, la patrouille n\'est plus envoyée', function () {
    ($this->as)($this->user);
    $id = $this->postJson("/ptz/{$this->cam->id}/patrols", ($this->payload)(['steps' => [['preset_id' => $this->p1, 'dwell_s' => 10]]]))->json('id');
    $this->core->replies['POST /ptz/'.$this->cam->id.'/preset/delete'] = [200, ['ok' => true]];
    $this->postJson("/ptz/presets/{$this->p1}/supprimer")->assertOk();
    expect(DB::table('patrol_steps')->where('patrol_id', $id)->count())->toBe(0);
    expect(\App\Support\PtzPlan::for($this->cam->id)['patrols'])->toBe([]);
});

it('réglages : délai de reprise et retour au repos bornés', function () {
    ($this->as)($this->user);
    $u = "/ptz/{$this->cam->id}/reglages";
    $this->postJson($u, ['resume_s' => 5, 'rest_after_s' => 0])->assertStatus(422);
    $this->postJson($u, ['resume_s' => 120, 'rest_after_s' => 99999])->assertStatus(422);
    $this->postJson($u, ['resume_s' => 120, 'rest_after_s' => 600])->assertOk();
    expect(\App\Support\PtzPlan::for($this->cam->id))->toMatchArray(['resume_s' => 120, 'rest_after_s' => 600]);
});

it('liste : statut de nvr-core transmis, ou « inconnu » s\'il est injoignable', function () {
    ($this->as)($this->user);
    $this->core->replies['GET /ptz/'.$this->cam->id.'/status'] = [200, ['mode' => 'running', 'patrol' => 'Ronde', 'step' => 1]];
    expect($this->getJson("/ptz/{$this->cam->id}/patrols")->json('status.mode'))->toBe('running');
    $this->core->down = true;
    expect($this->getJson("/ptz/{$this->cam->id}/patrols")->json('status.mode'))->toBe('unknown');
});
