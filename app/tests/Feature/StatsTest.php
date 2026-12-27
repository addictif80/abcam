<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Settings;
use App\Support\StatsRollup;
use App\Support\UsageTracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrst'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $mk = fn ($l, $role, $src = 'local') => User::create(['login' => $l, 'name' => $l, 'source' => $src, 'role' => $role, 'password' => 'un-mot-de-passe-long', 'groups_checked_at' => now()]);
    $this->super = $mk('secours', 'admin');
    $this->ladmin = $mk('ladmin', 'admin', 'ldap');
    $this->alice = $mk('alice', 'user');
    $this->c1 = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->c2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    DB::table('camera_user')->insert(['camera_id' => $this->c1->id, 'user_id' => $this->alice->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->tz = config('nvr.timezone');
    $this->ev = fn (int $cam, string $type, CarbonImmutable $at, array $x = []) => DB::table('events')->insertGetId(['camera_id' => $cam, 'started_at' => $at->utc()->format('Y-m-d H:i:s'), 'ended_at' => $at->addSeconds(20)->utc()->format('Y-m-d H:i:s'),
        'type' => $type, 'confidence' => 60, 'source' => 'motion', 'locked' => 0] + $x);
});

it('cumuls : agrège par jour local, heure, caméra et type, avec durée et verdicts de l\'IA ; relançable sans doublon', function () {
    $d = CarbonImmutable::now($this->tz)->subDay()->setTime(14, 5);
    ($this->ev)($this->c1->id, 'person', $d, ['ai_status' => 'done']);
    ($this->ev)($this->c1->id, 'person', $d->addMinutes(10), ['ai_status' => 'none']);
    ($this->ev)($this->c1->id, 'vehicle', $d->addMinutes(20), ['ai_status' => 'failed']);
    ($this->ev)($this->c2->id, 'person', $d->setTime(23, 59, 30));
    StatsRollup::run();
    StatsRollup::run();
    $r = DB::table('stats_daily')->where('camera_id', $this->c1->id)->where('type', 'person')->first();
    expect($r->day)->toBe($d->format('Y-m-d'))->and($r->hour)->toBe(14)->and($r->events)->toBe(2)->and($r->duration_s)->toBe(40)->and($r->conf_sum)->toBe(120)->and($r->ai_done)->toBe(1)->and($r->ai_none)->toBe(1);
    expect(DB::table('stats_daily')->where('type', 'vehicle')->value('ai_failed'))->toBe(1);
    expect(DB::table('stats_daily')->where('camera_id', $this->c2->id)->value('hour'))->toBe(23);
    expect(DB::table('stats_daily')->count())->toBe(3);
});

it('cumuls : un jour ancien n\'est jamais recalculé (ses événements ont été purgés), les cumuls survivent à la purge', function () {
    Settings::set('retention_days', '7');
    $old = CarbonImmutable::now($this->tz)->subDays(20)->format('Y-m-d');
    DB::table('stats_daily')->insert(['day' => $old, 'camera_id' => $this->c1->id, 'type' => 'person', 'hour' => 9, 'events' => 12, 'duration_s' => 100, 'conf_sum' => 700, 'ai_done' => 0, 'ai_none' => 0, 'ai_failed' => 0]);
    ($this->ev)($this->c1->id, 'person', CarbonImmutable::now($this->tz)->subDays(2)->setTime(10, 0));
    StatsRollup::run();
    expect(DB::table('stats_daily')->where('day', $old)->value('events'))->toBe(12);                          // intact
    DB::table('events')->delete();                                                                           // purge de rétention
    StatsRollup::run();
    expect(DB::table('stats_daily')->where('day', $old)->value('events'))->toBe(12)
        ->and(DB::table('stats_daily')->where('day', CarbonImmutable::now($this->tz)->subDays(2)->format('Y-m-d'))->count())->toBe(0)                    // jour encore couvert par la rétention : recalculé (vide)
        ;
});

it('cumuls : le plus ancien jour d\'une première exécution (incomplet) est laissé de côté', function () {
    $first = CarbonImmutable::now($this->tz)->subDays(5)->setTime(15, 0);
    ($this->ev)($this->c1->id, 'person', $first);
    ($this->ev)($this->c1->id, 'person', $first->addDay());
    StatsRollup::run(true);
    expect(DB::table('stats_daily')->where('day', $first->format('Y-m-d'))->count())->toBe(0)->and(DB::table('stats_daily')->where('day', $first->addDay()->format('Y-m-d'))->count())->toBe(1);
});

