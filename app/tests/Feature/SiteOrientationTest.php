<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrso'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Cache::flush();
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $mk = fn ($l, $role) => User::create(['login' => $l, 'name' => $l, 'role' => $role, 'password' => 'un-mot-de-passe-long']);
    $this->admin = $mk('adm', 'admin'); $this->alice = $mk('alice', 'user');
    $this->c1 = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x']);   // PTZ
    $this->c2 = Camera::create(['name' => 'Garage', 'ip' => '192.168.1.22', 'credentials' => 'x']);     // fixe
    $this->c3 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.23', 'credentials' => 'x']);     // PTZ, non visible par alice
    DB::table('camera_user')->insert([['camera_id' => $this->c1->id, 'user_id' => $this->alice->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false], ['camera_id' => $this->c2->id, 'user_id' => $this->alice->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]]);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->core->replies = [
        "GET /ptz/{$this->c1->id}/caps" => [200, ['pan_tilt' => true, 'zoom' => false]], "GET /ptz/{$this->c2->id}/caps" => [200, ['pan_tilt' => false]], "GET /ptz/{$this->c3->id}/caps" => [200, ['pan_tilt' => true]],
        "GET /ptz/{$this->c1->id}/position" => [200, ['pan' => 0.25, 'tilt' => -0.1, 'zoom' => 0, 'moving' => true]], "GET /ptz/{$this->c3->id}/position" => [200, ['pan' => -0.5, 'tilt' => 0, 'moving' => false]],
    ];
});

it('orientation : positions des seules caméras qui pivotent ET que la personne peut voir ; lecture seule', function () {
    $this->getJson('/vue/orientation')->assertUnauthorized();
    ($this->as)($this->alice);
    $r = $this->getJson('/vue/orientation')->assertOk()->json('positions');
    expect(array_map('intval', array_keys($r)))->toBe([$this->c1->id])->and($r[$this->c1->id])->toBe(['pan' => 0.25, 'tilt' => -0.1, 'moving' => true]);    // ni la caméra fixe, ni celle qu'elle ne voit pas
    expect(collect($this->core->calls)->contains(fn ($c) => $c[0] === 'POST'))->toBeFalse();                                                      // aucune commande envoyée à une caméra
    ($this->as)($this->admin);
    Cache::flush();
    expect(array_map('intval', array_keys($this->getJson('/vue/orientation')->json('positions'))))->toBe([$this->c1->id, $this->c3->id]);
});

it('orientation : mise en cache d\'une seconde, caméra silencieuse laissée tranquille, service injoignable sans erreur', function () {
    ($this->as)($this->admin);
    $this->getJson('/vue/orientation')->assertOk();
    $n = collect($this->core->calls)->filter(fn ($c) => str_contains($c[1], '/position'))->count();
    $this->getJson('/vue/orientation')->assertOk();
    expect(collect($this->core->calls)->filter(fn ($c) => str_contains($c[1], '/position'))->count())->toBe($n);          // 2 écrans, 1 lecture
    Cache::flush();
    $this->core->replies["GET /ptz/{$this->c1->id}/position"] = [502, ['error' => 'x']];
    $r = $this->getJson('/vue/orientation')->assertOk()->json('positions');
    expect($r)->not->toHaveKey((string) $this->c1->id);
    $m = collect($this->core->calls)->filter(fn ($c) => $c[1] === "/ptz/{$this->c1->id}/position")->count();
    $this->getJson('/vue/orientation')->assertOk();
    expect(collect($this->core->calls)->filter(fn ($c) => $c[1] === "/ptz/{$this->c1->id}/position")->count())->toBe($m);   // pas de nouvelle lecture avant 15 s
    Cache::flush();
    $this->core->down = true;
    expect($this->getJson('/vue/orientation')->assertOk()->json('positions'))->toBe([]);
});

it('placement : mémorise orientation, position PTZ de référence, amplitude et sens ; valeurs bornées ; conserve pan0 si omis', function () {
    ($this->as)($this->admin);
    $this->postJson("/vue/cameras/{$this->c1->id}", ['x' => 0.1, 'z' => -0.2, 'rot' => 90, 'pan0' => 0.25, 'range' => 340, 'rev' => true])->assertOk();
    expect($this->c1->fresh()->site)->toBe(['x' => 0.1, 'z' => -0.2, 'rot' => 90, 'pan0' => 0.25, 'range' => 340, 'rev' => true]);
    $this->postJson("/vue/cameras/{$this->c1->id}", ['x' => 0.3, 'z' => -0.2, 'rot' => 100])->assertOk();                          // déplacement sans nouvelle référence
    expect($this->c1->fresh()->site)->toMatchArray(['x' => 0.3, 'rot' => 100, 'pan0' => 0.25, 'range' => 340, 'rev' => true]);
    foreach ([['pan0' => 1.5], ['pan0' => 'x'], ['range' => 89], ['range' => 721], ['rev' => 'oui']] as $bad) {
        $this->postJson("/vue/cameras/{$this->c1->id}", ['x' => 0, 'z' => 0, 'rot' => 0] + $bad)->assertStatus(422);
    }
    ($this->as)($this->alice);
    $this->postJson("/vue/cameras/{$this->c1->id}", ['x' => 0, 'z' => 0, 'rot' => 0, 'pan0' => 0])->assertForbidden();
});

it('données : une caméra qui pivote est signalée, avec sa référence ; une caméra fixe non', function () {
    $this->c1->forceFill(['site' => ['x' => 0, 'z' => 0, 'rot' => 45, 'pan0' => 0.1, 'range' => 300, 'rev' => false]])->save();
    ($this->as)($this->admin);
    $j = collect($this->getJson('/vue/donnees')->json('cameras'))->keyBy('id');
    expect($j[$this->c1->id])->toMatchArray(['ptz' => true, 'pan0' => 0.1, 'range' => 300, 'rev' => false, 'rot' => 45])
        ->and($j[$this->c2->id])->toMatchArray(['ptz' => false, 'pan0' => null, 'range' => 360]);
});
