<?php

use App\Jobs\SendPush;
use App\Models\Camera;
use App\Models\User;
use App\Support\Ai;
use App\Support\AiTuner;
use App\Support\Push\Notifier;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrtu'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Settings::set('ai_enabled', '1');
    Settings::set('ai_api_key', 'sk-test', true);
    Queue::fake();
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $this->super = User::create(['login' => 'secours', 'name' => 'secours', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $this->alice = User::create(['login' => 'alice', 'name' => 'alice', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    $this->cam = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x', 'detect' => ['enabled' => true, 'sensitivity' => 6, 'zones' => [], 'masks' => []]]);
    $this->cam->setCredentials('c', 'p');
    $this->cam2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    foreach ([$this->cam, $this->cam2] as $c) {
        DB::table('camera_user')->insert(['camera_id' => $c->id, 'user_id' => $this->alice->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    }
    DB::table('push_subscriptions')->insert(['user_id' => $this->alice->id, 'endpoint_hash' => hash('sha256', 'a'), 'endpoint' => 'https://fcm.googleapis.com/x1', 'p256dh' => str_repeat('a', 87), 'auth' => 'x', 'label' => 'Chrome']);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->setAi = fn (array $o, ?Camera $c = null) => ($c ?? $this->cam)->forceFill(['ai' => $o + ['enabled' => true, 'images' => 2, 'min_interval_s' => 30, 'ack_at' => '2026-12-27T10:00:00Z', 'ack_by' => 'secours']])->save();
    $this->ev = fn (string $status, ?CarbonImmutable $at = null, array $x = [], ?Camera $c = null) => DB::table('events')->insertGetId(['camera_id' => ($c ?? $this->cam)->id, 'started_at' => ($at ?? CarbonImmutable::now('UTC'))->format('Y-m-d H:i:s'),
        'type' => 'motion', 'confidence' => 50, 'source' => 'motion', 'locked' => 0, 'ai_status' => $status] + $x);
    $this->judged = function (int $none, int $done, ?Camera $c = null, int $daysAgo = 1) {
        for ($i = 0; $i < $none; $i++) {
            ($this->ev)('none', CarbonImmutable::now('UTC')->subDays($daysAgo)->subMinutes($i * 3), [], $c);
        }
        for ($i = 0; $i < $done; $i++) {
            ($this->ev)('done', CarbonImmutable::now('UTC')->subDays($daysAgo)->subMinutes($i * 3 + 1), ['type' => 'person'], $c);
        }
    };
    $this->notifier = new Notifier;
});

// ---------- alerte « après analyse » ----------

it('après analyse : verdict « rien » = pas d\'alerte ; verdict « reconnu » = alerte ; sans le mode, l\'alerte part quand même', function () {
    ($this->setAi)(['gate' => true]);
    $none = ($this->ev)('none');
    expect($this->notifier->handle(DB::table('events')->find($none)))->toBe(0);
    $done = ($this->ev)('done', null, ['type' => 'person', 'description' => 'Un livreur.', 'labels' => json_encode(['person' => true])]);
    expect($this->notifier->handle(DB::table('events')->find($done)))->toBe(1);
    DB::table('notification_state')->delete();
    ($this->setAi)(['gate' => false]);                                                                         // mode immédiat : « rien reconnu » alerte toujours (sauf option dédiée)
    expect($this->notifier->handle(DB::table('events')->find(($this->ev)('none'))))->toBe(1);
});

it('après analyse : toute défaillance de l\'IA laisse partir l\'alerte (jamais d\'alerte perdue)', function () {
    ($this->setAi)(['gate' => true]);
    foreach (['failed', 'skipped:quota', 'skipped:queue', 'skipped:breaker', 'skipped:auth', 'skipped:credits', 'skipped:off', null] as $st) {
        DB::table('notification_state')->delete();
        expect($this->notifier->handle(DB::table('events')->find(($this->ev)($st ?? 'pending'))))->toBe(1, 'statut '.var_export($st, true));
        DB::table('events')->orderByDesc('id')->limit(1)->update(['ai_status' => $st]);
    }
});

it('après analyse : sans IA active (réglage global coupé), le mode est sans effet', function () {
    ($this->setAi)(['gate' => true]);
    Settings::set('ai_enabled', '0');
    expect($this->notifier->handle(DB::table('events')->find(($this->ev)('none'))))->toBe(1);
});

it('après analyse : un événement non analysé (délai minimal) hérite du verdict de l\'analyse précédente de la caméra', function () {
    ($this->setAi)(['gate' => true]);
    ($this->ev)('none', CarbonImmutable::now('UTC')->subSeconds(20));
    expect($this->notifier->handle(DB::table('events')->find(($this->ev)('skipped:interval'))))->toBe(0);       // rafale de feuilles : silence
    DB::table('events')->delete();
    ($this->ev)('done', CarbonImmutable::now('UTC')->subSeconds(20), ['type' => 'person']);
    DB::table('notification_state')->delete();
    expect($this->notifier->handle(DB::table('events')->find(($this->ev)('skipped:interval'))))->toBe(1);
    DB::table('events')->delete(); DB::table('notification_state')->delete();
    expect($this->notifier->handle(DB::table('events')->find(($this->ev)('skipped:interval'))))->toBe(1);        // aucune analyse récente : on alerte
    DB::table('events')->delete(); DB::table('notification_state')->delete();
    ($this->ev)('none', CarbonImmutable::now('UTC')->subMinutes(30));                                          // trop ancienne pour valoir verdict
    expect($this->notifier->handle(DB::table('events')->find(($this->ev)('skipped:interval'))))->toBe(1);
});

it('après analyse : l\'attente est celle de la caméra, puis l\'alerte part sans verdict ; une caméra lente ne retarde pas les autres', function () {
    ($this->setAi)(['gate' => true, 'gate_wait_s' => 30]);
    ($this->setAi)(['gate' => false], $this->cam2);
    $this->notifier->pump();                                                                                   // curseur
    $slow = ($this->ev)('pending', CarbonImmutable::now('UTC')->subSeconds(20));                                // 20 s < 30 s : on attend le verdict
    $other = ($this->ev)('pending', CarbonImmutable::now('UTC')->subSeconds(20), [], $this->cam2);              // autre caméra, attente courte (12 s) écoulée : alerte tout de suite
    expect($this->notifier->pump())->toBe(1);
    expect((int) Settings::get('notifier_last_event_id'))->toBeLessThan($slow);                                 // le curseur n'a pas dépassé l'événement en attente
    expect($this->notifier->pump())->toBe(0);                                                                   // l'autre événement n'est pas notifié deux fois
    DB::table('events')->where('id', $slow)->update(['ai_status' => 'done', 'type' => 'person']);
    expect($this->notifier->pump())->toBe(1);
    expect((int) Settings::get('notifier_last_event_id'))->toBe($other > $slow ? $other : $slow);
    DB::table('notification_state')->delete();
    $late = ($this->ev)('pending', CarbonImmutable::now('UTC')->subSeconds(40));                                // 40 s > 30 s : l'IA n'a pas répondu, l'alerte part
    expect($this->notifier->pump())->toBe(1);
    expect(Cache::has('notifier:done:'.$late) || (int) Settings::get('notifier_last_event_id') === $late)->toBeTrue();
});

// ---------- réglage du seuil ----------

it('réglage : baisse d\'un cran quand les fausses alertes dominent, seulement avec assez d\'événements jugés', function () {
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6]);
    ($this->judged)(10, 5);                                                                                      // 15 jugés < 25
    expect(AiTuner::evaluate($this->cam))->toBeNull();
    ($this->judged)(24, 4, null, 2);                                                                             // 43 jugés, 34 fausses = 79 %
    $d = AiTuner::evaluate($this->cam->fresh());
    expect($d)->toMatchArray(['action' => 'lower', 'from' => 6, 'to' => 5, 'rate' => 79]);
});

it('réglage : pas de baisse si les fausses alertes sont rares ; les bornes (base − 3, plancher 2) sont respectées', function () {
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6]);
    ($this->judged)(5, 40);
    expect(AiTuner::evaluate($this->cam->fresh()))->toBeNull();
    DB::table('events')->delete();
    ($this->judged)(40, 5);
    $this->cam->forceFill(['detect' => ['enabled' => true, 'sensitivity' => 3, 'zones' => [], 'masks' => []]])->save();             // base 6 − 3 = 3 : on ne descend plus
    expect(AiTuner::evaluate($this->cam->fresh()))->toBeNull();
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 4]);
    $this->cam->forceFill(['detect' => ['enabled' => true, 'sensitivity' => 2, 'zones' => [], 'masks' => []]])->save();             // plancher 2
    expect(AiTuner::evaluate($this->cam->fresh()))->toBeNull();
});