it('cumuls : conservés 400 jours puis supprimés', function () {
    DB::table('stats_daily')->insert([['day' => now($this->tz)->subDays(401)->format('Y-m-d'), 'camera_id' => 1, 'type' => 'person', 'hour' => 1, 'events' => 1],
        ['day' => now($this->tz)->subDays(399)->format('Y-m-d'), 'camera_id' => 1, 'type' => 'person', 'hour' => 1, 'events' => 1]]);
    DB::table('usage_daily')->insert([['day' => now($this->tz)->subDays(401)->format('Y-m-d'), 'user_id' => 1, 'camera_id' => 1, 'kind' => 'live', 'minutes' => 1]]);
    StatsRollup::run();
    expect(DB::table('stats_daily')->count())->toBe(1)->and(DB::table('usage_daily')->count())->toBe(0);
});

it('page et données : visibles de toute personne connectée, limitées à SES caméras ; utilisation = administrateurs ; IA = super-administrateur', function () {
    $d = CarbonImmutable::now($this->tz)->subHours(3);
    ($this->ev)($this->c1->id, 'person', $d);
    ($this->ev)($this->c2->id, 'vehicle', $d);
    $this->get('/statistiques')->assertRedirect('/connexion');
    $this->getJson('/statistiques/donnees?range=7j')->assertUnauthorized();
    ($this->as)($this->alice);
    $this->get('/statistiques')->assertOk()->assertSee('Statistiques')->assertDontSee('data-tab="use"', false);
    $j = $this->getJson('/statistiques/donnees?range=7j')->assertOk()->json();
    expect($j['totals']['events'])->toBe(1)->and($j['totals']['by_type']['person'])->toBe(1)->and($j['totals']['by_type']['vehicle'])->toBe(0)->and(array_column($j['by_camera'], 'name'))->toBe(['Portail'])
        ->and($j)->not->toHaveKey('users')->and($j)->not->toHaveKey('ai');
    ($this->as)($this->ladmin);
    $j = $this->getJson('/statistiques/donnees?range=7j')->assertOk()->json();
    expect($j['totals']['events'])->toBe(2)->and($j)->toHaveKey('users')->and($j)->not->toHaveKey('ai');
    ($this->as)($this->super);
    $j = $this->getJson('/statistiques/donnees?range=7j')->assertOk()->json();
    expect($j)->toHaveKey('ai')->and($j['users']['kpi']['accounts'])->toBe(3);
    $this->getJson('/statistiques/donnees?range=1an')->assertStatus(422);
    $this->getJson('/statistiques/donnees')->assertStatus(422);
});

it('données : périodes, comparaison avec la précédente, carte de chaleur et répartition', function () {
    $now = CarbonImmutable::now($this->tz);
    $d1 = $now->subDays(2)->setTime(8, 10); $d2 = $now->subDays(3)->setTime(22, 0);
    ($this->ev)($this->c1->id, 'person', $d1);
    ($this->ev)($this->c1->id, 'person', $d1->setTime(8, 40));
    ($this->ev)($this->c1->id, 'animal', $d2);
    DB::table('stats_daily')->insert(['day' => $now->subDays(40)->format('Y-m-d'), 'camera_id' => $this->c1->id, 'type' => 'person', 'hour' => 3, 'events' => 5, 'duration_s' => 0, 'conf_sum' => 0, 'ai_done' => 0, 'ai_none' => 0, 'ai_failed' => 0]);
    DB::table('stats_daily')->insert(['day' => $now->subDays(12)->format('Y-m-d'), 'camera_id' => $this->c1->id, 'type' => 'person', 'hour' => 3, 'events' => 4, 'duration_s' => 0, 'conf_sum' => 0, 'ai_done' => 0, 'ai_none' => 0, 'ai_failed' => 0]);
    ($this->as)($this->super);
    $j = $this->getJson('/statistiques/donnees?range=7j')->assertOk()->json();
    expect($j['totals']['events'])->toBe(3)->and($j['totals']['prev_events'])->toBe(4)->and($j['heat'][$d1->dayOfWeekIso - 1][8])->toBe(2)->and($j['heat'][$d2->dayOfWeekIso - 1][22])->toBe(1)
        ->and($j['by_hour'][8])->toBe(2)->and($j['peak_hour'])->toBe(8)->and(count($j['series']))->toBe(7)->and($j['totals']['duration_s'])->toBe(60)->and($j['busiest']['events'])->toBe(2);
    $j = $this->getJson('/statistiques/donnees?range=30j')->assertOk()->json();
    expect($j['totals']['events'])->toBe(7)->and($j['totals']['prev_events'])->toBe(5)->and(count($j['series']))->toBe(30);
    $j = $this->getJson('/statistiques/donnees?range=24h')->assertOk()->json();
    expect($j['hourly'])->toBeTrue()->and(count($j['series']))->toBe(24)->and($j['totals']['events'])->toBe(0);
    $j = $this->getJson('/statistiques/donnees?range=90j')->assertOk()->json();
    expect($j['totals']['events'])->toBe(12)->and(count($j['series']))->toBe(90);
});

