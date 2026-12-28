<?php

use App\Jobs\SendPush;
use App\Models\Camera;
use App\Models\User;
use App\Support\Faces;
use App\Support\Push\Notifier;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrfaces'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Cache::flush();
    Queue::fake();
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $mk = fn ($l, $role, $src = 'local') => User::create(['login' => $l, 'name' => $l, 'source' => $src, 'role' => $role, 'password' => 'un-mot-de-passe-long', 'groups_checked_at' => now()]);
    $this->super = $mk('secours', 'admin'); $this->ladmin = $mk('ladmin', 'admin', 'ldap'); $this->user = $mk('usr', 'user'); $this->viewer = $mk('vue', 'viewer');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam->setCredentials('cam', 'p@ss');
    foreach ([$this->user, $this->viewer] as $u) {
        DB::table('camera_user')->insert(['camera_id' => $this->cam->id, 'user_id' => $u->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    }
    $this->person = function (?string $name = null, array $o = []) {
        $id = DB::table('persons')->insertGetId($o + ['name' => $name, 'first_seen_at' => '2026-12-28 10:00:00.000', 'last_seen_at' => '2026-12-28 10:00:00.000', 'centroid' => str_repeat("\0", 512), 'created_at' => now(), 'updated_at' => now()]);
        $sid = DB::table('face_samples')->insertGetId(['person_id' => $id, 'camera_id' => $this->cam->id, 'embedding' => str_repeat("\0", 512), 'quality' => 0.8, 'path' => 'faces/p'.$id.'/1.jpg', 'created_at' => now()]);
        DB::table('face_samples')->where('id', $sid)->update(['path' => "faces/p{$id}/{$sid}.jpg"]);

        return [$id, $sid];
    };
    $this->event = fn (string $at, ?string $status = 'done') => DB::table('events')->insertGetId(['camera_id' => $this->cam->id, 'started_at' => $at, 'type' => 'person', 'source' => 'motion', 'faces_status' => $status]);
    $this->sight = fn (int $pid, int $eid, string $at) => DB::table('face_sightings')->insert(['person_id' => $pid, 'event_id' => $eid, 'camera_id' => $this->cam->id, 'seen_at' => $at, 'score' => 0.6]);
    $this->enableFaces = function () {
        Settings::set('faces_enabled', '1');
        DB::table('cameras')->where('id', $this->cam->id)->update(['faces' => json_encode(['enabled' => true, 'ack_at' => '2026-12-28T10:00:00Z', 'ack_by' => 'secours'])]);
    };
    $this->engineOk = fn () => $this->core->replies['GET /faces/status'] = [200, ['engine' => true, 'enabled' => true]];
});

it('droits : administrateurs pour consulter et nommer, super-administrateur pour les réglages ; personne d\'autre', function () {
    [$pid, $sid] = ($this->person)('Marie');
    foreach ([$this->user, $this->viewer] as $u) {
        ($this->as)($u);
        $this->get('/personnes')->assertForbidden();
        $this->getJson('/personnes/liste')->assertForbidden();
        $this->get("/personnes/{$pid}/vignette/{$sid}")->assertForbidden();
        $this->putJson("/personnes/{$pid}", ['name' => 'X'])->assertForbidden();
        $this->deleteJson("/personnes/{$pid}")->assertForbidden();
    }
    ($this->as)($this->ladmin);                                                                              // administrateur LDAP : consulte et nomme…
    $this->get('/personnes')->assertOk()->assertSee('Données biométriques')->assertDontSee('Tout effacer');   // … mais ne voit pas les réglages
    $this->getJson('/personnes/liste')->assertOk();
    foreach (['reglages' => ['enabled' => true, 'unnamed_days' => 7], "cameras/{$this->cam->id}" => ['enabled' => true, 'acknowledge' => true], 'tout-effacer' => ['confirm' => 'EFFACER']] as $u => $b) {
        $this->postJson("/personnes/{$u}", $b)->assertForbidden();
    }
    expect(Settings::get('faces_enabled', '0'))->toBe('0')->and(collect($this->core->calls)->pluck(1)->all())->not->toContain('/faces/delete-all');
    ($this->as)($this->super);
    $this->get('/personnes')->assertOk()->assertSee('Tout effacer')->assertSee('Entr\\u00e9e', false);        // les noms de caméras sont transmis en JSON (accents échappés)
});