it('réglage : jamais si désactivé, si l\'IA n\'est pas active sur la caméra, ou si la détection est coupée', function () {
    ($this->judged)(40, 5);
    ($this->setAi)(['tune' => 'off']);
    expect(AiTuner::evaluate($this->cam->fresh()))->toBeNull();
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6, 'enabled' => false]);
    expect(AiTuner::evaluate($this->cam->fresh()))->toBeNull();
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6]);
    $this->cam->forceFill(['detect' => ['enabled' => false, 'sensitivity' => 6]])->save();
    expect(AiTuner::evaluate($this->cam->fresh()))->toBeNull();
});

it('réglage automatique : applique, historise, tient 24 h, puis ne repart qu\'avec des événements POSTÉRIEURS au dernier changement', function () {
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6]);
    ($this->judged)(40, 5);
    $out = AiTuner::run();
    expect($out)->toHaveCount(1)->and($this->cam->fresh()->detect['sensitivity'])->toBe(5)->and(Ai::camera($this->cam->fresh()->ai)['tune_last_at'])->not->toBeNull();
    $h = DB::table('ai_tuning')->first();
    expect($h)->toMatchArray([])->and($h->action)->toBe('lower')->and($h->by)->toBe('auto')->and($h->from_sens)->toBe(6)->and($h->to_sens)->toBe(5)->and($h->status)->toBe('applied');
    expect(AiTuner::run())->toBe([]);                                                                            // cooldown 24 h
    expect(AiTuner::run(CarbonImmutable::now('UTC')->addHours(25)))->toBe([]);                                    // 25 h plus tard, mais aucun nouvel événement jugé depuis le changement
    expect(DB::table('audit_log')->where('action', 'ai_sensitivity_lower')->count())->toBe(1);
});

