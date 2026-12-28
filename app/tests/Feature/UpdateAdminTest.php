<?php

use App\Models\User;
use App\Support\Settings;
use App\Support\Updates;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrupd'.bin2hex(random_bytes(4));
    mkdir($base); mkdir($base.'/state'); mkdir($base.'/req');
    config(['nvr.key_dir' => $base.'/keys', 'nvr.update_state_dir' => $base.'/state', 'nvr.update_req_dir' => $base.'/req']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Cache::flush();
    Queue::fake();
    $this->base = $base;
    $mk = fn ($l, $role, $src = 'local') => User::create(['login' => $l, 'name' => $l, 'source' => $src, 'role' => $role, 'password' => 'un-mot-de-passe-long', 'groups_checked_at' => now()]);
    $this->super = $mk('secours', 'admin'); $this->ladmin = $mk('ladmin', 'admin', 'ldap'); $this->user = $mk('usr', 'user');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->status = fn (array $s) => file_put_contents($base.'/state/status.json', json_encode($s));
    $this->avail = fn (array $o = []) => array_replace(['checked_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'state' => 'idle', 'current' => ['sha' => str_repeat('a', 40), 'tag' => 'v0.1.0', 'branch' => null, 'dirty' => false],
        'available' => ['version' => 'v0.2.0', 'notes' => "Corrections\n- PTZ", 'commits' => ['PTZ corrigé'], 'signed' => null]], $o);
    $this->req = fn () => is_file($base.'/req/request.json') ? json_decode(file_get_contents($base.'/req/request.json'), true) : null;
});

it('droits : super-administrateur seulement ; aucune demande déposée sinon', function () {
    $this->get('/admin/mises-a-jour')->assertRedirect('/connexion');
    foreach ([$this->user, $this->ladmin] as $u) {
        ($this->as)($u);
        $this->get('/admin/mises-a-jour')->assertForbidden();
        $this->getJson('/admin/mises-a-jour/etat')->assertForbidden();
        $this->postJson('/admin/mises-a-jour/verifier')->assertForbidden();
        $this->postJson('/admin/mises-a-jour/appliquer', ['version' => 'v0.2.0', 'confirm' => true])->assertForbidden();
    }
    test()->actingAs($this->super)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->subHour()->timestamp]);
    $this->postJson('/admin/mises-a-jour/appliquer', ['version' => 'v0.2.0', 'confirm' => true])->assertForbidden();            // connexion récente exigée
    expect(($this->req)())->toBeNull()->and(DB::table('audit_log')->where('action', 'like', 'update_%')->exists())->toBeFalse();
    ($this->as)($this->super);
    $this->get('/admin/mises-a-jour')->assertOk()->assertSee('Mises à jour')->assertSee('retour à la version précédente');
});

it('état : relayé tel que le service root l\'a écrit, journal court, jamais de secret', function () {
    ($this->as)($this->super);
    $this->getJson('/admin/mises-a-jour/etat')->assertOk()->assertJsonPath('status', [])->assertJsonPath('pending', false)->assertJsonPath('stale', true);   // jamais vérifié
    ($this->status)(($this->avail)());
    file_put_contents($this->base.'/state/log-tail.txt', str_repeat("ligne\n", 2000));
    $j = $this->getJson('/admin/mises-a-jour/etat')->assertOk()->json();
    expect($j['status']['available']['version'])->toBe('v0.2.0')->and($j['stale'])->toBeFalse()->and(strlen($j['log']))->toBeLessThanOrEqual(4000);
    file_put_contents($this->base.'/state/status.json', 'pas du json');
    $this->getJson('/admin/mises-a-jour/etat')->assertOk()->assertJsonPath('status', []);                                     // fichier corrompu : pas d'erreur 500
});

it('vérification : dépose une demande « check » et refuse si une demande est déjà en attente ou une mise à jour en cours', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/mises-a-jour/verifier')->assertOk();
    expect(($this->req)())->toMatchArray(['action' => 'check', 'version' => null, 'by' => 'secours'])->and(DB::table('audit_log')->where('action', 'update_check')->count())->toBe(1);
    expect(decoct(fileperms($this->base.'/req/request.json') & 0777))->toBe('640');
    $this->postJson('/admin/mises-a-jour/verifier')->assertStatus(409);                                                       // demande déjà en attente
    unlink($this->base.'/req/request.json');
    ($this->status)(['state' => 'running', 'run' => ['step' => 'installation']]);
    $this->postJson('/admin/mises-a-jour/verifier')->assertStatus(409);
    expect(($this->req)())->toBeNull();
});

