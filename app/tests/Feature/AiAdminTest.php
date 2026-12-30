<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Ai;
use App\Support\Push\Notifier;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrai'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $this->super = User::create(['login' => 'secours', 'name' => 'secours', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $this->user = User::create(['login' => 'u', 'name' => 'u', 'source' => 'local', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    $this->ldapAdmin = User::create(['login' => 'ladmin', 'name' => 'ladmin', 'source' => 'ldap', 'role' => 'admin', 'password' => 'x'.bin2hex(random_bytes(10)), 'groups_checked_at' => now()]);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->cam = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam->setCredentials('cam', 'p@ss');
    $this->body = ['enabled' => true, 'model' => 'gpt-4o-mini', 'daily_quota' => 150, 'api_key' => 'sk-secret-1min-123'];
});

it('réservé au super-administrateur : tout le reste est refusé, rien n\'est enregistré', function () {
    $this->get('/admin/ia')->assertRedirect('/connexion');
    foreach ([$this->user, $this->ldapAdmin] as $u) {
        ($this->as)($u);
        $this->get('/admin/ia')->assertForbidden();
        $this->postJson('/admin/ia/reglages', $this->body)->assertForbidden();
        $this->postJson('/admin/ia/test', ['model' => 'm', 'api_key' => 'k'])->assertForbidden();
        $this->postJson('/admin/ia/cameras/'.$this->cam->id, ['enabled' => true, 'images' => 2, 'min_interval_s' => 30, 'suppress_none' => false, 'acknowledge' => true])->assertForbidden();
    }
    expect(Settings::has('ai_api_key'))->toBeFalse()->and($this->cam->fresh()->ai)->toBeNull();
    ($this->as)($this->super);
    $this->get('/admin/ia')->assertOk()->assertSee('Analyse par IA')->assertSee('Aucune reconnaissance faciale')->assertSee('masques de confidentialité');
});

it('clé chiffrée au repos, jamais renvoyée, conservée si le champ est vide, absente du journal d\'audit', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/ia/reglages', $this->body)->assertOk();
    $raw = DB::table('settings')->where('key', 'ai_api_key')->first();
    expect($raw->is_secret)->toBe(1)->and($raw->value)->toStartWith('v2:k1:')->not->toContain('sk-secret')->and(Settings::get('ai_api_key'))->toBe('sk-secret-1min-123');
    $html = $this->get('/admin/ia')->getContent();
    expect($html)->not->toContain('sk-secret')->toContain('enregistrée : laisser vide')->and(preg_match('/id="a_key"[^>]*value=/', $html))->toBe(0);
    $this->postJson('/admin/ia/reglages', array_merge($this->body, ['api_key' => '', 'model' => 'autre-modele']))->assertOk();
    expect(Settings::get('ai_api_key'))->toBe('sk-secret-1min-123')->and(Settings::get('ai_model'))->toBe('autre-modele');
    expect(json_encode(DB::table('audit_log')->get()))->not->toContain('sk-secret');
    expect(DB::table('audit_log')->where('action', 'ai_settings_changed')->count())->toBe(2);
    $this->get('/admin/ia')->assertDontSee('sk-secret');
});

it('refuse d\'activer sans clé, et valide modèle, quota et clé', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/ia/reglages', array_merge($this->body, ['api_key' => null]))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'clé API'));
    expect(Settings::get('ai_enabled'))->toBeNull();
    foreach ([['model' => 'a b'], ['model' => 'x;rm'], ['model' => str_repeat('a', 61)], ['daily_quota' => -1], ['daily_quota' => 100001], ['api_key' => "ab\ncd"], ['api_key' => 'avec espace']] as $bad) {
        $this->postJson('/admin/ia/reglages', array_merge($this->body, $bad))->assertStatus(422);
    }
    $this->postJson('/admin/ia/reglages', array_merge($this->body, ['enabled' => false, 'api_key' => null]))->assertOk();                   // désactiver sans clé : autorisé
});

