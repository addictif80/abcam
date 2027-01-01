<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\CoreClient;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrev'.bin2hex(random_bytes(4));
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
    $this->other = $mk('other', 'user');
    $this->cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    DB::table('camera_user')->insert([
        ['camera_id' => $this->cam->id, 'user_id' => $this->user->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => true],
        ['camera_id' => $this->cam->id, 'user_id' => $this->viewer->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => true],
    ]);
    $ev = fn ($cam, $start, $o = []) => DB::table('events')->insertGetId($o + [
        'camera_id' => $cam, 'started_at' => $start, 'ended_at' => date('Y-m-d H:i:s', strtotime($start.' UTC') + 10), 'type' => 'motion', 'confidence' => 70, 'source' => 'motion',
        'image_path' => 'ev/cam'.$cam.'/'.date('Ymd\THis\Z', strtotime($start.' UTC')).'_1.jpg', 'thumb_path' => 'ev/cam'.$cam.'/'.date('Ymd\THis\Z', strtotime($start.' UTC')).'_1_t.jpg',
        'clip_path' => 'ev/cam'.$cam.'/'.date('Ymd\THis\Z', strtotime($start.' UTC')).'_1.mp4', 'bbox' => json_encode([0.1, 0.2, 0.3, 0.4]),
    ]);
    $this->e1 = $ev($this->cam->id, '2026-12-24 10:00:00');
    $this->e2 = $ev($this->cam->id, '2026-12-24 11:00:00', ['type' => 'person']);
    $this->e3 = $ev($this->cam->id, '2026-12-24 12:00:00', ['image_path' => null, 'thumb_path' => null, 'clip_path' => null, 'bbox' => null]);
    $this->e4 = $ev($this->cam2->id, '2026-12-24 11:30:00');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
});

it('liste uniquement les événements des caméras autorisées, du plus récent au plus ancien', function () {
    ($this->as)($this->user);
    $r = $this->getJson('/evenements/liste')->assertOk();
    expect(array_column($r->json('events'), 'id'))->toBe([$this->e3, $this->e2, $this->e1])->and($r->json('more'))->toBeFalse();
    expect($r->json('events.2'))->toMatchArray(['camera' => 'Entrée', 'type' => 'motion', 'start' => '2026-12-24T10:00:00.000Z', 'has_thumb' => true, 'has_clip' => true, 'locked' => false]);
    expect(json_encode($r->json()))->not->toContain('image_path')->not->toContain('ev/cam');   // aucun chemin disque
    ($this->as)($this->other);
    expect($this->getJson('/evenements/liste')->json('events'))->toBe([]);
    ($this->as)($this->admin);
    expect(array_column($this->getJson('/evenements/liste')->json('events'), 'id'))->toBe([$this->e3, $this->e4, $this->e2, $this->e1]);
});

it('filtre par caméra, type, jour local et verrouillage', function () {
    ($this->as)($this->admin);
    expect(array_column($this->getJson('/evenements/liste?camera='.$this->cam2->id)->json('events'), 'id'))->toBe([$this->e4]);
    expect(array_column($this->getJson('/evenements/liste?type=person')->json('events'), 'id'))->toBe([$this->e2]);
    expect(array_column($this->getJson('/evenements/liste?from=2026-12-24T10:30:00Z&to=2026-12-24T11:45:00Z')->json('events'), 'id'))->toBe([$this->e4, $this->e2]);
    DB::table('events')->where('id', $this->e1)->update(['locked' => true]);
    expect(array_column($this->getJson('/evenements/liste?locked=1')->json('events'), 'id'))->toBe([$this->e1]);
    $this->getJson('/evenements/liste?type=nimporte')->assertStatus(422);
});

