<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Accès à l'objet d'un AUTRE : « mallory » n'a de droits que sur la caméra 2 ; « alice » possède ses appareils, ses exports, ses signets et ses dispositions, et voit la caméra 1.
 * Aucune route ne doit laisser mallory lire, modifier ou supprimer ce qui n'est pas à elle (réponse 403 / 404, et rien ne change en base).
 */
beforeEach(function () {
    $base = sys_get_temp_dir().'/nvridor'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Cache::flush();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $mk = fn ($l) => User::create(['login' => $l, 'name' => $l, 'source' => 'ldap', 'role' => 'user', 'email' => "$l@example.org", 'password' => 'x'.bin2hex(random_bytes(8)), 'groups_checked_at' => now()]);
    $this->alice = $mk('alice'); $this->mallory = $mk('mallory');
    $this->c1 = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']); $this->c2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    $g = fn ($u, $c) => DB::table('camera_user')->insert(['camera_id' => $c->id, 'user_id' => $u->id, 'can_view' => true, 'can_ptz' => true, 'can_export' => true]);
    $g($this->alice, $this->c1); $g($this->mallory, $this->c2);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->ok = [401, 403, 404];
});

it('exports : un autre utilisateur ne voit ni l\'état ni le fichier de l\'export d\'autrui', function () {
    $id = DB::table('exports')->insertGetId(['camera_id' => $this->c1->id, 'user_id' => $this->alice->id, 'from_at' => '2026-12-28 10:00:00.000', 'to_at' => '2026-12-28 10:01:00.000', 'status' => 'done', 'path' => 'ex/a.mp4', 'size' => 10, 'expires_at' => now()->addDay()]);
    ($this->as)($this->mallory);
    expect($this->getJson("/rec/exports/{$id}")->status())->toBeIn($this->ok)->and($this->get("/rec/exports/{$id}/fichier")->status())->toBeIn($this->ok);
    ($this->as)($this->alice);
    expect($this->getJson("/rec/exports/{$id}")->status())->toBe(200);
});

it('signets : on ne supprime pas le signet d\'une caméra qu\'on ne voit pas', function () {
    $id = DB::table('bookmarks')->insertGetId(['camera_id' => $this->c1->id, 'user_id' => $this->alice->id, 'at' => '2026-12-28 10:00:00.000', 'label' => 'important']);
    ($this->as)($this->mallory);
    expect($this->postJson("/rec/signets/{$id}/supprimer")->status())->toBeIn($this->ok)->and(DB::table('bookmarks')->where('id', $id)->exists())->toBeTrue();
    expect($this->postJson("/rec/{$this->c1->id}/signets", ['at' => '2026-12-28T10:00:00Z', 'label' => 'x'])->status())->toBeIn($this->ok);
});

it('dispositions du direct : celles d\'autrui sont intouchables', function () {
    $id = DB::table('layouts')->insertGetId(['user_id' => $this->alice->id, 'name' => 'maison', 'size' => 4, 'cells' => json_encode([$this->c1->id]), 'created_at' => now(), 'updated_at' => now()]);
    ($this->as)($this->mallory);
    $this->postJson("/live/layouts/{$id}/supprimer");
    expect(DB::table('layouts')->where('id', $id)->exists())->toBeTrue();
    $r = $this->getJson('/live/layouts')->assertOk()->json();
    expect(json_encode($r))->not->toContain('maison');
    $this->postJson('/live/layouts', ['name' => 'a', 'size' => 4, 'cells' => [$this->c1->id, $this->c2->id]])->assertOk();                  // une caméra sans droit est retirée de la disposition
    expect(json_decode(DB::table('layouts')->where('user_id', $this->mallory->id)->value('cells'), true))->toBe([$this->c2->id]);
});

it('appareils : on ne retire pas l\'appareil de connexion ni l\'abonnement push d\'un autre', function () {
    $dev = DB::table('user_devices')->insertGetId(['user_id' => $this->alice->id, 'selector' => str_repeat('a', 24), 'validator_hash' => str_repeat('b', 64), 'label' => 'téléphone', 'last_used_at' => now()]);
    $push = DB::table('push_subscriptions')->insertGetId(['user_id' => $this->alice->id, 'endpoint_hash' => str_repeat('c', 64), 'endpoint' => 'https://push.example/x', 'p256dh' => 'x', 'auth' => 'x', 'label' => 'téléphone']);
    ($this->as)($this->mallory);
    $this->postJson("/compte/appareils/{$dev}/retirer");
    $this->postJson("/push/appareils/{$push}/retirer");
    expect(DB::table('user_devices')->where('id', $dev)->value('revoked_at'))->toBeNull()->and(DB::table('push_subscriptions')->where('id', $push)->exists())->toBeTrue();
});