it('la configuration part à nvr-core avec la clé, seulement quand l\'IA est activée', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/ia/reglages', $this->body)->assertOk();
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    expect($sync[2]['ai'])->toMatchArray(['enabled' => true, 'api_key' => 'sk-secret-1min-123', 'model' => 'gpt-4o-mini', 'daily_quota' => 150]);
    $this->postJson('/admin/ia/reglages', array_merge($this->body, ['enabled' => false, 'api_key' => null]))->assertOk();
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    expect($sync[2]['ai'])->toBeNull();                                                                                                       // coupée : la clé ne circule plus
});

it('test de connexion : requête texte via nvr-core, erreurs traduites sans écho, clé jamais dans l\'audit', function () {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    ($this->as)($this->super);
    $this->core->replies['POST /ai/test'] = [200, ['ok' => true, 'latency_ms' => 812, 'model' => 'gpt-4o-mini', 'credit_used' => 5000, 'credit_limit' => 100000]];
    $this->postJson('/admin/ia/test', ['model' => 'gpt-4o-mini', 'api_key' => 'sk-test-xyz'])->assertOk()->assertJson(['ok' => true, 'latency_ms' => 812, 'credit_limit' => 100000]);
    $call = collect($this->core->calls)->last(fn ($c) => $c[1] === '/ai/test');
    expect($call[2])->toBe(['api_key' => 'sk-test-xyz', 'model' => 'gpt-4o-mini']);
    foreach (['auth' => 'refusée', 'credits' => 'Crédits', 'rate' => 'limite', 'timeout' => 'Délai', 'network' => 'injoignable', 'server' => 'Erreur'] as $code => $word) {
        $this->core->replies['POST /ai/test'] = [200, ['ok' => false, 'code' => $code, 'status' => 401, 'body' => 'SECRET DU TIERS']];
        $r = $this->postJson('/admin/ia/test', ['model' => 'gpt-4o-mini', 'api_key' => 'k'])->assertOk()->assertJson(['ok' => false]);
        expect($r->json('message'))->toContain($word)->not->toContain('SECRET DU TIERS');
    }
    $this->postJson('/admin/ia/test', ['model' => 'gpt-4o-mini'])->assertOk()->assertJson(['ok' => false]);                                  // pas de clé saisie ni enregistrée
    $this->core->down = true;
    $this->postJson('/admin/ia/test', ['model' => 'gpt-4o-mini', 'api_key' => 'k'])->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'injoignable'));
    expect(json_encode(DB::table('audit_log')->get()))->not->toContain('sk-test-xyz');
});

it('caméra : désactivée par défaut ; l\'activer exige la reconnaissance de l\'envoi à un tiers, tracée (qui, quand)', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/ia/reglages', $this->body)->assertOk();
    expect(Ai::camera($this->cam->ai)['enabled'])->toBeFalse() && expect(Ai::cameraActive($this->cam->fresh()))->toBeFalse();
    $p = ['enabled' => true, 'images' => 3, 'min_interval_s' => 45, 'suppress_none' => true];
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, $p)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'service tiers'));
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, $p + ['acknowledge' => false])->assertStatus(422);
    expect(Ai::cameraActive($this->cam->fresh()))->toBeFalse();
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, $p + ['acknowledge' => true])->assertOk();
    $ai = Ai::camera($this->cam->fresh()->ai);
    expect($ai)->toMatchArray(['enabled' => true, 'images' => 3, 'min_interval_s' => 45, 'suppress_none' => true, 'ack_by' => 'secours'])->and($ai['ack_at'])->not->toBeNull();
    expect(Ai::cameraActive($this->cam->fresh()))->toBeTrue();
    $ack = $ai['ack_at'];
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, array_merge($p, ['images' => 1]))->assertOk();                                       // déjà activée : pas de nouvelle reconnaissance requise, la date d'origine reste
    expect(Ai::camera($this->cam->fresh()->ai)['ack_at'])->toBe($ack)->and(Ai::camera($this->cam->fresh()->ai)['images'])->toBe(1);
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, array_merge($p, ['enabled' => false]))->assertOk();
    expect(Ai::cameraActive($this->cam->fresh()))->toBeFalse();
    foreach ([['images' => 0], ['images' => 4], ['min_interval_s' => 4], ['min_interval_s' => 3601]] as $bad) {
        $this->postJson('/admin/ia/cameras/'.$this->cam->id, array_merge($p, ['acknowledge' => true], $bad))->assertStatus(422);
    }
    expect(DB::table('audit_log')->whereIn('action', ['ai_camera_enabled', 'ai_camera_disabled'])->count())->toBe(3);                         // activée, réglée (déjà activée), désactivée
});