it('pagine par curseur', function () {
    ($this->as)($this->admin);
    for ($i = 0; $i < 70; $i++) {
        DB::table('events')->insert(['camera_id' => $this->cam->id, 'started_at' => date('Y-m-d H:i:s', strtotime('2026-12-25 00:00:00 UTC') + $i * 60), 'type' => 'motion', 'source' => 'motion']);
    }
    $p1 = $this->getJson('/evenements/liste')->json();
    expect($p1['events'])->toHaveCount(60)->and($p1['more'])->toBeTrue();
    $p2 = $this->getJson('/evenements/liste?before_id='.end($p1['events'])['id'])->json();
    expect($p2['events'])->toHaveCount(14)->and($p2['more'])->toBeFalse();
    expect(count(array_unique(array_merge(array_column($p1['events'], 'id'), array_column($p2['events'], 'id')))))->toBe(74);
});

it('détail : précédent et suivant dans les caméras autorisées', function () {
    ($this->as)($this->user);
    $d = $this->getJson("/evenements/{$this->e2}")->assertOk()->json();
    expect($d['prev_id'])->toBe($this->e1)->and($d['next_id'])->toBe($this->e3)->and($d['bbox'])->toBe([0.1, 0.2, 0.3, 0.4]);
    expect($this->getJson("/evenements/{$this->e1}")->json('prev_id'))->toBeNull();
    expect($this->getJson("/evenements/{$this->e3}")->json('next_id'))->toBeNull();
    ($this->as)($this->admin);
    expect($this->getJson("/evenements/{$this->e2}")->json('next_id'))->toBe($this->e4);      // l'admin voit aussi la caméra 2
});

it('refuse tout accès sans droit : détail, fichiers, verrou', function () {
    $this->getJson("/evenements/{$this->e1}")->assertStatus(401);
    ($this->as)($this->other);
    $this->getJson("/evenements/{$this->e1}")->assertForbidden();
    $this->get("/evenements/{$this->e1}/image")->assertForbidden();
    $this->get("/evenements/{$this->e1}/clip")->assertForbidden();
    $this->postJson("/evenements/{$this->e1}/verrou", ['locked' => true])->assertForbidden();
    ($this->as)($this->user);
    $this->getJson("/evenements/{$this->e4}")->assertForbidden();                                // autre caméra
    $this->get("/evenements/{$this->e4}/vignette")->assertForbidden();
    $this->getJson('/evenements/999999')->assertNotFound();
});

it('sert image, vignette et clip par X-Accel-Redirect sans exposer le disque', function () {
    ($this->as)($this->user);
    $r = $this->get("/evenements/{$this->e1}/image")->assertOk();
    expect($r->headers->get('X-Accel-Redirect'))->toBe('/_e/cam'.$this->cam->id.'/20261224T100000Z_1.jpg')->and($r->headers->get('Content-Type'))->toBe('image/jpeg')->and($r->headers->get('Cache-Control'))->toContain('no-store');
    expect($this->get("/evenements/{$this->e1}/clip")->headers->get('Content-Type'))->toBe('video/mp4');
    expect($this->get("/evenements/{$this->e1}/vignette")->headers->get('X-Accel-Redirect'))->toBe('/_e/cam'.$this->cam->id.'/20261224T100000Z_1_t.jpg');
    $this->get("/evenements/{$this->e3}/image")->assertNotFound();                               // pas d'image enregistrée
    $this->get("/evenements/{$this->e1}/autre")->assertNotFound();
});

it('refuse un chemin de fichier suspect', function (string $path) {
    ($this->as)($this->admin);
    DB::table('events')->where('id', $this->e1)->update(['image_path' => $path]);
    $this->get("/evenements/{$this->e1}/image")->assertNotFound();
})->with(['../../etc/passwd', 'ev/cam1/../../x.jpg', 'ev/cam1/20261224T100000Z_1.jpg/../x', "ev/cam1/20261224T100000Z_1.jpg\r\nX-A: 1", '/etc/passwd', 'ev/cam1/x.jpg', 'rec/cam1/20261224T100000Z.mp4']);