it('mise à jour : seule la version proposée par le service peut être demandée ; valeurs libres refusées', function () {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    ($this->as)($this->super);
    ($this->status)(($this->avail)());
    foreach (['', 'v0.2', '0.2.0', 'v0.2.0; id', '$(id)', '../x', 'latest', 'v0.3.0', 'v0.1.0', "v0.2.0\0x", "v0.2.0\nv0.3.0"] as $bad) {
        $this->postJson('/admin/mises-a-jour/appliquer', ['version' => $bad, 'confirm' => true])->assertStatus(422);
    }
    $this->postJson('/admin/mises-a-jour/appliquer', ['version' => 'v0.2.0'])->assertStatus(422);                              // confirmation obligatoire
    $this->postJson('/admin/mises-a-jour/appliquer', ['version' => 'v0.2.0', 'confirm' => false])->assertStatus(422);
    expect(($this->req)())->toBeNull();
    $this->postJson('/admin/mises-a-jour/appliquer', ['version' => "v0.2.0\n", 'confirm' => true])->assertOk();                       // espaces autour retirés par Laravel : c'est EXACTEMENT la version proposée
    expect(($this->req)())->toMatchArray(['action' => 'apply', 'version' => 'v0.2.0', 'by' => 'secours']);
    expect(DB::table('audit_log')->where('action', 'update_requested')->value('detail'))->toBe('v0.2.0');
    $this->postJson('/admin/mises-a-jour/appliquer', ['version' => 'v0.2.0', 'confirm' => true])->assertStatus(409);           // une seule demande à la fois
});

it('mise à jour refusée sans état, pendant une autre opération, ou si le dépôt a des modifications locales', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/mises-a-jour/appliquer', ['version' => 'v0.2.0', 'confirm' => true])->assertStatus(422);            // jamais vérifié : rien n'est proposé
    ($this->status)(($this->avail)(['current' => ['sha' => str_repeat('a', 40), 'tag' => 'v0.1.0', 'dirty' => true]]));
    $this->postJson('/admin/mises-a-jour/appliquer', ['version' => 'v0.2.0', 'confirm' => true])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'modifications locales'));
    ($this->status)(($this->avail)(['state' => 'running']));
    $this->postJson('/admin/mises-a-jour/appliquer', ['version' => 'v0.2.0', 'confirm' => true])->assertStatus(409);
    expect(($this->req)())->toBeNull();
});

it('dossier de demandes inaccessible : erreur claire, rien ne casse', function () {
    ($this->as)($this->super);
    ($this->status)(($this->avail)());
    config(['nvr.update_req_dir' => $this->base.'/inexistant']);
    $this->postJson('/admin/mises-a-jour/appliquer', ['version' => 'v0.2.0', 'confirm' => true])->assertStatus(503);
    $this->postJson('/admin/mises-a-jour/verifier')->assertStatus(503);
    expect(DB::table('audit_log')->where('action', 'like', 'update_%')->exists())->toBeFalse();
});

it('Updates::request valide ses entrées et écrit atomiquement', function () {
    expect(Updates::request('apply', 'v1.0.0; rm', 'x'))->toBeFalse()->and(Updates::request('apply', null, 'x'))->toBeFalse()->and(Updates::request('formater', 'v1.0.0', 'x'))->toBeFalse();
    expect(Updates::request('apply', 'v1.2.3', "ad\nmin\"<b>"))->toBeTrue();
    expect(($this->req)()['by'])->toBe('adminb')->and(glob($this->base.'/req/.req-*'))->toBe([]);
});

it('alertes : nouvelle version, annulation automatique, échec du retour arrière ; la commande notifie une seule fois', function () {
    expect(Updates::alerts([]))->toBe([]);
    $st = ($this->avail)(['state' => 'rolled_back', 'run' => ['id' => '123', 'version' => 'v0.2.0', 'error' => 'test de santé en échec : nginx inactif']]);
    $a = Updates::alerts($st);
    expect($a)->toHaveKeys(['run-123', 'avail-v0.2.0'])->and($a['run-123'])->toContain('annulée automatiquement')->toContain('nginx inactif');
    expect(Updates::alerts(['state' => 'failed', 'run' => ['id' => '9', 'version' => 'v0.3.0']])['run-9'])->toContain('intervention manuelle');
    expect(Updates::alerts(['state' => 'idle', 'run' => ['id' => '9', 'result' => 'success']]))->toBe([]);
    ($this->status)($st);
    DB::table('push_subscriptions')->insert(['user_id' => $this->super->id, 'endpoint_hash' => hash('sha256', 'a'), 'endpoint' => 'https://push.example/a', 'p256dh' => str_repeat('a', 87), 'auth' => 'x', 'label' => 'Chrome']);
    $this->artisan('nvr:update-watch')->assertSuccessful();
    expect(Queue::pushed(\App\Jobs\SendPush::class))->toHaveCount(2);                                                          // une alerte « disponible », une « annulée »
    Queue::fake();
    $this->artisan('nvr:update-watch')->assertSuccessful();
    expect(Queue::pushed(\App\Jobs\SendPush::class))->toHaveCount(0);                                                          // pas de harcèlement
});