it('la synchronisation transmet la configuration IA de chaque caméra (désactivée par défaut)', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/ia/reglages', $this->body)->assertOk();
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    expect($sync[2]['cameras'][0]['ai'])->toMatchArray(['enabled' => false, 'images' => 2, 'min_interval_s' => 30]);
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, ['enabled' => true, 'images' => 2, 'min_interval_s' => 30, 'suppress_none' => false, 'acknowledge' => true])->assertOk();
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    expect($sync[2]['cameras'][0]['ai']['enabled'])->toBeTrue();
});

it('page : consommation du jour, journal des envois, état d\'erreur ; tout est échappé', function () {
    ($this->as)($this->super);
    $today = now(config('nvr.timezone'))->format('Y-m-d');
    DB::table('ai_usage')->insert(['day' => $today, 'camera_id' => $this->cam->id, 'requests' => 7, 'images' => 14, 'ok' => 4, 'none' => 1, 'failed' => 2, 'skipped' => 3, 'latency_ms' => 5000]);
    DB::table('ai_log')->insert(['camera_id' => $this->cam->id, 'event_id' => 9, 'model' => 'gpt-4o-mini', 'images' => 2, 'outcome' => 'failed:timeout', 'latency_ms' => 40000, 'bytes' => 204800]);
    DB::table('ai_state')->insert([['k' => 'last_error', 'v' => 'timeout · <b>x</b>', 'updated_at' => now()], ['k' => 'credit_used', 'v' => '12000', 'updated_at' => now()], ['k' => 'credit_limit', 'v' => '100000', 'updated_at' => now()]]);
    $html = $this->get('/admin/ia')->assertOk()->getContent();
    expect($html)->toContain('<b>7</b> analyse(s)')->toContain('<b>14</b> image(s)')->toContain('failed:timeout')->toContain('200 Ko')->toContain('12 000')->toContain('100 000')
        ->toContain('timeout · &lt;b&gt;x&lt;/b&gt;')->not->toContain('<b>x</b>');
});

it('événements : la description et les étiquettes de l\'IA sont exposées ; le texte reste du texte', function () {
    ($this->as)($this->super);
    $id = DB::table('events')->insertGetId(['camera_id' => $this->cam->id, 'started_at' => now('UTC')->format('Y-m-d H:i:s'), 'type' => 'person', 'confidence' => 88, 'source' => 'ai', 'locked' => 0,
        'description' => '<img src=x onerror=alert(1)>', 'labels' => json_encode(['person' => true, 'vehicle' => true, 'animal' => false, 'package' => false]), 'ai_status' => 'done', 'ai_model' => 'gpt-4o-mini']);
    $r = $this->getJson('/evenements/liste')->assertOk()->json('events.0');
    expect($r['type'])->toBe('person')->and($r['ai'])->toBe('done')->and($r['labels']['vehicle'])->toBeTrue()->and($r['description'])->toBe('<img src=x onerror=alert(1)>');
    $this->getJson('/evenements/'.$id)->assertOk()->assertJsonPath('ai_model', 'gpt-4o-mini');
});

// ---- notifications ----