it('réglages : moteur absent = refus ; activation par caméra avec avertissement ; connexion récente exigée', function () {
    ($this->as)($this->super);
    $this->core->replies['GET /faces/status'] = [200, ['engine' => false]];
    $this->postJson('/personnes/reglages', ['enabled' => true, 'unnamed_days' => 7])->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'install.sh'));
    expect(Settings::get('faces_enabled', '0'))->toBe('0');
    ($this->engineOk)();
    $this->postJson('/personnes/reglages', ['enabled' => true, 'unnamed_days' => 7])->assertOk();
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    expect($sync[2]['faces'])->toBe(['enabled' => true, 'unnamed_days' => 7])->and($sync[2]['cameras'][0]['faces'])->toBe(['enabled' => false]);              // activée globalement, mais PAS sur la caméra
    $this->postJson("/personnes/cameras/{$this->cam->id}", ['enabled' => true])->assertStatus(422);                                                          // avertissement non accepté
    $this->postJson("/personnes/cameras/{$this->cam->id}", ['enabled' => true, 'acknowledge' => true])->assertOk();
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    expect($sync[2]['cameras'][0]['faces'])->toBe(['enabled' => true])->and(Faces::camera($this->cam->fresh()->faces)['ack_by'])->toBe('secours');
    foreach ([0, 31, 'x'] as $bad) {
        $this->postJson('/personnes/reglages', ['enabled' => true, 'unnamed_days' => $bad])->assertStatus(422);
    }
    $this->postJson('/personnes/reglages', ['enabled' => false, 'unnamed_days' => 7])->assertOk();
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    expect($sync[2]['faces']['enabled'])->toBeFalse()->and($sync[2]['cameras'][0]['faces'])->toBe(['enabled' => false]);                                      // coupée globalement : plus aucune caméra
    expect(DB::table('audit_log')->whereIn('action', ['faces_enabled', 'faces_disabled', 'faces_camera_on'])->count())->toBe(3);
    test()->actingAs($this->super)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->subHour()->timestamp]);
    $this->postJson('/personnes/reglages', ['enabled' => true, 'unnamed_days' => 7])->assertForbidden();
});

it('désactivation avec effacement demandé : tout est effacé par nvr-core', function () {
    ($this->as)($this->super);
    ($this->engineOk)();
    $this->postJson('/personnes/reglages', ['enabled' => false, 'unnamed_days' => 7, 'erase' => true])->assertOk();
    expect(collect($this->core->calls)->pluck(1)->all())->toContain('/faces/delete-all');
    $this->core->calls = [];
    $this->postJson('/personnes/reglages', ['enabled' => false, 'unnamed_days' => 7])->assertOk();
    expect(collect($this->core->calls)->pluck(1)->all())->not->toContain('/faces/delete-all');
});

it('noms : validation, doublons refusés, retrait du nom, journal d\'audit', function () {
    ($this->as)($this->ladmin);
    [$a] = ($this->person)(); [$b] = ($this->person)('Julie');
    $this->putJson("/personnes/{$a}", ['name' => '  Marie  '])->assertOk();
    expect(DB::table('persons')->where('id', $a)->value('name'))->toBe('Marie')->and(DB::table('persons')->where('id', $a)->value('named_by'))->toBe($this->ladmin->id);
    $this->putJson("/personnes/{$b}", ['name' => 'marie'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'existe déjà'));
    foreach (['<script>', "a\x01b", str_repeat('é', 61)] as $bad) {
        $this->putJson("/personnes/{$b}", ['name' => $bad])->assertStatus(422);
    }
    $this->putJson('/personnes/9999', ['name' => 'X'])->assertNotFound();
    $this->putJson("/personnes/{$a}", ['name' => ''])->assertOk();
    expect(DB::table('persons')->where('id', $a)->value('name'))->toBeNull()->and(DB::table('persons')->where('id', $a)->value('named_at'))->toBeNull();
    expect(DB::table('audit_log')->whereIn('action', ['person_named', 'person_unnamed'])->count())->toBe(2);
});

