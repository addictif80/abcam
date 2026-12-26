<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\CoreClient;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrpb'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->core = new FakeCore;
    app()->instance(CoreClient::class, $this->core);
    $mk = fn ($l, $r) => User::create(['login' => $l, 'name' => $l, 'role' => $r, 'password' => 'un-mot-de-passe-long']);
    $this->admin = $mk('admin', 'admin');
    $this->user = $mk('user', 'user');
    $this->other = $mk('other', 'user');
    $this->cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    DB::table('camera_user')->insert(['camera_id' => $this->cam->id, 'user_id' => $this->user->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    $seg = fn ($cam, $start, $path = null) => DB::table('segments')->insertGetId([
        'camera_id' => $cam, 'start_at' => $start, 'end_at' => date('Y-m-d H:i:s', strtotime($start.' UTC') + 60), 'size' => 1000,
        'path' => $path ?? "rec/cam$cam/".date('Ymd\THis\Z', strtotime($start.' UTC')).'.mp4',
    ]);
    $this->s1 = $seg($this->cam->id, '2026-12-24 10:00:00');
    $this->s2 = $seg($this->cam->id, '2026-12-24 10:01:00');
    $this->s3 = $seg($this->cam2->id, '2026-12-24 10:00:00');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
});

it('liste les segments d\'une plage, triés, en UTC, avec le droit « voir »', function () {
    ($this->as)($this->user);
    $r = $this->getJson("/rec/{$this->cam->id}/range?from=2026-12-24T09:00:00Z&to=2026-12-24T11:00:00Z")->assertOk();
    expect($r->json('segments'))->toHaveCount(2)->and($r->json('segments.0.start'))->toBe('2026-12-24T10:00:00.000Z')->and($r->json('segments.1.end'))->toBe('2026-12-24T10:02:00.000Z');
    expect($r->headers->get('Cache-Control'))->toContain('no-store');
    // plage qui ne chevauche rien / chevauche partiellement
    expect($this->getJson("/rec/{$this->cam->id}/range?from=2026-12-24T11:00:00Z&to=2026-12-24T12:00:00Z")->json('segments'))->toBe([]);
    expect($this->getJson("/rec/{$this->cam->id}/range?from=2026-12-24T10:00:30Z&to=2026-12-24T10:00:40Z")->json('segments'))->toHaveCount(1);
});

it('refuse la lecture sans droit : liste, jours et fichiers', function () {
    $this->getJson("/rec/{$this->cam->id}/range?from=2026-12-24T09:00:00Z&to=2026-12-24T11:00:00Z")->assertStatus(401);
    ($this->as)($this->other);
    $this->getJson("/rec/{$this->cam->id}/range?from=2026-12-24T09:00:00Z&to=2026-12-24T11:00:00Z")->assertForbidden();
    $this->getJson("/rec/{$this->cam->id}/days?month=2026-12")->assertForbidden();
    $this->get("/rec/seg/{$this->s1}")->assertForbidden();
    ($this->as)($this->user);
    $this->getJson("/rec/{$this->cam2->id}/range?from=2026-12-24T09:00:00Z&to=2026-12-24T11:00:00Z")->assertForbidden();   // caméra sans droit
    $this->get("/rec/seg/{$this->s3}")->assertForbidden();
    $this->get('/rec/seg/999999')->assertNotFound();
});

it('sert un segment par X-Accel-Redirect sans jamais exposer le chemin du disque', function () {
    ($this->as)($this->user);
    $r = $this->get("/rec/seg/{$this->s1}")->assertOk();
    expect($r->headers->get('X-Accel-Redirect'))->toBe('/_v/cam'.$this->cam->id.'/20261224T100000Z.mp4')
        ->and($r->headers->get('Content-Type'))->toBe('video/mp4')->and($r->headers->get('Cache-Control'))->toContain('no-store');
    expect($r->getContent())->toBe('');
});