function aiNotifierSetup($t): void
{
    Queue::fake();
    $u = User::create(['login' => 'alice', 'name' => 'alice', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    DB::table('camera_user')->insert(['camera_id' => $t->cam->id, 'user_id' => $u->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    DB::table('push_subscriptions')->insert(['user_id' => $u->id, 'endpoint_hash' => hash('sha256', 'a'), 'endpoint' => 'https://fcm.googleapis.com/x1', 'p256dh' => str_repeat('a', 87), 'auth' => 'x', 'label' => 'Chrome']);
    $t->alice = $u;
}

it('notification : attend l\'IA quelques secondes puis alerte avec le type reconnu et la description ; sans réponse, alerte « mouvement » quand même', function () {
    aiNotifierSetup($this);
    $n = new Notifier;
    $n->pump();                                                                                                                               // curseur
    $now = now('UTC')->format('Y-m-d H:i:s');
    $id = DB::table('events')->insertGetId(['camera_id' => $this->cam->id, 'started_at' => $now, 'type' => 'motion', 'source' => 'motion', 'ai_status' => 'pending']);
    expect($n->pump())->toBe(0);                                                                                                              // l'IA analyse : on patiente
    DB::table('events')->where('id', $id)->update(['type' => 'person', 'ai_status' => 'done', 'description' => 'Un livreur dépose un colis.', 'labels' => json_encode(['person' => true, 'vehicle' => false, 'animal' => false, 'package' => true])]);
    expect($n->pump())->toBe(1);
    $p = Queue::pushed(\App\Jobs\SendPush::class)->first()->payload;
    expect($p['body'])->toContain('Personne')->toContain('Un livreur dépose un colis.');
    // L'IA ne répond jamais : après AI_WAIT secondes l'alerte part quand même, comme un simple mouvement.
    $old = now('UTC')->subSeconds(Notifier::AI_WAIT + 2)->format('Y-m-d H:i:s');
    DB::table('notification_state')->delete();
    DB::table('events')->insert(['camera_id' => $this->cam->id, 'started_at' => $old, 'type' => 'motion', 'source' => 'motion', 'ai_status' => 'pending']);
    expect($n->pump())->toBe(1);
    expect(Queue::pushed(\App\Jobs\SendPush::class)->last()->payload['body'])->toContain('Mouvement');
});

it('notification : les préférences portent sur TOUT ce que l\'IA reconnaît (personne et véhicule)', function () {
    aiNotifierSetup($this);
    DB::table('notification_prefs')->insert(['user_id' => $this->alice->id, 'enabled' => true, 'rules' => json_encode([(string) $this->cam->id => ['vehicle']])]);
    $n = new Notifier;
    $id = DB::table('events')->insertGetId(['camera_id' => $this->cam->id, 'started_at' => now('UTC')->format('Y-m-d H:i:s'), 'type' => 'person', 'source' => 'ai', 'ai_status' => 'done',
        'labels' => json_encode(['person' => true, 'vehicle' => true, 'animal' => false, 'package' => false])]);
    expect($n->handle(DB::table('events')->find($id)))->toBe(1);                                                                              // le type principal (personne) n'est pas souhaité, mais un véhicule est présent
});

it('notification : « rien de reconnu » n\'est supprimé que si l\'administrateur l\'a choisi pour cette caméra', function () {
    aiNotifierSetup($this);
    Settings::set('ai_enabled', '1');
    Settings::set('ai_api_key', 'sk-test', true);                                                              // l'IA doit être réellement active pour que son verdict compte
    $n = new Notifier;
    $mk = fn () => DB::table('events')->find(DB::table('events')->insertGetId(['camera_id' => $this->cam->id, 'started_at' => now('UTC')->format('Y-m-d H:i:s'), 'type' => 'motion', 'source' => 'ai', 'ai_status' => 'none', 'description' => 'Feuilles.']));
    expect($n->handle($mk()))->toBe(1);                                                                                                       // par défaut : toujours notifié
    DB::table('notification_state')->delete();
    $this->cam->forceFill(['ai' => ['enabled' => true, 'images' => 2, 'min_interval_s' => 30, 'suppress_none' => true, 'ack_at' => '2026-12-27T10:00:00Z', 'ack_by' => 'secours']])->save();      // envoi à un tiers reconnu pour cette caméra
    expect($n->handle($mk()))->toBe(0);
});
