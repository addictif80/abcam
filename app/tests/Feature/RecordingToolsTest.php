<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\CoreClient;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrrt'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->core = new FakeCore;
    app()->instance(CoreClient::class, $this->core);
    $mk = fn ($l, $r) => User::create(['login' => $l, 'name' => $l, 'role' => $r, 'password' => 'un-mot-de-passe-long']);
    $this->admin = $mk('admin', 'admin');
    $this->user = $mk('user', 'user');           // export autorisé sur la caméra 1
    $this->look = $mk('look', 'user');           // voir seulement
    $this->viewer = $mk('viewer', 'viewer');
    $this->other = $mk('other', 'user');
    $this->cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    $g = fn ($u, $exp) => DB::table('camera_user')->insert(['camera_id' => $this->cam->id, 'user_id' => $u->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => $exp]);
    $g($this->user, true); $g($this->look, false); $g($this->viewer, true);
    $this->seg = fn ($start, $cam = null) => DB::table('segments')->insertGetId([
        'camera_id' => $cam ?? $this->cam->id, 'start_at' => $start, 'end_at' => date('Y-m-d H:i:s', strtotime($start.' UTC') + 60), 'size' => 1,
        'path' => 'rec/cam'.($cam ?? $this->cam->id).'/'.date('Ymd\THis\Z', strtotime($start.' UTC')).'.mp4',
    ]);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
});

it('range renvoie aussi événements et signets de la plage, droit d\'export indiqué', function () {
    ($this->seg)('2026-12-24 10:00:00');
    $ev = ['confidence' => null, 'ended_at' => null, 'thumb_path' => null, 'source' => 'motion'];
    DB::table('events')->insert([
        ['camera_id' => $this->cam->id, 'started_at' => '2026-12-24 10:00:10', 'type' => 'person'] + ['ended_at' => '2026-12-24 10:00:20', 'confidence' => 80, 'thumb_path' => 'ev/cam1/x_t.jpg'] + $ev,
        ['camera_id' => $this->cam->id, 'started_at' => '2026-12-25 10:00:10', 'type' => 'motion'] + $ev,                    // hors plage
        ['camera_id' => $this->cam2->id, 'started_at' => '2026-12-24 10:00:10', 'type' => 'motion'] + $ev,                   // autre caméra
    ]);
    DB::table('bookmarks')->insert(['camera_id' => $this->cam->id, 'user_id' => $this->user->id, 'at' => '2026-12-24 10:00:30', 'label' => 'Livraison']);
    $q = "/rec/{$this->cam->id}/range?from=2026-12-24T09:00:00Z&to=2026-12-24T11:00:00Z";
    ($this->as)($this->user);
    $r = $this->getJson($q)->assertOk();
    expect($r->json('events'))->toHaveCount(1)->and($r->json('events.0.type'))->toBe('person')->and($r->json('events.0.has_thumb'))->toBeTrue()->and($r->json('can_export'))->toBeTrue();
    expect($r->json('bookmarks.0'))->toMatchArray(['label' => 'Livraison', 'at' => '2026-12-24T10:00:30.000Z', 'mine' => true]);
    ($this->as)($this->look);
    expect($this->getJson($q)->json('can_export'))->toBeFalse()->and($this->getJson($q)->json('bookmarks.0.mine'))->toBeFalse();
    ($this->as)($this->other);
    $this->getJson($q)->assertForbidden();
});