it('réglage en mode proposition : crée une proposition sans rien changer ; pas de doublon', function () {
    ($this->setAi)(['tune' => 'suggest', 'tune_baseline' => 6]);
    ($this->judged)(40, 5);
    AiTuner::run();
    AiTuner::run();
    expect($this->cam->fresh()->detect['sensitivity'])->toBe(6)->and(DB::table('ai_tuning')->where('status', 'pending')->count())->toBe(1);
});

it('réglage : remonte vers la base quand les fausses alertes disparaissent, sans jamais la dépasser', function () {
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6, 'tune_last_at' => CarbonImmutable::now('UTC')->subDays(2)->format('Y-m-d\TH:i:s\Z')]);
    $this->cam->forceFill(['detect' => ['enabled' => true, 'sensitivity' => 4, 'zones' => [], 'masks' => []]])->save();
    ($this->judged)(3, 45, null, 1);
    expect(AiTuner::evaluate($this->cam->fresh()))->toMatchArray(['action' => 'raise', 'from' => 4, 'to' => 5]);
    $this->cam->forceFill(['detect' => ['enabled' => true, 'sensitivity' => 6, 'zones' => [], 'masks' => []]])->save();
    expect(AiTuner::evaluate($this->cam->fresh()))->toBeNull();                                                   // déjà à la base
});

it('garde-fou : si les détections confirmées chutent de plus de 60 % après une baisse, on annule et on suspend 7 jours', function () {
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6]);
    $t = CarbonImmutable::now('UTC')->subDays(4);
    DB::table('ai_tuning')->insert(['camera_id' => $this->cam->id, 'action' => 'lower', 'status' => 'applied', 'by' => 'auto', 'from_sens' => 6, 'to_sens' => 5, 'false_rate' => 80, 'judged' => 40, 'created_at' => $t->format('Y-m-d H:i:s')]);
    $this->cam->forceFill(['detect' => ['enabled' => true, 'sensitivity' => 5, 'zones' => [], 'masks' => []], 'ai' => Ai::camera($this->cam->ai) + ['x' => 1]])->save();
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6, 'tune_last_at' => $t->format('Y-m-d\TH:i:s\Z')]);
    for ($i = 0; $i < 20; $i++) {
        ($this->ev)('done', $t->subHours(2 + $i * 3), ['type' => 'person']);                                      // 20 confirmées dans les 3 jours AVANT
    }
    ($this->ev)('done', $t->addHours(5), ['type' => 'person']);                                                  // 1 seule APRÈS
    $out = AiTuner::run();
    expect($out)->toHaveCount(1)->and($this->cam->fresh()->detect['sensitivity'])->toBe(6);
    $cfg = Ai::camera($this->cam->fresh()->ai);
    expect($cfg['tune_lock_until'])->not->toBeNull()->and(CarbonImmutable::parse($cfg['tune_lock_until'])->greaterThan(now()->addDays(6)))->toBeTrue();
    expect(DB::table('ai_tuning')->where('action', 'revert')->count())->toBe(1);
    ($this->judged)(60, 2);
    expect(AiTuner::evaluate($this->cam->fresh()))->toBeNull();                                                  // suspendu
});