it('liste : passages du jour et au total, miniatures, caméras ; aucune empreinte dans la réponse', function () {
    ($this->as)($this->super);
    ($this->engineOk)();
    [$a] = ($this->person)('Marie'); [$b] = ($this->person)();
    $today = now('UTC')->format('Y-m-d H:i:s.v');
    foreach ([[$a, $today], [$a, $today], [$a, '2026-01-01 10:00:00.000'], [$b, $today]] as $i => [$pid, $at]) {
        ($this->sight)($pid, ($this->event)($at), $at);
    }
    $r = $this->getJson('/personnes/liste')->assertOk();
    $p = collect($r->json('persons'))->keyBy('id');
    expect($p[$a]['today'])->toBe(2)->and($p[$a]['total'])->toBe(3)->and($p[$a]['cameras'])->toBe(['Entrée'])->and($p[$a]['samples'])->toHaveCount(1)->and($p[$b]['name'])->toBeNull()->and($p[$b]['today'])->toBe(1);
    $raw = $r->getContent();
    expect($raw)->not->toContain('centroid')->not->toContain('embedding')->not->toContain('faces/p');
    expect(collect($this->getJson('/personnes/liste?filter=named')->json('persons'))->pluck('id')->all())->toBe([$a])->and(collect($this->getJson('/personnes/liste?filter=unnamed')->json('persons'))->pluck('id')->all())->toBe([$b]);
    $this->getJson('/personnes/liste?filter=nimporte')->assertStatus(422);
});

it('vignette : contrôle des droits côté serveur, chemin jamais fourni par la requête', function () {
    ($this->as)($this->super);
    [$a, $sa] = ($this->person)('Marie'); [$b, $sb] = ($this->person)();
    $r = $this->get("/personnes/{$a}/vignette/{$sa}")->assertOk();
    expect($r->headers->get('X-Accel-Redirect'))->toBe("/_f/p{$a}/{$sa}.jpg")->and($r->headers->get('Cache-Control'))->toContain('no-store');
    $this->get("/personnes/{$a}/vignette/{$sb}")->assertNotFound();                                       // image d'une autre personne
    $this->get('/personnes/'.$a.'/vignette/99999')->assertNotFound();
    DB::table('face_samples')->where('id', $sa)->update(['path' => 'faces/../../etc/passwd']);
    $this->get("/personnes/{$a}/vignette/{$sa}")->assertNotFound();                                       // chemin corrompu en base : refusé
});