it('image de survol : droit « voir », chemin du cache servi par X-Accel, instant arrondi', function () {
    $this->core->replies['POST /frame'] = [200, ['path' => 'ev/tl/cam'.$this->cam->id.'/1766570407000_320.jpg']];
    ($this->as)($this->look);
    $r = $this->get("/rec/{$this->cam->id}/frame?t=2026-12-24T10:00:07.800Z&w=320")->assertOk();
    expect($r->headers->get('X-Accel-Redirect'))->toBe('/_e/tl/cam'.$this->cam->id.'/1766570407000_320.jpg')->and($r->headers->get('Content-Type'))->toBe('image/jpeg')->and($r->headers->get('Cache-Control'))->toContain('no-store');
    $call = collect($this->core->calls)->first(fn ($c) => $c[1] === '/frame');
    expect($call[2])->toBe(['camera' => $this->cam->id, 'at' => '2026-12-24T10:00:05.000Z', 'width' => 320]);      // tranche de 5 s
    ($this->as)($this->other);
    $this->get("/rec/{$this->cam->id}/frame?t=2026-12-24T10:00:07Z")->assertForbidden();
    ($this->as)($this->look);
    $this->get("/rec/{$this->cam->id}/frame?t=2026-12-24T10:00:07Z&w=999")->assertStatus(302);                    // largeur non autorisée (validation)
    $this->core->replies['POST /frame'] = [404, ['error' => 'aucun enregistrement']];
    $this->get("/rec/{$this->cam->id}/frame?t=2026-12-24T10:00:07Z")->assertNotFound();
    $this->core->down = true;
    $this->get("/rec/{$this->cam->id}/frame?t=2026-12-24T10:00:07Z")->assertStatus(503);
});

it('refuse un chemin d\'image renvoyé par le service s\'il sort du format attendu', function (string $path) {
    $this->core->replies['POST /frame'] = [200, ['path' => $path]];
    ($this->as)($this->look);
    $this->get("/rec/{$this->cam->id}/frame?t=2026-12-24T10:00:07Z")->assertStatus(502);
})->with(['ev/tl/cam1/../../x.jpg', 'ev/tl/cam2/1766570407000_320.jpg', "ev/tl/cam1/1766570407000_320.jpg\r\nX: 1", '/etc/passwd', 'rec/cam1/20261224T100000Z.mp4']);

it('instantané : droit d\'export, téléchargement, audit', function () {
    $this->core->replies['POST /frame'] = [200, ['path' => 'ev/tl/cam'.$this->cam->id.'/1766570400000_0.jpg']];
    foreach ([$this->look, $this->viewer, $this->other] as $u) {
        ($this->as)($u);
        $this->get("/rec/{$this->cam->id}/instantane?t=2026-12-24T10:00:00Z")->assertForbidden();
    }
    ($this->as)($this->user);
    $r = $this->get("/rec/{$this->cam->id}/instantane?t=2026-12-24T10:00:00Z")->assertOk();
    expect($r->headers->get('Content-Disposition'))->toBe('attachment; filename="instantane-'.$this->cam->id.'-20261224T100000Z.jpg"')->and($r->headers->get('X-Accel-Redirect'))->toEndWith('_0.jpg');
    expect(collect($this->core->calls)->first(fn ($c) => $c[1] === '/frame')[2]['width'])->toBe(0);
    expect(DB::table('audit_log')->where('action', 'snapshot')->count())->toBe(1);
});

