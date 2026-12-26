<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrlive'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $mk = fn ($l, $r) => User::create(['login' => $l, 'name' => $l, 'role' => $r, 'password' => 'un-mot-de-passe-long']);
    $this->admin = $mk('admin', 'admin');
    $this->u1 = $mk('u1', 'user');
    $this->u2 = $mk('u2', 'user');
    $this->cams = collect(range(1, 3))->map(fn ($i) => Camera::create(['name' => "Cam $i", 'ip' => "192.168.1.2$i", 'credentials' => 'x']));
    DB::table('camera_user')->insert([
        ['camera_id' => $this->cams[0]->id, 'user_id' => $this->u1->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false],
        ['camera_id' => $this->cams[1]->id, 'user_id' => $this->u1->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false],
    ]);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
});

it('n\'affiche que les caméras autorisées et jamais d\'identifiant', function () {
    ($this->as)($this->u1);
    $html = $this->get('/')->assertOk()->getContent();
    expect($html)->toContain('Cam 1')->toContain('Cam 2')->not->toContain('Cam 3')->not->toContain('192.168.1.2');
    ($this->as)($this->u2);
    $this->get('/')->assertOk()->assertSee('Aucune caméra disponible');
    ($this->as)($this->admin);
    $this->get('/')->assertOk()->assertSee('Cam 3');
});

it('enregistre une disposition par utilisateur et filtre les caméras sans droit', function () {
    ($this->as)($this->u1);
    $ids = $this->cams->pluck('id')->all();
    $r = $this->postJson('/live/layouts', ['name' => 'Maison', 'size' => 4, 'cells' => [$ids[1], $ids[2], $ids[0], $ids[0]]])->assertOk()->json();
    expect($r)->toHaveCount(1)->and($r[0]['cells'])->toBe([$ids[1], $ids[0]])->and($r[0]['size'])->toBe(4);   // cam 3 refusée, doublon retiré
    // Un autre utilisateur ne voit pas cette disposition
    ($this->as)($this->u2);
    $this->getJson('/live/layouts')->assertOk()->assertExactJson([]);
});

it('met à jour une disposition du même nom et borne les valeurs', function () {
    ($this->as)($this->admin);
    $ids = $this->cams->pluck('id')->all();
    $this->postJson('/live/layouts', ['name' => 'A', 'size' => 6, 'cells' => $ids]);
    $r = $this->postJson('/live/layouts', ['name' => 'A', 'size' => 9, 'cells' => array_reverse($ids)])->assertOk()->json();
    expect($r)->toHaveCount(1)->and($r[0]['size'])->toBe(9)->and($r[0]['cells'])->toBe(array_reverse($ids));
    $this->postJson('/live/layouts', ['name' => 'B', 'size' => 5, 'cells' => $ids])->assertStatus(422);
    $this->postJson('/live/layouts', ['name' => '', 'size' => 4, 'cells' => $ids])->assertStatus(422);
    $this->postJson('/live/layouts', ['name' => str_repeat('x', 41), 'size' => 4, 'cells' => $ids])->assertStatus(422);
});

it('retire d\'une disposition les caméras dont le droit a été retiré', function () {
    ($this->as)($this->u1);
    $ids = $this->cams->pluck('id')->all();
    $this->postJson('/live/layouts', ['name' => 'X', 'size' => 4, 'cells' => [$ids[0], $ids[1]]]);
    DB::table('camera_user')->where('user_id', $this->u1->id)->where('camera_id', $ids[1])->delete();
    $this->getJson('/live/layouts')->assertOk()->assertJsonPath('0.cells', [$ids[0]]);
});

it('ne supprime que ses propres dispositions', function () {
    ($this->as)($this->admin);
    $this->postJson('/live/layouts', ['name' => 'Admin', 'size' => 4, 'cells' => []]);
    $id = DB::table('layouts')->value('id');
    ($this->as)($this->u1);
    $this->postJson("/live/layouts/$id/supprimer")->assertOk();
    expect(DB::table('layouts')->count())->toBe(1);
    ($this->as)($this->admin);
    $this->postJson("/live/layouts/$id/supprimer")->assertOk();
    expect(DB::table('layouts')->count())->toBe(0);
});

it('limite le nombre de dispositions et exige une session', function () {
    $this->postJson('/live/layouts', ['name' => 'A', 'size' => 4, 'cells' => []])->assertStatus(401);
    ($this->as)($this->admin);
    for ($i = 0; $i < 20; $i++) {
        DB::table('layouts')->insert(['user_id' => $this->admin->id, 'name' => "L$i", 'size' => 4, 'cells' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->postJson('/live/layouts', ['name' => 'Trop', 'size' => 4, 'cells' => []])->assertStatus(422);
    $this->postJson('/live/layouts', ['name' => 'L3', 'size' => 9, 'cells' => []])->assertOk();   // mise à jour d'une existante : permise
});

it('la page du direct n\'a aucun script en ligne', function () {
    ($this->as)($this->admin);
    $html = $this->get('/')->getContent();
    expect(preg_match('/<script(?![^>]*\bsrc=)/', $html))->toBe(0)->and($html)->toContain('/js/player.js')->toContain('/js/live.js');
});

it('tous les éléments que live.js manipule existent dans la page (une absence casse tout le script)', function () {
    ($this->as)($this->admin);
    $html = $this->get('/')->getContent();
    $js = file_get_contents(public_path('js/live.js'));
    preg_match_all('/\$\(\'([A-Za-z0-9_]+)\'\)/', $js, $m);
    $missing = array_values(array_filter(array_unique($m[1]), fn ($id) => ! str_contains($html, 'id="'.$id.'"')));
    expect($missing)->toBe([]);
});

it('tous les scripts sont référencés avec leur date de modification (pas de script périmé en cache après une mise à jour)', function () {
    ($this->as)($this->admin);
    foreach (['/' => ['player.js', 'live.js'], '/cameras' => ['cameras.js'], '/lecture' => ['playback.js'], '/evenements' => ['events.js']] as $url => $files) {
        $html = $this->get($url)->assertOk()->getContent();
        foreach ($files as $f) {
            expect($html)->toMatch('#src="/js/'.preg_quote($f, '#').'\?v=\d{5,}"#');
        }
    }
    expect(\App\Support\Assets::js('../../../etc/passwd'))->toStartWith('/js/passwd?v=');   // jamais de chemin sortant
});