it('fusion, séparation, suppression : relayées à nvr-core, la personne nommée est toujours conservée', function () {
    ($this->as)($this->ladmin);
    [$named] = ($this->person)('Marie'); [$anon] = ($this->person)(); [$named2] = ($this->person)('Julie'); [, $sample] = ($this->person)();
    $this->core->replies['POST /faces/merge'] = [200, ['ok' => true]];
    $this->postJson("/personnes/{$named}/fusionner", ['into' => $anon])->assertOk()->assertJsonPath('into', $named);
    expect(end($this->core->calls))->toBe(['POST', '/faces/merge', ['from' => $anon, 'into' => $named]]);                       // sens corrigé : l'anonyme rejoint la nommée
    $this->postJson("/personnes/{$anon}/fusionner", ['into' => $named])->assertOk();
    expect(end($this->core->calls)[2])->toBe(['from' => $anon, 'into' => $named]);
    $this->postJson("/personnes/{$named}/fusionner", ['into' => $named2])->assertStatus(422);                                      // deux nommées : refus
    $this->postJson("/personnes/{$named}/fusionner", ['into' => $named])->assertStatus(422);
    $this->postJson("/personnes/{$named}/fusionner", ['into' => 9999])->assertNotFound();
    $this->core->replies['POST /faces/split'] = [200, ['ok' => true, 'person_id' => 77]];
    $this->postJson("/personnes/echantillons/{$sample}/separer")->assertOk()->assertJsonPath('person_id', 77);
    $this->postJson('/personnes/echantillons/9999/separer')->assertNotFound();
    $this->core->replies['POST /faces/delete'] = [200, ['ok' => true]];
    $this->deleteJson("/personnes/{$named}")->assertOk();
    expect(end($this->core->calls))->toBe(['POST', '/faces/delete', ['person_id' => $named]]);
    $this->core->down = true;
    $this->deleteJson("/personnes/{$named2}")->assertStatus(503);
    expect(DB::table('audit_log')->whereIn('action', ['person_merged', 'person_split', 'person_deleted'])->count())->toBe(4);
});

it('tout effacer : confirmation à saisir, super-administrateur', function () {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    ($this->as)($this->super);
    $this->core->replies['POST /faces/delete-all'] = [200, ['ok' => true, 'deleted' => 5]];
    foreach (['', 'effacer', 'OUI'] as $bad) {
        $this->postJson('/personnes/tout-effacer', ['confirm' => $bad])->assertStatus(422);
    }
    expect(collect($this->core->calls)->pluck(1)->all())->not->toContain('/faces/delete-all');
    $this->postJson('/personnes/tout-effacer', ['confirm' => 'EFFACER'])->assertOk()->assertJsonPath('deleted', 5);
});

it('notification : nom et numéro de passage du jour ; visage inconnu signalé ; les noms peuvent être masqués', function () {
    ($this->enableFaces)();
    foreach ([$this->user] as $u) {
        DB::table('push_subscriptions')->insert(['user_id' => $u->id, 'endpoint_hash' => hash('sha256', 'a'), 'endpoint' => 'https://push.example/a', 'p256dh' => str_repeat('a', 87), 'auth' => 'x', 'label' => 'Chrome']);
    }
    [$marie] = ($this->person)('Marie'); [$inconnu] = ($this->person)();
    CarbonImmutable::setTestNow('2026-12-28 21:30:30');                                       // 22 h 30 à Paris
    $earlier = ($this->event)('2026-12-28 07:00:00'); ($this->sight)($marie, $earlier, '2026-12-28 07:00:01.000');                       // 8 h à Paris : 1er passage
    $second = ($this->event)('2026-12-28 12:00:00'); ($this->sight)($marie, $second, '2026-12-28 12:00:01.000');
    $e = ($this->event)('2026-12-28 21:30:00'); ($this->sight)($marie, $e, '2026-12-28 21:30:02.000'); ($this->sight)($inconnu, $e, '2026-12-28 21:30:02.000');
    $old = ($this->event)('2026-12-26 10:00:00'); ($this->sight)($marie, $old, '2026-12-26 10:00:01.000');                                 // avant-hier : compte au total, pas aujourd'hui
    $event = DB::table('events')->find($e);
    expect(Faces::forEvent($event))->toBe(['named' => [['id' => $marie, 'name' => 'Marie', 'today' => 3, 'total' => 4]], 'unknown' => 1]);
    expect((new Notifier)->handle($event))->toBe(1);
    $p = Queue::pushed(SendPush::class)->first()->payload;
    expect($p['body'])->toContain("Marie — 3e passage aujourd'hui")->toContain('1 visage inconnu')->toContain('Personne détectée · 22:30');
    Queue::fake();
    DB::table('notification_prefs')->updateOrInsert(['user_id' => $this->user->id], ['hide_names' => true]);
    Cache::flush(); DB::table('notification_state')->truncate();
    (new Notifier)->handle($event);
    $p = Queue::pushed(SendPush::class)->first()->payload;
    expect($p['body'])->toContain('Une personne connue — 3e passage aujourd\'hui')->not->toContain('Marie');
    CarbonImmutable::setTestNow();
});