it('PTZ, positions et patrouilles : seulement sur les caméras où l\'on a le droit', function () {
    $preset = DB::table('ptz_presets')->insertGetId(['camera_id' => $this->c1->id, 'name' => 'porte', 'token' => '1', 'created_at' => now(), 'updated_at' => now()]);
    ($this->as)($this->mallory);
    foreach ([['POST', "/ptz/presets/{$preset}/goto"], ['POST', "/ptz/presets/{$preset}/repos"], ['POST', "/ptz/presets/{$preset}/supprimer"], ['GET', "/ptz/presets/{$preset}/thumb"], ['POST', "/ptz/{$this->c1->id}/move"], ['POST', "/ptz/{$this->c1->id}/stop"],
        ['GET', "/ptz/{$this->c1->id}/info"], ['POST', "/ptz/{$this->c1->id}/presets"], ['GET', "/ptz/{$this->c1->id}/patrols"], ['POST', "/ptz/{$this->c1->id}/patrols"], ['POST', "/ptz/{$this->c1->id}/reglages"],
        ['POST', "/light/{$this->c1->id}/lumiere"], ['POST', "/light/{$this->c1->id}/sirene"], ['GET', "/light/{$this->c1->id}/info"]] as [$m, $u]) {
        $r = $this->json($m, $u, ['vx' => 1, 'vy' => 0, 'name' => 'x', 'on' => true]);
        expect($r->status())->toBeIn($this->ok, "$m $u → ".$r->status());
    }
    expect(DB::table('ptz_presets')->where('id', $preset)->exists())->toBeTrue();
});

it('relecture, images et clips : seulement sur les caméras visibles', function () {
    $seg = DB::table('segments')->insertGetId(['camera_id' => $this->c1->id, 'start_at' => '2026-12-28 10:00:00.000', 'end_at' => '2026-12-28 10:01:00.000', 'path' => 'rec/cam1/20261228T100000Z.mp4', 'size' => 1]);
    $ev = DB::table('events')->insertGetId(['camera_id' => $this->c1->id, 'started_at' => '2026-12-28 10:00:00.000', 'type' => 'person', 'source' => 'motion', 'image_path' => 'ev/cam1/20261228T100000Z_1.jpg', 'thumb_path' => 'ev/cam1/20261228T100000Z_1_t.jpg', 'clip_path' => 'ev/cam1/20261228T100000Z_1.mp4']);
    ($this->as)($this->mallory);
    foreach ([['GET', "/rec/seg/{$seg}"], ['GET', "/evenements/{$ev}"], ['GET', "/evenements/{$ev}/image"], ['GET', "/evenements/{$ev}/vignette"], ['GET', "/evenements/{$ev}/clip"], ['POST', "/evenements/{$ev}/verrou"],
        ['GET', "/rec/{$this->c1->id}/range?from=2026-12-28T09:00:00Z&to=2026-12-28T11:00:00Z"], ['GET', "/rec/{$this->c1->id}/days"], ['GET', "/rec/{$this->c1->id}/frame"], ['GET', "/rec/{$this->c1->id}/instantane"],
        ['POST', "/rec/{$this->c1->id}/exports"], ['POST', "/rec/{$this->c1->id}/verrou"]] as [$m, $u]) {
        $r = $this->json($m, $u, ['locked' => true, 'from' => '2026-12-28T10:00:00Z', 'to' => '2026-12-28T10:01:00Z']);
        expect($r->status())->toBeIn($this->ok, "$m $u → ".$r->status());
    }
    $list = $this->getJson('/evenements/liste')->assertOk()->json('events');
    expect($list)->toBe([]);                                                                                      // la liste ne montre que les caméras visibles
    expect((bool) DB::table('events')->where('id', $ev)->value('locked'))->toBeFalse();
});

it('la liste des événements, les statistiques et la vue d\'ensemble ne révèlent pas les caméras non autorisées', function () {
    DB::table('events')->insert(['camera_id' => $this->c1->id, 'started_at' => now('UTC')->format('Y-m-d H:i:s.v'), 'type' => 'person', 'source' => 'motion']);
    ($this->as)($this->mallory);
    foreach (['/evenements/liste', '/statistiques/donnees', '/vue/donnees', '/live/layouts'] as $u) {
        $raw = $this->getJson($u)->getContent();
        expect($raw)->not->toContain('Entrée', "fuite sur $u");
    }
});