it('signets : créer, supprimer les siens, jamais ceux d\'un autre', function () {
    ($this->as)($this->look);
    $this->postJson("/rec/{$this->cam->id}/signets", ['at' => '2026-12-24T10:00:30Z', 'label' => 'x'])->assertForbidden();
    ($this->as)($this->viewer);
    $this->postJson("/rec/{$this->cam->id}/signets", ['at' => '2026-12-24T10:00:30Z', 'label' => 'x'])->assertForbidden();
    ($this->as)($this->user);
    $id = $this->postJson("/rec/{$this->cam->id}/signets", ['at' => '2026-12-24T10:00:30Z', 'label' => '  Livraison  '])->assertCreated()->json('id');
    expect(DB::table('bookmarks')->where('id', $id)->first())->toMatchArray(['label' => 'Livraison']);
    $this->postJson("/rec/{$this->cam->id}/signets", ['at' => '2026-12-24T10:00:30Z', 'label' => ''])->assertStatus(422);
    $this->postJson("/rec/{$this->cam->id}/signets", ['at' => '2026-12-24T10:00:30Z', 'label' => str_repeat('a', 81)])->assertStatus(422);
    $this->postJson("/rec/{$this->cam->id}/signets", ['at' => 'pas une date', 'label' => 'x'])->assertStatus(422);
    // un autre utilisateur (même droit d'export) ne peut pas supprimer ce signet ; l'administrateur peut
    $u2 = User::create(['login' => 'u2', 'name' => 'u2', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    DB::table('camera_user')->insert(['camera_id' => $this->cam->id, 'user_id' => $u2->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => true]);
    ($this->as)($u2);
    $this->postJson("/rec/signets/$id/supprimer")->assertForbidden();
    ($this->as)($this->other);
    $this->postJson("/rec/signets/$id/supprimer")->assertForbidden();
    ($this->as)($this->user);
    $this->postJson("/rec/signets/$id/supprimer")->assertOk();
    expect(DB::table('bookmarks')->count())->toBe(0);
    $this->postJson('/rec/signets/999/supprimer')->assertNotFound();
    ($this->as)($this->admin);
    $id2 = $this->postJson("/rec/{$this->cam->id}/signets", ['at' => '2026-12-24T10:00:30Z', 'label' => 'a'])->json('id');
    ($this->as)($this->admin);
    $this->postJson("/rec/signets/$id2/supprimer")->assertOk();
});

it('verrouille une plage de segments, et ne déverrouille pas ce qu\'un événement verrouillé protège', function () {
    $a = ($this->seg)('2026-12-24 10:00:00'); $b = ($this->seg)('2026-12-24 10:01:00'); $c = ($this->seg)('2026-12-24 10:30:00'); $o = ($this->seg)('2026-12-24 10:00:00', $this->cam2->id);
    ($this->as)($this->look);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:00:00Z', 'to' => '2026-12-24T10:02:00Z', 'locked' => true])->assertForbidden();
    ($this->as)($this->user);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:00:30Z', 'to' => '2026-12-24T10:01:10Z', 'locked' => true])->assertOk();
    expect(DB::table('segments')->whereIn('id', [$a, $b, $c, $o])->orderBy('id')->pluck('locked')->map(fn ($v) => (int) $v)->all())->toBe([1, 1, 0, 0]);
    DB::table('events')->insert(['camera_id' => $this->cam->id, 'started_at' => '2026-12-24 10:01:20', 'ended_at' => '2026-12-24 10:01:25', 'type' => 'motion', 'source' => 'motion', 'locked' => true]);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:00:00Z', 'to' => '2026-12-24T10:02:00Z', 'locked' => false])->assertOk();
    expect((int) DB::table('segments')->where('id', $b)->value('locked'))->toBe(1);       // protégé par l'événement verrouillé
    // un segment que rien ne protège est bien libéré
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:30:10Z', 'to' => '2026-12-24T10:30:50Z', 'locked' => true])->assertOk();
    expect((int) DB::table('segments')->where('id', $c)->value('locked'))->toBe(1);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:30:10Z', 'to' => '2026-12-24T10:30:50Z', 'locked' => false])->assertOk();
    expect((int) DB::table('segments')->where('id', $c)->value('locked'))->toBe(0);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:00:00Z', 'to' => '2026-12-24T18:00:00Z', 'locked' => true])->assertStatus(422);   // plage trop longue
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T10:02:00Z', 'to' => '2026-12-24T10:00:00Z', 'locked' => true])->assertStatus(422);
});

it('export : crée la demande, la confie à nvr-core, limite durée et nombre, droit d\'export requis', function () {
    foreach ([$this->look, $this->viewer, $this->other] as $u) {
        ($this->as)($u);
        $this->postJson("/rec/{$this->cam->id}/exports", ['from' => '2026-12-24T10:00:00Z', 'to' => '2026-12-24T10:01:00Z'])->assertForbidden();
    }
    ($this->as)($this->user);
    $id = $this->postJson("/rec/{$this->cam->id}/exports", ['from' => '2026-12-24T10:00:00Z', 'to' => '2026-12-24T10:01:00Z'])->assertStatus(202)->json('id');
    expect(DB::table('exports')->where('id', $id)->first())->toMatchArray(['status' => 'pending', 'user_id' => $this->user->id]);
    expect(collect($this->core->calls)->contains(fn ($c) => $c[0] === 'POST' && $c[1] === "/export/$id"))->toBeTrue();
    expect(DB::table('exports')->where('id', $id)->value('expires_at'))->toBeGreaterThan(now('UTC')->addHours(23)->format('Y-m-d H:i:s'));
    $this->postJson("/rec/{$this->cam->id}/exports", ['from' => '2026-12-24T10:00:00Z', 'to' => '2026-12-24T10:31:00Z'])->assertStatus(422);       // > 30 min
    $this->postJson("/rec/{$this->cam->id}/exports", ['from' => '2026-12-24T10:10:00Z', 'to' => '2026-12-24T10:11:00Z'])->assertStatus(202);
    $this->postJson("/rec/{$this->cam->id}/exports", ['from' => '2026-12-24T10:20:00Z', 'to' => '2026-12-24T10:21:00Z'])->assertStatus(429);        // deux en cours au plus
    $this->core->down = true;
    DB::table('exports')->update(['status' => 'done']);
    $f = $this->postJson("/rec/{$this->cam->id}/exports", ['from' => '2026-12-24T10:30:00Z', 'to' => '2026-12-24T10:31:00Z'])->assertStatus(202)->json('id');
    expect(DB::table('exports')->where('id', $f)->value('status'))->toBe('failed');
});

it('export : statut et téléchargement réservés à son auteur (ou admin), expiration, droit actuel', function () {
    ($this->as)($this->user);
    $id = $this->postJson("/rec/{$this->cam->id}/exports", ['from' => '2026-12-24T10:00:00Z', 'to' => '2026-12-24T10:01:00Z'])->json('id');
    expect($this->getJson("/rec/exports/$id")->assertOk()->json('status'))->toBe('pending');
    $this->get("/rec/exports/$id/fichier")->assertNotFound();                                        // pas terminé
    DB::table('exports')->where('id', $id)->update(['status' => 'done', 'path' => "ev/exports/$id.mp4", 'size' => 5]);
    $r = $this->get("/rec/exports/$id/fichier")->assertOk();
    expect($r->headers->get('X-Accel-Redirect'))->toBe("/_e/exports/$id.mp4")->and($r->headers->get('Content-Disposition'))->toContain('attachment; filename="extrait-cam');
    expect(DB::table('audit_log')->where('action', 'export_downloaded')->count())->toBe(1);
    ($this->as)($this->look);
    $this->getJson("/rec/exports/$id")->assertForbidden();
    $this->get("/rec/exports/$id/fichier")->assertForbidden();
    ($this->as)($this->admin);
    $this->get("/rec/exports/$id/fichier")->assertOk();
    // droit d'export retiré : plus de téléchargement, même pour l'auteur
    DB::table('camera_user')->where('user_id', $this->user->id)->update(['can_export' => false]);
    ($this->as)($this->user);
    $this->get("/rec/exports/$id/fichier")->assertForbidden();
    DB::table('camera_user')->where('user_id', $this->user->id)->update(['can_export' => true]);
    DB::table('exports')->where('id', $id)->update(['expires_at' => '2020-01-01 00:00:00']);
    $this->get("/rec/exports/$id/fichier")->assertNotFound();                                       // expiré
    DB::table('exports')->where('id', $id)->update(['expires_at' => '2099-01-01 00:00:00', 'path' => '../../etc/passwd']);
    $this->get("/rec/exports/$id/fichier")->assertNotFound();                                       // chemin suspect
    $this->getJson('/rec/exports/99999')->assertNotFound();
});

it('aperçu d\'une caméra pour l\'éditeur de zones : administrateurs seulement, JPEG vérifié', function () {
    $jpeg = "\xff\xd8\xff\xe0".str_repeat('x', 40);
    $this->core->replies['GET /camera/'.$this->cam->id.'/frame'] = [200, ['jpeg_b64' => base64_encode($jpeg)]];
    ($this->as)($this->user);
    $this->get("/cameras/{$this->cam->id}/apercu")->assertForbidden();
    ($this->as)($this->admin);
    $r = $this->get("/cameras/{$this->cam->id}/apercu")->assertOk();
    expect($r->getContent())->toBe($jpeg)->and($r->headers->get('Content-Type'))->toBe('image/jpeg')->and($r->headers->get('Cache-Control'))->toContain('no-store');
    $this->core->replies['GET /camera/'.$this->cam->id.'/frame'] = [200, ['jpeg_b64' => base64_encode('<html>pas une image</html>')]];
    $this->get("/cameras/{$this->cam->id}/apercu")->assertStatus(502);
    $this->core->replies['GET /camera/'.$this->cam->id.'/frame'] = [502, ['error' => 'aucune image reçue']];
    $this->get("/cameras/{$this->cam->id}/apercu")->assertStatus(502);
    $this->core->down = true;
    $this->get("/cameras/{$this->cam->id}/apercu")->assertStatus(503);
});

it('l\'écran Caméras contient l\'éditeur de zones, sans script en ligne, et tous les éléments qu\'il utilise', function () {
    ($this->as)($this->admin);
    $html = $this->get('/cameras')->assertOk()->getContent();
    expect($html)->toContain('js-zones')->and(preg_match('/<script(?![^>]*\bsrc=)/', $html))->toBe(0);
    $js = file_get_contents(public_path('js/zones.js'));
    preg_match_all('/\$\(\'([A-Za-z0-9_]+)\'\)/', $js, $m);
    expect(array_values(array_filter(array_unique($m[1]), fn ($id) => ! str_contains($html, 'id="'.$id.'"'))))->toBe([]);
    expect($html)->toMatch('#src="/js/zones\.js\?v=\d+"#');
});

it('enregistrement sur événement : exige la détection, et la détection ne peut pas être coupée tant qu\'il est actif', function () {
    $id = $this->cam->id;
    $this->cam->setCredentials('u', 'p');
    ($this->as)($this->user);
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'event', 'audio' => false])->assertForbidden();
    ($this->as)($this->admin);
    $r = $this->postJson("/cameras/$id/enregistrement", ['mode' => 'event', 'audio' => false])->assertStatus(422);
    expect($r->json('message'))->toContain('détection de mouvement')->and($this->cam->fresh()->record_mode)->not->toBe('event');
    $this->postJson("/cameras/$id/detection", ['enabled' => true, 'sensitivity' => 5, 'pre_s' => 5, 'post_s' => 15])->assertOk();
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'event', 'audio' => false])->assertOk();
    expect($this->cam->fresh()->record_mode)->toBe('event');
    $this->postJson("/cameras/$id/detection", ['enabled' => false, 'sensitivity' => 5, 'pre_s' => 5, 'post_s' => 15])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'sur événement'));
    expect($this->cam->fresh()->detect['enabled'])->toBeTrue();
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'off', 'audio' => false])->assertOk();
    $this->postJson("/cameras/$id/detection", ['enabled' => false, 'sensitivity' => 5, 'pre_s' => 5, 'post_s' => 15])->assertOk();
});