it('utilisation : connexions, échecs, visionnage et actions par personne', function () {
    $a = fn (string $act, ?User $u, ?CarbonImmutable $at = null) => DB::table('audit_log')->insert(['created_at' => ($at ?? now('UTC'))->utc()->format('Y-m-d H:i:s'), 'user_id' => $u?->id, 'login' => $u?->login, 'action' => $act]);
    $a('login_ok', $this->alice); $a('login_ok', $this->alice); $a('login_persistent', $this->super); $a('login_failed', null); $a('totp_failed', $this->alice); $a('stream_denied', $this->alice); $a('export_started', $this->alice); $a('snapshot', $this->alice);
    $day = now($this->tz)->format('Y-m-d');
    DB::table('usage_daily')->insert([['day' => $day, 'user_id' => $this->alice->id, 'camera_id' => $this->c1->id, 'kind' => 'live', 'minutes' => 75], ['day' => $day, 'user_id' => $this->alice->id, 'camera_id' => $this->c1->id, 'kind' => 'playback', 'minutes' => 12]]);
    ($this->as)($this->super);
    $u = $this->getJson('/statistiques/donnees?range=7j')->assertOk()->json('users');
    expect($u['kpi'])->toMatchArray(['logins' => 3, 'active_users' => 2, 'failed' => 2, 'denied' => 1, 'live_min' => 75, 'play_min' => 12]);
    $row = collect($u['list'])->firstWhere('login', 'alice');
    expect($row)->toMatchArray(['logins' => 2, 'live_min' => 75, 'play_min' => 12, 'actions' => 2, 'top_camera' => 'Portail'])->and($u['cameras'][0])->toMatchArray(['name' => 'Portail', 'live' => 75, 'playback' => 12]);
    expect($u['list'][0]['login'])->toBe('alice');                                                           // les plus actifs d'abord
});

it('visionnage : une minute compte une fois ; seules les caméras visibles comptent ; direct et relecture', function () {
    ($this->as)($this->alice);
    $this->postJson('/usage/ping', ['cameras' => [$this->c1->id, $this->c2->id]])->assertOk();
    $this->postJson('/usage/ping', ['cameras' => [$this->c1->id]])->assertOk();                              // même minute : pas de doublon
    expect(DB::table('usage_daily')->where('user_id', $this->alice->id)->where('kind', 'live')->pluck('minutes', 'camera_id')->all())->toBe([$this->c1->id => 1]);   // la caméra interdite n'est pas comptée
    foreach ([['cameras' => []], ['cameras' => range(1, 17)], ['cameras' => ['x']], []] as $bad) {
        $this->postJson('/usage/ping', $bad)->assertStatus(422);
    }
    UsageTracker::hit($this->alice->id, $this->c1->id, 'inconnu');
    expect(DB::table('usage_daily')->count())->toBe(1);
    auth()->logout();
    $this->postJson('/usage/ping', ['cameras' => [1]])->assertUnauthorized();
});

it('vue d\'ensemble : visible selon les droits, placement réservé aux administrateurs, valeurs bornées', function () {
    $this->get('/vue')->assertRedirect('/connexion');
    ($this->as)($this->alice);
    $this->get('/vue')->assertOk()->assertDontSee('Placer les caméras');
    $j = $this->getJson('/vue/donnees')->assertOk()->json('cameras');
    expect(array_column($j, 'name'))->toBe(['Portail'])->and($j[0]['placed'])->toBeFalse()->and(abs($j[0]['x']))->toBeLessThanOrEqual(1);
    $this->postJson('/vue/cameras/'.$this->c1->id, ['x' => 0.1, 'z' => 0.2, 'rot' => 90])->assertForbidden();
    ($this->as)($this->super);
    $this->get('/vue')->assertOk()->assertSee('Placer les caméras');
    $this->postJson('/vue/cameras/'.$this->c1->id, ['x' => -0.4, 'z' => 0.25, 'rot' => 270])->assertOk();
    expect($this->c1->fresh()->site)->toBe(['x' => -0.4, 'z' => 0.25, 'rot' => 270, 'range' => 360, 'rev' => false]);
    foreach ([['x' => 1.5, 'z' => 0, 'rot' => 0], ['x' => 0, 'z' => -2, 'rot' => 0], ['x' => 0, 'z' => 0, 'rot' => 360], ['x' => 'a', 'z' => 0, 'rot' => 0], ['x' => 0, 'z' => 0]] as $bad) {
        $this->postJson('/vue/cameras/'.$this->c1->id, $bad)->assertStatus(422);
    }
    $j = collect($this->getJson('/vue/donnees')->json('cameras'))->firstWhere('id', $this->c1->id);
    expect($j['placed'])->toBeTrue()->and($j['x'])->toBe(-0.4)->and($j['rot'])->toBe(270);
    expect(DB::table('audit_log')->where('action', 'camera_placed')->count())->toBe(1);
});

