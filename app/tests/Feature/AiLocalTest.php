<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Ai;
use App\Support\Settings;

/** IA locale : choix du fournisseur, aucune clé ni reconnaissance d'envoi à un tiers, et — surtout — AUCUN envoi à un tiers par la bascule vers 1min.ai sans reconnaissance préalable. */
beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrailocal'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $this->super = User::create(['login' => 'secours', 'name' => 'secours', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->cam = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam->setCredentials('cam', 'p@ss');
    $this->local = ['enabled' => true, 'provider' => 'local', 'daily_quota' => 0, 'local_model' => 'yolox_tiny', 'local_conf' => 55];
    $this->camBody = ['enabled' => true, 'images' => 2, 'min_interval_s' => 30, 'suppress_none' => false];
    $this->lastSync = fn () => collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync')[2];
});

it('active le modèle local sans clé, et nvr-core reçoit le fournisseur, le modèle et le seuil — jamais de clé', function () {
    ($this->as)($this->super);
    Settings::set('ai_api_key', 'sk-ancienne-cle', true);                                       // une clé 1min.ai d'avant ne doit PAS repartir tant qu'on est en local
    $this->postJson('/admin/ia/reglages', $this->local)->assertOk();
    expect(Ai::provider())->toBe('local')->and(Ai::enabled())->toBeTrue()->and(Ai::localModel())->toBe('yolox_tiny')->and(Ai::localConf())->toBe(55);
    $ai = ($this->lastSync)()['ai'];
    expect($ai)->toMatchArray(['enabled' => true, 'provider' => 'local', 'api_key' => '', 'local_model' => 'yolox_tiny', 'local_conf' => 55])->and(json_encode($ai))->not->toContain('sk-ancienne-cle');
    $this->get('/admin/ia')->assertOk()->assertSee('Modèle local : rien ne quitte cette machine')->assertSee('YOLOX-tiny');
});

it('valide le modèle local, le seuil et le fournisseur', function () {
    ($this->as)($this->super);
    foreach ([['local_model' => '../../etc/passwd'], ['local_model' => 'yolox_x'], ['local_conf' => 19], ['local_conf' => 91], ['local_conf' => 'abc'], ['provider' => 'autre']] as $bad) {
        $r = $this->postJson('/admin/ia/reglages', array_merge($this->local, $bad));
        expect($r->status())->toBe(422, json_encode($bad));                                   // « autre » : traité comme 1min.ai, qui exige un modèle et une clé
    }
    expect(Settings::get('ai_enabled'))->toBeNull();
});

it('une caméra s\'active en local sans reconnaissance d\'envoi : rien ne part chez un tiers', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/ia/reglages', $this->local)->assertOk();
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, $this->camBody)->assertOk();
    expect(Ai::cameraActive($this->cam->fresh()))->toBeTrue();
    expect(($this->lastSync)()['cameras'][0]['ai']['enabled'])->toBeTrue();
});

it('BASCULE vers 1min.ai : une caméra activée en local n\'envoie RIEN tant que l\'envoi n\'est pas reconnu pour elle', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/ia/reglages', $this->local)->assertOk();
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, $this->camBody)->assertOk();
    $r = $this->postJson('/admin/ia/reglages', ['enabled' => true, 'provider' => '1min', 'model' => 'gpt-4o-mini', 'daily_quota' => 100, 'api_key' => 'sk-nouvelle'])->assertOk();
    expect($r->json('needs_ack'))->toBe(1);                                                    // l'écran le dit à l'administrateur
    expect(($this->lastSync)()['cameras'][0]['ai']['enabled'])->toBeFalse()                    // ce que reçoit nvr-core : la caméra n'est PAS analysée
        ->and(Ai::cameraActive($this->cam->fresh()))->toBeFalse();
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, $this->camBody)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'service tiers'));
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, $this->camBody + ['acknowledge' => true])->assertOk();
    expect(($this->lastSync)()['cameras'][0]['ai']['enabled'])->toBeTrue()->and(Ai::camera($this->cam->fresh()->ai)['ack_by'])->toBe('secours');
});

it('et le retour vers le local ne perd pas la reconnaissance déjà donnée', function () {
    ($this->as)($this->super);
    Settings::set('ai_api_key', 'sk-x', true);
    $this->postJson('/admin/ia/reglages', ['enabled' => true, 'provider' => '1min', 'model' => 'gpt-4o-mini', 'daily_quota' => 100])->assertOk();
    $this->postJson('/admin/ia/cameras/'.$this->cam->id, $this->camBody + ['acknowledge' => true])->assertOk();
    $this->postJson('/admin/ia/reglages', $this->local)->assertOk();
    $this->postJson('/admin/ia/reglages', ['enabled' => true, 'provider' => '1min', 'model' => 'gpt-4o-mini', 'daily_quota' => 100])->assertOk()->assertJsonPath('needs_ack', 0);
    expect(($this->lastSync)()['cameras'][0]['ai']['enabled'])->toBeTrue();
});

it('désactiver l\'IA ne demande ni clé ni modèle en local, et sans fournisseur précisé le comportement d\'origine (1min.ai) est conservé', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/ia/reglages', ['enabled' => false, 'provider' => 'local', 'daily_quota' => 0])->assertOk();
    expect(($this->lastSync)()['ai'])->toBeNull();
    $this->postJson('/admin/ia/reglages', ['enabled' => true, 'model' => 'gpt-4o-mini', 'daily_quota' => 10])->assertStatus(422);                    // sans fournisseur = 1min.ai : clé exigée
    $this->postJson('/admin/ia/reglages', ['enabled' => true, 'model' => 'gpt-4o-mini', 'daily_quota' => 10, 'api_key' => 'sk-1'])->assertOk();
    expect(Ai::provider())->toBe('1min')->and(($this->lastSync)()['ai']['provider'])->toBe('1min');
});

it('le test du modèle local interroge nvr-core sans clé et ne renvoie que ce qui est utile', function () {
    ($this->as)($this->super);
    $this->core->replies['POST /ai/test'] = [200, ['ok' => true, 'latency_ms' => 43, 'load_ms' => 900, 'model' => 'yolox_tiny (local)']];
    $r = $this->postJson('/admin/ia/test', ['provider' => 'local', 'local_model' => 'yolox_tiny'])->assertOk();
    expect($r->json())->toMatchArray(['ok' => true, 'latency_ms' => 43, 'model' => 'yolox_tiny (local)', 'local' => true]);
    $call = collect($this->core->calls)->last(fn ($c) => $c[1] === '/ai/test');
    expect($call[2])->toBe(['provider' => 'local', 'local_model' => 'yolox_tiny'])->and(json_encode($call[2]))->not->toContain('api_key');
    $this->core->replies['POST /ai/test'] = [200, ['ok' => false, 'code' => 'model', 'reason' => 'absent']];
    $this->postJson('/admin/ia/test', ['provider' => 'local'])->assertOk()->assertJsonPath('ok', false)->assertJsonPath('message', Ai::CODES['model']);
    $this->postJson('/admin/ia/test', ['provider' => 'local', 'local_model' => '../x'])->assertStatus(422);
});