it('planning hebdomadaire : validé strictement, enregistré, envoyé à nvr-core avec le fuseau du serveur', function () {
    $id = $this->cam->id;
    $this->cam->setCredentials('u', 'p');
    ($this->as)($this->admin);
    $win = ['days' => [1, 2, 3, 4, 5], 'from' => '08:00', 'to' => '18:30', 'mode' => 'continuous'];
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'schedule', 'audio' => false])->assertStatus(422);                                   // aucun planning
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'schedule', 'audio' => false, 'schedule' => ['windows' => []]])->assertStatus(422);
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'schedule', 'audio' => false, 'schedule' => ['windows' => [$win, ['days' => [6, 7], 'from' => '22:00', 'to' => '24:00', 'mode' => 'continuous']]]])->assertOk();
    $saved = $this->cam->fresh();
    expect($saved->record_mode)->toBe('schedule')->and($saved->record_schedule['windows'])->toHaveCount(2)->and($saved->record_schedule['windows'][1]['to'])->toBe('24:00');
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    $sent = collect($sync[2]['cameras'])->firstWhere('id', $id)['record'];
    expect($sent['mode'])->toBe('schedule')->and($sent['schedule']['tz'])->toBe(config('nvr.timezone'))->and($sent['schedule']['windows'][0]['from'])->toBe('08:00');
    // le mode peut changer sans perdre le planning enregistré
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'off', 'audio' => false])->assertOk();
    expect($this->cam->fresh()->record_schedule['windows'])->toHaveCount(2);
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'schedule', 'audio' => false])->assertOk();                                       // reprend le planning existant
    foreach ([
        ['days' => [], 'from' => '08:00', 'to' => '09:00', 'mode' => 'continuous'], ['days' => [0], 'from' => '08:00', 'to' => '09:00', 'mode' => 'continuous'],
        ['days' => [8], 'from' => '08:00', 'to' => '09:00', 'mode' => 'continuous'],
        ['days' => [1], 'from' => '8h', 'to' => '09:00', 'mode' => 'continuous'], ['days' => [1], 'from' => '24:00', 'to' => '09:00', 'mode' => 'continuous'],
        ['days' => [1], 'from' => '08:00', 'to' => '25:00', 'mode' => 'continuous'], ['days' => [1], 'from' => '08:00', 'to' => '08:00', 'mode' => 'continuous'],
        ['days' => [1], 'from' => '08:00', 'to' => '09:00', 'mode' => 'toujours'], ['days' => [1], 'from' => '08:00', 'to' => '09:00'],
    ] as $bad) {
        $this->postJson("/cameras/$id/enregistrement", ['mode' => 'schedule', 'audio' => false, 'schedule' => ['windows' => [$bad]]])->assertStatus(422);
    }
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'schedule', 'audio' => false, 'schedule' => ['windows' => array_fill(0, 29, $win)]])->assertStatus(422);   // 28 plages au plus
    expect($this->cam->fresh()->record_schedule['windows'])->toHaveCount(2);                                                                     // les refus n'ont rien modifié
    // plusieurs plages qui partagent les mêmes jours sont normales ; un jour répété dans une plage est dédoublonné
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'schedule', 'audio' => false, 'schedule' => ['windows' => [$win, $win, ['days' => [3, 3, 4], 'from' => '01:00', 'to' => '02:00', 'mode' => 'continuous']]]])->assertOk();
    expect($this->cam->fresh()->record_schedule['windows'][2]['days'])->toBe([3, 4])->and($this->cam->fresh()->record_schedule['windows'])->toHaveCount(3);
});