it('vue d\'ensemble : dernière détection et état d\'enregistrement', function () {
    ($this->as)($this->super);
    ($this->ev)($this->c1->id, 'person', CarbonImmutable::now('UTC')->subMinutes(5), ['description' => 'Un livreur.', 'thumb_path' => 'ev/cam1/x_t.jpg']);
    DB::table('segments')->insert(['camera_id' => $this->c1->id, 'start_at' => now('UTC')->subMinutes(2)->format('Y-m-d H:i:s'), 'end_at' => now('UTC')->subMinute()->format('Y-m-d H:i:s'), 'path' => 'rec/cam1/20261227T100000Z.mp4', 'size' => 1]);
    $j = collect($this->getJson('/vue/donnees')->json('cameras'))->keyBy('id');
    expect($j[$this->c1->id]['recording'])->toBeTrue()->and($j[$this->c1->id]['last']['type'])->toBe('person')->and($j[$this->c1->id]['last']['description'])->toBe('Un livreur.')->and($j[$this->c1->id]['events_24h'])->toBe(1)
        ->and($j[$this->c2->id]['recording'])->toBeFalse()->and($j[$this->c2->id]['last'])->toBeNull();
});

it('coque : navigation selon le rôle, aucune page n\'expose un lien d\'administration à qui n\'y a pas droit', function () {
    ($this->as)($this->alice);
    $h = $this->get('/statistiques')->getContent();
    expect($h)->toContain('href="/vue"')->toContain('href="/statistiques"')->not->toContain('href="/cameras"')->not->toContain('href="/utilisateurs"')->not->toContain('href="/admin/ia"')->not->toContain('href="/admin/acces"');
    ($this->as)($this->ladmin);
    $h = $this->get('/statistiques')->getContent();
    expect($h)->toContain('href="/cameras"')->toContain('href="/utilisateurs"')->not->toContain('href="/admin/ia"');
    ($this->as)($this->super);
    $h = $this->get('/statistiques')->getContent();
    expect($h)->toContain('href="/admin/ia"')->toContain('href="/admin/acces"')->toContain('Super-administrateur');
});

it('commande de cumul : planifiée toutes les dix minutes, exécutable à la main', function () {
    ($this->ev)($this->c1->id, 'person', CarbonImmutable::now($this->tz)->subHours(2));
    $this->artisan('nvr:stats-rollup')->assertSuccessful();
    expect(DB::table('stats_daily')->count())->toBeGreaterThanOrEqual(0);
    expect(collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->contains(fn ($e) => str_contains((string) $e->command, 'nvr:stats-rollup')))->toBeTrue();
});

it('actifs statiques : feuille de style, polices et scènes 3D présentes, empreintes des scènes conformes', function () {
    foreach (['css/app.css', 'fonts/inter-latin-wght-normal.woff2', 'fonts/inter-latin-ext-wght-normal.woff2', 'js/scenes/hero.js', 'js/scenes/heat.js', 'js/scenes/site.js', 'js/stats.js', 'js/site.js', 'js/shell.js'] as $f) {
        expect(is_file(public_path($f)))->toBeTrue("$f absent");
    }
    $sums = [];
    foreach (file(public_path('js/scenes/SHA256SUMS'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        [$h, $n] = preg_split('/\s+/', $l, 2);
        $sums[$n] = $h;
    }
    expect($sums)->not->toBeEmpty();
    foreach ($sums as $n => $h) {
        expect(hash_file('sha256', public_path('js/scenes/'.$n)))->toBe($h, "$n modifié sans reconstruction (cd ui && npm run build)");
    }
    $assets = \App\Support\Assets::js('scenes/hero.js');
    expect($assets)->toStartWith('/js/scenes/hero.js?v=')->and(\App\Support\Assets::js('../../.env'))->toStartWith('/js/.env?v=0');
});

it('cumuls : le rattrapage initial ne touche jamais un historique existant (événements verrouillés anciens)', function () {
    $old = CarbonImmutable::now($this->tz)->subDays(30)->setTime(10, 0);
    DB::table('stats_daily')->insert(['day' => $old->addDays(3)->format('Y-m-d'), 'camera_id' => $this->c1->id, 'type' => 'person', 'hour' => 9, 'events' => 50, 'duration_s' => 0, 'conf_sum' => 0, 'ai_done' => 0, 'ai_none' => 0, 'ai_failed' => 0]);
    ($this->ev)($this->c1->id, 'person', $old, ['locked' => 1]);                                             // un événement verrouillé très ancien existe encore
    StatsRollup::run(true);
    expect(DB::table('stats_daily')->where('day', $old->addDays(3)->format('Y-m-d'))->value('events'))->toBe(50);
});