it('verrouille l\'événement ET les segments de la relecture, et ne déverrouille que ce que personne d\'autre ne protège', function () {
    ($this->as)($this->user);
    $seg = fn ($t) => DB::table('segments')->insertGetId(['camera_id' => $this->cam->id, 'start_at' => $t, 'end_at' => date('Y-m-d H:i:s', strtotime($t.' UTC') + 60), 'path' => 'rec/cam1/'.date('Ymd\THis\Z', strtotime($t.' UTC')).'.mp4']);
    $a = $seg('2026-12-24 09:59:30'); $b = $seg('2026-12-24 10:00:30'); $far = $seg('2026-12-24 15:00:00');
    $this->postJson("/evenements/{$this->e1}/verrou", ['locked' => true])->assertOk();
    expect(DB::table('events')->where('id', $this->e1)->value('locked'))->toBe(1);
    expect(DB::table('segments')->whereIn('id', [$a, $b])->pluck('locked')->all())->toBe([1, 1]);
    expect(DB::table('segments')->where('id', $far)->value('locked'))->toBe(0);
    // un deuxième événement verrouillé voisin protège le segment partagé
    $e5 = DB::table('events')->insertGetId(['camera_id' => $this->cam->id, 'started_at' => '2026-12-24 10:01:00', 'ended_at' => '2026-12-24 10:01:10', 'type' => 'motion', 'source' => 'motion', 'locked' => true]);
    $this->postJson("/evenements/{$this->e1}/verrou", ['locked' => false])->assertOk();
    expect(DB::table('segments')->whereIn('id', [$a, $b])->pluck('locked')->all())->toBe([1, 1]);   // tous deux dans la zone protégée par l'autre événement
    DB::table('events')->where('id', $e5)->update(['locked' => false]);
    $this->postJson("/evenements/{$this->e1}/verrou", ['locked' => true])->assertOk();
    $this->postJson("/evenements/{$this->e1}/verrou", ['locked' => false])->assertOk();
    expect(DB::table('segments')->whereIn('id', [$a, $b])->pluck('locked')->all())->toBe([0, 0]);
    expect(DB::table('audit_log')->whereIn('action', ['event_locked', 'event_unlocked'])->count())->toBe(4);
});