it('refuse tout chemin de segment suspect (aucun en-tête construit)', function (string $path) {
    ($this->as)($this->admin);
    $id = DB::table('segments')->insertGetId(['camera_id' => $this->cam->id, 'start_at' => '2026-12-24 12:00:00', 'end_at' => '2026-12-24 12:01:00', 'path' => $path]);
    $this->get("/rec/seg/$id")->assertNotFound();
})->with(['../../etc/passwd', 'rec/cam1/../../x.mp4', 'rec/cam1/20261224T100000Z.mp4/../../x', "rec/cam1/20261224T100000Z.mp4\r\nX-Evil: 1", '/etc/passwd', 'rec/cam1/x.mp4', 'rec/cam1/20261224T100000Z.mp4.txt']);

it('limite la plage demandée et valide les dates', function () {
    ($this->as)($this->admin);
    $this->getJson("/rec/{$this->cam->id}/range?from=2026-12-01T00:00:00Z&to=2026-12-24T00:00:00Z")->assertStatus(422);
    $this->getJson("/rec/{$this->cam->id}/range?from=pas-une-date&to=2026-12-24T00:00:00Z")->assertStatus(422);
    $this->getJson("/rec/{$this->cam->id}/range?from=2026-12-24T10:00:00Z&to=2026-12-24T09:00:00Z")->assertStatus(422);
});

it('calendrier : jours locaux (Europe/Paris) ayant des enregistrements', function () {
    ($this->as)($this->admin);
    DB::table('segments')->insert(['camera_id' => $this->cam->id, 'start_at' => '2026-12-24 23:30:00', 'end_at' => '2026-12-24 23:31:00', 'path' => 'rec/cam1/20261224T233000Z.mp4']);   // 00:30 le 25 à Paris
    $days = $this->getJson("/rec/{$this->cam->id}/days?month=2026-12")->assertOk()->json('days');
    expect($days)->toBe(['2026-12-24', '2026-12-25']);
    $this->getJson("/rec/{$this->cam->id}/days?month=2026-13")->assertStatus(422);
});

it('page de relecture : liste uniquement les caméras autorisées, sans script en ligne', function () {
    ($this->as)($this->user);
    $html = $this->get('/lecture')->assertOk()->getContent();
    preg_match("/data-cameras='([^']*)'/", $html, $dm);
    $names = array_column(json_decode(html_entity_decode($dm[1]), true), 'name');
    expect($names)->toBe(['Entrée'])->and($html)->not->toContain('Jardin')->not->toContain('192.168')->and(preg_match('/<script(?![^>]*\bsrc=)/', $html))->toBe(0);
    $js = file_get_contents(public_path('js/playback.js'));
    preg_match_all('/\$\(\'([A-Za-z0-9_+-]+)\'\)/', $js, $m);
    expect(array_values(array_filter(array_unique($m[1]), fn ($id) => ! str_contains($html, 'id="'.$id.'"'))))->toBe([]);
});

it('réglages d\'enregistrement : administrateurs seulement, valeurs bornées, synchronisation', function () {
    $id = $this->cam->id;
    $this->cam->setCredentials('u', 'p');
    ($this->as)($this->user);
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'continuous', 'audio' => false])->assertForbidden();
    $this->postJson('/stockage/retention', ['retention_days' => 10])->assertForbidden();
    ($this->as)($this->admin);
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'continuous', 'audio' => true])->assertOk();
    expect($this->cam->fresh())->record_mode->toBe('continuous')->record_audio->toBeTrue();
    $sync = collect($this->core->calls)->first(fn ($c) => $c[1] === '/sync');
    expect(collect($sync[2]['cameras'])->firstWhere('id', $id)['record'])->toMatchArray(['mode' => 'continuous', 'audio' => true, 'pre_s' => 5, 'post_s' => 15]);
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'drop table', 'audio' => false])->assertStatus(422);
    $this->postJson('/stockage/retention', ['retention_days' => 0])->assertStatus(422);
    $this->postJson('/stockage/retention', ['retention_days' => 9999])->assertStatus(422);
    $this->postJson('/stockage/retention', ['retention_days' => 14])->assertOk();
    expect(Settings::get('retention_days'))->toBe('14');
});