it('garde-fou : une baisse sans conséquence n\'est pas annulée', function () {
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6]);
    $t = CarbonImmutable::now('UTC')->subDays(4);
    DB::table('ai_tuning')->insert(['camera_id' => $this->cam->id, 'action' => 'lower', 'status' => 'applied', 'by' => 'auto', 'from_sens' => 6, 'to_sens' => 5, 'false_rate' => 80, 'judged' => 40, 'created_at' => $t->format('Y-m-d H:i:s')]);
    $this->cam->forceFill(['detect' => ['enabled' => true, 'sensitivity' => 5, 'zones' => [], 'masks' => []]])->save();
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6, 'tune_last_at' => $t->format('Y-m-d\TH:i:s\Z')]);
    for ($i = 0; $i < 18; $i++) {
        ($this->ev)('done', $t->subHours(2 + $i * 3), ['type' => 'person']);
        ($this->ev)('done', $t->addHours(2 + $i * 3), ['type' => 'person']);
    }
    expect(AiTuner::evaluate($this->cam->fresh()))->toBeNull()->and(DB::table('ai_tuning')->value('checked'))->toBe(1);
});

it('zone suspecte : détectée quand les fausses alertes se concentrent, jamais sinon', function () {
    $bbox = fn (float $x, float $y) => json_encode([$x, $y, 0.06, 0.08]);
    for ($i = 0; $i < 12; $i++) {
        ($this->ev)('none', CarbonImmutable::now('UTC')->subHours($i + 1), ['bbox' => $bbox(0.80 + ($i % 3) * 0.01, 0.10)]);
    }
    for ($i = 0; $i < 3; $i++) {
        ($this->ev)('none', CarbonImmutable::now('UTC')->subHours($i + 30), ['bbox' => $bbox(0.2, 0.7)]);
    }
    $m = AiTuner::maskSuggestion($this->cam->id);
    expect($m['count'])->toBe(12)->and($m['total'])->toBe(15)->and($m['share'])->toBe(80)->and($m['rect'][0])->toBeGreaterThan(0.6)->and($m['rect'][1])->toBeLessThan(0.3);
    DB::table('events')->delete();
    foreach (range(0, 19) as $i) {
        ($this->ev)('none', CarbonImmutable::now('UTC')->subHours($i + 1), ['bbox' => $bbox(($i % 8) / 8 + 0.02, ($i % 6) / 6 + 0.02)]);                       // éparpillées
    }
    expect(AiTuner::maskSuggestion($this->cam->id))->toBeNull();
});

// ---------- écran et décisions ----------

it('écran : réservé au super-administrateur, valide les nouveaux champs, pose la base du réglage à l\'activation', function () {
    ($this->as)($this->alice);
    $this->postJson('/admin/ia/cameras/'.$this->cam->id.'/decision', ['action' => 'apply'])->assertForbidden();
    ($this->as)($this->super);
    $p = ['enabled' => true, 'images' => 2, 'min_interval_s' => 30, 'suppress_none' => false, 'acknowledge' => true, 'gate' => true, 'gate_wait_s' => 25, 'tune' => 'suggest'];
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, $p)->assertOk();
    $a = Ai::camera($this->cam->fresh()->ai);
    expect($a)->toMatchArray(['gate' => true, 'gate_wait_s' => 25, 'tune' => 'suggest', 'tune_baseline' => 6])->and($a['tune_last_at'])->not->toBeNull();
    foreach ([['gate_wait_s' => 4], ['gate_wait_s' => 61], ['tune' => 'oui']] as $bad) {
        $this->postJson('/admin/ia/cameras/'.$this->cam->id, array_merge($p, $bad))->assertStatus(422);
    }
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, array_merge($p, ['tune' => 'off']))->assertOk();
    expect(Ai::camera($this->cam->fresh()->ai)['tune_baseline'])->toBeNull();
    $page = $this->get('/admin/ia')->assertOk()->getContent();
    expect($page)->toContain('"tune"')->toContain('"week"');
});