it('planning avec une plage « sur événement » : exige aussi la détection', function () {
    $id = $this->cam->id;
    $this->cam->setCredentials('u', 'p');
    ($this->as)($this->admin);
    $plan = ['windows' => [['days' => [1], 'from' => '22:00', 'to' => '06:00', 'mode' => 'event']]];
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'schedule', 'audio' => false, 'schedule' => $plan])->assertStatus(422);
    $this->postJson("/cameras/$id/detection", ['enabled' => true, 'sensitivity' => 5, 'pre_s' => 5, 'post_s' => 15])->assertOk();
    $this->postJson("/cameras/$id/enregistrement", ['mode' => 'schedule', 'audio' => false, 'schedule' => $plan])->assertOk();
    $this->postJson("/cameras/$id/detection", ['enabled' => false, 'sensitivity' => 5, 'pre_s' => 5, 'post_s' => 15])->assertStatus(422);
});

it('l\'écran Caméras propose les 4 modes et l\'éditeur de planning', function () {
    ($this->as)($this->admin);
    $html = $this->get('/cameras')->assertOk()->getContent();
    foreach (['value="off"', 'value="continuous"', 'value="event"', 'value="schedule"', 'js-plan', 'id="pland"'] as $needle) {
        expect($html)->toContain($needle);
    }
    expect($html)->toMatch('#src="/js/schedule\.js\?v=\d+"#');
    $js = file_get_contents(public_path('js/schedule.js'));
    preg_match_all('/\$\(\'([A-Za-z0-9_]+)\'\)/', $js, $m);
    expect(array_values(array_filter(array_unique($m[1]), fn ($id) => ! str_contains($html, 'id="'.$id.'"'))))->toBe([]);
});