it('notification : aucune ligne « visages » quand rien n\'est reconnu, ou quand l\'analyse est ignorée', function () {
    ($this->enableFaces)();
    DB::table('push_subscriptions')->insert(['user_id' => $this->user->id, 'endpoint_hash' => hash('sha256', 'a'), 'endpoint' => 'https://push.example/a', 'p256dh' => str_repeat('a', 87), 'auth' => 'x', 'label' => 'Chrome']);
    CarbonImmutable::setTestNow('2026-12-28 21:30:30');
    foreach (['none', 'skipped', null, 'pending'] as $st) {
        DB::table('notification_state')->truncate(); Queue::fake();
        $e = DB::table('events')->find(($this->event)('2026-12-28 21:30:00', $st));
        (new Notifier)->handle($e);
        expect(Queue::pushed(SendPush::class)->first()->payload['body'])->toBe('Personne détectée · 22:30');                    // l'alerte part TOUJOURS, sans nom
    }
    CarbonImmutable::setTestNow();
});

it('la notification attend les noms, brièvement, puis part quand même', function () {
    ($this->enableFaces)();
    DB::table('push_subscriptions')->insert(['user_id' => $this->user->id, 'endpoint_hash' => hash('sha256', 'a'), 'endpoint' => 'https://push.example/a', 'p256dh' => str_repeat('a', 87), 'auth' => 'x', 'label' => 'Chrome']);
    Settings::set('notifier_last_event_id', '0');
    $n = new Notifier;
    CarbonImmutable::setTestNow('2026-12-28 21:30:03');
    $e = ($this->event)('2026-12-28 21:30:00', 'pending');
    expect($n->pump())->toBe(0);                                                                                       // 3 s : on attend la reconnaissance
    expect(Queue::pushed(SendPush::class))->toHaveCount(0);
    CarbonImmutable::setTestNow('2026-12-28 21:30:12');                                                                // 12 s > 9 s : l'alerte part, sans nom
    expect($n->pump())->toBe(1);
    CarbonImmutable::setTestNow();
});

it('événements : personnes nommées indiquées, jamais d\'empreinte ni de chemin ; visible des seuls utilisateurs de la caméra', function () {
    [$marie] = ($this->person)('Marie'); [$x] = ($this->person)();
    $e = ($this->event)('2026-12-28 10:00:00');
    ($this->sight)($marie, $e, '2026-12-28 10:00:01.000'); ($this->sight)($x, $e, '2026-12-28 10:00:01.000');
    ($this->as)($this->user);
    $j = $this->getJson('/evenements/liste')->assertOk()->json('events.0');
    expect($j['people'])->toBe(['Marie'])->and($j['unknown_faces'])->toBe(1)->and(json_encode($j))->not->toContain('centroid')->not->toContain('embedding');
    expect($this->getJson("/evenements/{$e}")->json('people'))->toBe(['Marie']);
});

it('préférence « masquer les noms » enregistrée par utilisateur', function () {
    ($this->as)($this->user);
    $this->postJson('/notifications/reglages', ['enabled' => true, 'with_image' => false, 'hide_names' => true, 'rules' => []])->assertOk();
    expect((bool) DB::table('notification_prefs')->where('user_id', $this->user->id)->value('hide_names'))->toBeTrue();
    expect(\App\Support\Push\Prefs::for($this->user)['hide_names'])->toBeTrue();
    $this->postJson('/notifications/reglages', ['enabled' => true, 'with_image' => false, 'rules' => []])->assertOk();
    expect(\App\Support\Push\Prefs::for($this->user)['hide_names'])->toBeFalse();
});