it('décision : appliquer une proposition, l\'ignorer (délai de 24 h), ignorer une zone', function () {
    ($this->setAi)(['tune' => 'suggest', 'tune_baseline' => 6]);
    ($this->as)($this->super);
    $this->postJson('/admin/ia/cameras/'.$this->cam->id.'/decision', ['action' => 'apply'])->assertStatus(422);                       // rien en attente
    $id = DB::table('ai_tuning')->insertGetId(['camera_id' => $this->cam->id, 'action' => 'lower', 'status' => 'pending', 'by' => 'auto', 'from_sens' => 6, 'to_sens' => 5, 'false_rate' => 80, 'judged' => 40, 'detail' => '32 fausses alertes sur 40']);
    $r = $this->postJson('/admin/ia/cameras/'.$this->cam->id.'/decision', ['action' => 'apply'])->assertOk()->json();
    expect($this->cam->fresh()->detect['sensitivity'])->toBe(5)->and(DB::table('ai_tuning')->find($id)->status)->toBe('applied')->and(DB::table('ai_tuning')->find($id)->by)->toBe('user')->and($r['tune']['pending'])->toBeNull();
    $id2 = DB::table('ai_tuning')->insertGetId(['camera_id' => $this->cam->id, 'action' => 'lower', 'status' => 'pending', 'by' => 'auto', 'from_sens' => 5, 'to_sens' => 4, 'false_rate' => 80, 'judged' => 40, 'detail' => 'x']);
    $this->postJson('/admin/ia/cameras/'.$this->cam->id.'/decision', ['action' => 'dismiss'])->assertOk();
    expect($this->cam->fresh()->detect['sensitivity'])->toBe(5)->and(DB::table('ai_tuning')->find($id2)->status)->toBe('dismissed');
    for ($i = 0; $i < 12; $i++) {
        ($this->ev)('none', CarbonImmutable::now('UTC')->subHours($i + 1), ['bbox' => json_encode([0.8, 0.1, 0.06, 0.08])]);
    }
    $this->postJson('/admin/ia/cameras/'.$this->cam->id.'/decision', ['action' => 'mask'])->assertOk();
    expect($this->cam->fresh()->detect['masks'])->toHaveCount(1)->and(DB::table('audit_log')->where('action', 'ai_mask_added')->count())->toBe(1);
    $this->postJson('/admin/ia/cameras/'.$this->cam2->id.'/decision', ['action' => 'mask'])->assertStatus(422);                       // pas de zone suspecte sur l'autre caméra
    $this->postJson('/admin/ia/cameras/'.$this->cam->id.'/decision', ['action' => 'detruire'])->assertStatus(422);
});

it('réglage manuel de la sensibilité : devient la nouvelle base, annule les propositions et remet le délai', function () {
    ($this->setAi)(['tune' => 'suggest', 'tune_baseline' => 6]);
    DB::table('ai_tuning')->insert(['camera_id' => $this->cam->id, 'action' => 'lower', 'status' => 'pending', 'by' => 'auto', 'from_sens' => 6, 'to_sens' => 5, 'false_rate' => 80, 'judged' => 40]);
    ($this->as)($this->super);
    $this->postJson('/cameras/'.$this->cam->id.'/detection', ['enabled' => true, 'sensitivity' => 8, 'pre_s' => 5, 'post_s' => 15, 'zones' => [], 'masks' => []])->assertOk();
    $a = Ai::camera($this->cam->fresh()->ai);
    expect($a['tune_baseline'])->toBe(8)->and($a['tune_last_at'])->not->toBeNull()->and(DB::table('ai_tuning')->where('status', 'pending')->count())->toBe(0)->and($a['tune'])->toBe('suggest');
});

it('commande : planifiée toutes les heures, applique et resynchronise', function () {
    ($this->setAi)(['tune' => 'auto', 'tune_baseline' => 6]);
    ($this->judged)(40, 5);
    $this->artisan('nvr:ai-tune')->assertSuccessful();
    expect($this->cam->fresh()->detect['sensitivity'])->toBe(5)->and(collect($this->core->calls)->contains(fn ($c) => $c[1] === '/sync'))->toBeTrue();
    expect(collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->contains(fn ($e) => str_contains((string) $e->command, 'nvr:ai-tune')))->toBeTrue();
});