it('un compte sans droit d\'export ne peut pas verrouiller', function () {
    $noexp = User::create(['login' => 'ne', 'name' => 'ne', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    DB::table('camera_user')->insert(['camera_id' => $this->cam->id, 'user_id' => $noexp->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    ($this->as)($noexp);
    expect($this->getJson("/evenements/{$this->e1}")->json('can_lock'))->toBeFalse();
    $this->postJson("/evenements/{$this->e1}/verrou", ['locked' => true])->assertForbidden();
    ($this->as)($this->viewer);                                                                  // viewer : droit d'export ignoré (lecture seule)
    $this->postJson("/evenements/{$this->e1}/verrou", ['locked' => true])->assertForbidden();
});

it('événements récents : amorçage puis nouveautés, caméras autorisées seulement', function () {
    ($this->as)($this->user);
    $r0 = $this->getJson('/evenements/recents')->assertOk()->json();
    expect($r0['events'])->toBe([])->and($r0['last_id'])->toBe($this->e3);
    $new = DB::table('events')->insertGetId(['camera_id' => $this->cam->id, 'started_at' => '2026-12-24 13:00:00', 'type' => 'motion', 'source' => 'motion']);
    DB::table('events')->insert(['camera_id' => $this->cam2->id, 'started_at' => '2026-12-24 13:01:00', 'type' => 'motion', 'source' => 'motion']);
    $r1 = $this->getJson('/evenements/recents?since_id='.$r0['last_id'])->json();
    expect(array_column($r1['events'], 'id'))->toBe([$new])->and($r1['events'][0]['camera_id'])->toBe($this->cam->id);
});

it('détection : réglages validés, administrateurs seulement, envoyés à nvr-core', function () {
    $id = $this->cam->id;
    $this->cam->setCredentials('u', 'p');
    $payload = ['enabled' => true, 'sensitivity' => 7, 'pre_s' => 5, 'post_s' => 15, 'zones' => [[0.1, 0.1, 0.5, 0.5]], 'masks' => [[0.6, 0.6, 0.3, 0.3]]];
    ($this->as)($this->user);
    $this->postJson("/cameras/$id/detection", $payload)->assertForbidden();
    ($this->as)($this->admin);
    $this->postJson("/cameras/$id/detection", $payload)->assertOk();
    $fresh = $this->cam->fresh();
    expect($fresh->detect)->toBe(['enabled' => true, 'sensitivity' => 7, 'zones' => [[[0.1, 0.1], [0.6, 0.1], [0.6, 0.6], [0.1, 0.6]]], 'masks' => [[[0.6, 0.6], [0.9, 0.6], [0.9, 0.9], [0.6, 0.9]]]])->and($fresh->pre_roll_s)->toBe(5);          // les anciens rectangles sont enregistrés en formes à quatre points
    $sync = collect($this->core->calls)->first(fn ($c) => $c[1] === '/sync');
    expect(collect($sync[2]['cameras'])->firstWhere('id', $id)['record']['detect']['sensitivity'])->toBe(7);
    foreach ([['sensitivity' => 0], ['sensitivity' => 11], ['pre_s' => 99], ['post_s' => 500], ['zones' => [[2, 0, 1, 1]]], ['masks' => [['a', 'b', 'c', 'd']]], ['zones' => [[0.1, 0.1]]]] as $bad) {
        $this->postJson("/cameras/$id/detection", array_merge($payload, $bad))->assertStatus(422);
    }
});

it('la page des événements : caméras autorisées, aucun script en ligne, éléments présents', function () {
    ($this->as)($this->user);
    $html = $this->get('/evenements')->assertOk()->getContent();
    expect($html)->toContain('Entrée')->not->toContain('Jardin')->and(preg_match('/<script(?![^>]*\bsrc=)/', $html))->toBe(0);
    $js = file_get_contents(public_path('js/events.js'));
    preg_match_all('/\$\(\'([A-Za-z0-9_]+)\'\)/', $js, $m);
    expect(array_values(array_filter(array_unique($m[1]), fn ($id) => ! str_contains($html, 'id="'.$id.'"'))))->toBe([]);
});

it('conserver une plage dans la relecture verrouille AUSSI les événements qu\'elle contient (et ils apparaissent dans « verrouillés »)', function () {
    ($this->as)($this->user);
    $seg = fn ($t) => DB::table('segments')->insertGetId(['camera_id' => $this->cam->id, 'start_at' => $t, 'end_at' => date('Y-m-d H:i:s', strtotime($t.' UTC') + 60), 'path' => 'rec/cam1/'.date('Ymd\THis\Z', strtotime($t.' UTC')).'.mp4', 'size' => 1]);
    $s2 = $seg('2026-12-24 11:00:00'); $sFar = $seg('2026-12-24 14:00:00');
    expect($this->getJson('/evenements/liste?locked=1')->json('events'))->toBe([]);                                 // rien de verrouillé au départ
    $r = $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:30:00Z', 'to' => '2026-12-24T11:30:00Z', 'locked' => true])->assertOk();
    expect($r->json('events'))->toBe(1);                                                                               // e2 (11:00) seulement
    expect(DB::table('events')->whereIn('id', [$this->e1, $this->e3, $this->e4])->pluck('locked')->map(fn ($v) => (int) $v)->all())->toBe([0, 0, 0])
        ->and((int) DB::table('events')->where('id', $this->e2)->value('locked'))->toBe(1)
        ->and((int) DB::table('segments')->where('id', $s2)->value('locked'))->toBe(1)
        ->and((int) DB::table('segments')->where('id', $sFar)->value('locked'))->toBe(0);
    $l = $this->getJson('/evenements/liste?locked=1')->json('events');                                               // le symptôme signalé : la liste « verrouillés » restait vide
    expect(array_column($l, 'id'))->toBe([$this->e2])->and($l[0]['locked'])->toBeTrue();
    expect(DB::table('audit_log')->where('action', 'range_locked')->value('detail'))->toContain('1 événement');
});

it('les événements qui chevauchent les bords de la plage sont verrouillés, ceux qui n\'y touchent pas non', function () {
    ($this->as)($this->user);
    $open = DB::table('events')->insertGetId(['camera_id' => $this->cam->id, 'started_at' => '2026-12-24 13:00:00', 'ended_at' => null, 'type' => 'motion', 'source' => 'motion']);   // événement en cours (sans fin)
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T09:59:55Z', 'to' => '2026-12-24T10:00:05Z', 'locked' => true])->assertOk()->assertJsonPath('events', 1);   // e1 : 10:00:00 → 10:00:10
    expect((int) DB::table('events')->where('id', $this->e1)->value('locked'))->toBe(1);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T12:59:00Z', 'to' => '2026-12-24T13:01:00Z', 'locked' => true])->assertOk()->assertJsonPath('events', 1);
    expect((int) DB::table('events')->where('id', $open)->value('locked'))->toBe(1)->and((int) DB::table('events')->where('id', $this->e3)->value('locked'))->toBe(0);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:00:10Z', 'to' => '2026-12-24T10:10:00Z', 'locked' => true])->assertOk()->assertJsonPath('events', 0);   // juste après la fin de e1
});

it('libérer une plage ne déverrouille pas les événements, et la vidéo qu\'ils protègent reste verrouillée', function () {
    ($this->as)($this->user);
    $seg = DB::table('segments')->insertGetId(['camera_id' => $this->cam->id, 'start_at' => '2026-12-24 11:00:00', 'end_at' => '2026-12-24 11:01:00', 'path' => 'rec/cam1/20261224T110000Z.mp4', 'size' => 1]);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:50:00Z', 'to' => '2026-12-24T11:10:00Z', 'locked' => true])->assertOk();
    $r = $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:50:00Z', 'to' => '2026-12-24T11:10:00Z', 'locked' => false])->assertOk();
    expect($r->json('events'))->toBe(0)
        ->and((int) DB::table('events')->where('id', $this->e2)->value('locked'))->toBe(1)                      // l'événement reste conservé
        ->and((int) DB::table('segments')->where('id', $seg)->value('locked'))->toBe(1);                       // et la vidéo qu'il protège aussi
    $this->postJson("/evenements/{$this->e2}/verrou", ['locked' => false])->assertOk();                        // c'est en déverrouillant l'événement qu'on libère tout
    expect((int) DB::table('segments')->where('id', $seg)->value('locked'))->toBe(0);
});

it('conserver une plage : droits par caméra, autre caméra intacte, plage trop longue refusée', function () {
    ($this->as)($this->other);                                                                                        // aucun droit sur la caméra
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:30:00Z', 'to' => '2026-12-24T11:30:00Z', 'locked' => true])->assertForbidden();
    expect((int) DB::table('events')->where('id', $this->e2)->value('locked'))->toBe(0);
    ($this->as)($this->admin);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T11:00:00Z', 'to' => '2026-12-24T11:45:00Z', 'locked' => true])->assertOk()->assertJsonPath('events', 1);
    expect((int) DB::table('events')->where('id', $this->e4)->value('locked'))->toBe(0);                           // e4 : autre caméra, même heure
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T00:00:00Z', 'to' => '2026-12-24T07:00:00Z', 'locked' => true])->assertStatus(422);
});

it('conserver une plage envoie aussi les fichiers des événements verrouillés hors site', function () {
    Settings::set('offsite_enabled', '1'); Settings::set('offsite_host', '100.64.0.9'); Settings::set('offsite_key', 'NVRK-AAAA-BBBB', true);
    ($this->as)($this->user);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:30:00Z', 'to' => '2026-12-24T11:30:00Z', 'locked' => true])->assertOk();
    $paths = DB::table('offsite_files')->pluck('path')->all();
    expect($paths)->toContain('ev/cam'.$this->cam->id.'/20261224T110000Z_1.jpg')->toContain('ev/cam'.$this->cam->id.'/20261224T110000Z_1.mp4')->toContain('ev/cam'.$this->cam->id.'/20261224T110000Z_1_t.jpg')
        ->and(collect($paths)->contains(fn ($p) => str_contains($p, '20261224T100000Z')))->toBeFalse();                                        // pas ceux des événements hors plage
});
