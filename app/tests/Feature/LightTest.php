<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrlt'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $mk = fn ($l, $role) => User::create(['login' => $l, 'name' => $l, 'role' => $role, 'password' => 'un-mot-de-passe-long']);
    $this->admin = $mk('adm', 'admin'); $this->user = $mk('usr', 'user'); $this->viewer = $mk('vue', 'viewer'); $this->none = $mk('nul', 'user');
    $this->cam = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam->setCredentials('c', 'p');
    $grant = fn ($u, $ptz) => DB::table('camera_user')->insert(['camera_id' => $this->cam->id, 'user_id' => $u->id, 'can_view' => true, 'can_ptz' => $ptz, 'can_export' => false]);
    $grant($this->user, true); $grant($this->viewer, true);                                  // un « viewer » a beau avoir la case cochée : jamais de pilotage
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->id = $this->cam->id;
});

it('droits : seul le droit « piloter » sur CETTE caméra ouvre la lumière et la sirène', function () {
    $this->getJson("/light/{$this->id}/info")->assertUnauthorized();
    foreach ([$this->viewer, $this->none] as $u) {
        ($this->as)($u);
        $this->getJson("/light/{$this->id}/info")->assertForbidden();
        $this->postJson("/light/{$this->id}/lumiere", ['on' => true])->assertForbidden();
        $this->postJson("/light/{$this->id}/sirene", ['on' => true])->assertForbidden();
    }
    expect(collect($this->core->calls)->filter(fn ($c) => str_starts_with($c[1], '/light'))->count())->toBe(0);          // rien n'est même transmis au service
    foreach ([$this->user, $this->admin] as $u) {
        ($this->as)($u);
        $this->getJson("/light/{$this->id}/info")->assertOk();
    }
});

it('info : ne montre que ce que la caméra a confirmé ; erreurs sans détail', function () {
    ($this->as)($this->user);
    $this->core->replies['GET /light'] = [200, ['available' => true, 'light' => 'whitelamp', 'siren' => true, 'on' => false, 'error' => null, 'secret' => 'x']];
    $r = $this->getJson("/light/{$this->id}/info")->assertOk()->json();
    expect($r)->toBe(['available' => true, 'light' => 'whitelamp', 'siren' => true, 'on' => false, 'error' => null]);       // rien d'autre ne traverse
    $this->core->replies['GET /light'] = [200, ['available' => false, 'light' => null, 'siren' => false, 'on' => null, 'error' => 'auth']];
    expect($this->getJson("/light/{$this->id}/info")->json('error'))->toBe('auth');
    $this->core->replies['GET /light'] = [500, ['error' => 'trace interne secrète']];
    $r = $this->getJson("/light/{$this->id}/info")->assertOk()->json();
    expect($r['available'])->toBeFalse()->and(json_encode($r))->not->toContain('secrète');
    $this->core->down = true;
    expect($this->getJson("/light/{$this->id}/info")->assertOk()->json('available'))->toBeFalse();
});

it('commandes : transmises avec une durée bornée, tracées au journal d\'audit', function () {
    ($this->as)($this->user);
    $this->core->replies['POST /light'] = [200, ['ok' => true, 'on' => true, 'off_in' => 120]];
    $this->postJson("/light/{$this->id}/lumiere", ['on' => true, 'seconds' => 120])->assertOk()->assertJson(['ok' => true, 'on' => true, 'off_in' => 120]);
    $c = collect($this->core->calls)->last(fn ($c) => $c[1] === "/light/{$this->id}/light");
    expect($c[2])->toBe(['on' => true, 'seconds' => 120]);
    $this->postJson("/light/{$this->id}/lumiere", ['on' => false])->assertOk();
    $this->postJson("/light/{$this->id}/sirene", ['on' => true, 'seconds' => 15])->assertOk();
    expect(DB::table('audit_log')->orderBy('id')->pluck('action')->all())->toBe(['light_on', 'light_off', 'siren_on']);
    expect(DB::table('audit_log')->where('action', 'light_on')->value('detail'))->toContain('caméra '.$this->id)->toContain('120 s');
    foreach ([['on' => 'oui'], [], ['on' => true, 'seconds' => 4], ['on' => true, 'seconds' => 901], ['on' => true, 'seconds' => 'x']] as $bad) {
        $this->postJson("/light/{$this->id}/lumiere", $bad)->assertStatus(422);
    }
    foreach ([['on' => true, 'seconds' => 2], ['on' => true, 'seconds' => 61]] as $bad) {
        $this->postJson("/light/{$this->id}/sirene", $bad)->assertStatus(422);
    }
});

it('commandes : refus de la caméra → message clair sans détail, tracé ; service injoignable → 503', function () {
    ($this->as)($this->user);
    $this->core->replies['POST /light'] = [502, ['ok' => false, 'code' => 'unsupported']];
    $r = $this->postJson("/light/{$this->id}/lumiere", ['on' => true])->assertStatus(502)->json();
    expect($r['ok'])->toBeFalse()->and($r['message'])->toContain('ne propose pas');
    $this->core->replies['POST /light'] = [502, ['ok' => false, 'code' => 'auth', 'detail' => 'mot de passe secret']];
    $r = $this->postJson("/light/{$this->id}/sirene", ['on' => true])->assertStatus(502)->json();
    expect(json_encode($r))->not->toContain('secret');
    expect(DB::table('audit_log')->whereIn('action', ['light_failed', 'siren_failed'])->count())->toBe(2);
    $this->core->down = true;
    $this->postJson("/light/{$this->id}/lumiere", ['on' => true])->assertStatus(503);
});

it('direct : les commandes lumière et sirène existent dans la page, masquées tant que la caméra ne confirme rien', function () {
    ($this->as)($this->user);
    $h = $this->get('/')->getContent();
    expect($h)->toContain('id="lightbox"')->and(preg_match('/id="lightbox"[^>]*hidden/', $h))->toBe(1)->and(preg_match('/id="siren"[^>]*hidden/', $h))->toBe(1)->and($h)->toContain('#i-light')->toContain('#i-siren');
});

it('activation par caméra : administrateurs seulement, désactivée par défaut, transmise au service, tracée', function () {
    expect($this->cam->fresh()->light)->toBeNull();
    ($this->as)($this->user);
    $this->postJson("/light/{$this->id}/reglage", ['enabled' => true])->assertForbidden();
    ($this->as)($this->admin);
    $this->postJson("/light/{$this->id}/reglage", ['enabled' => 'oui'])->assertStatus(422);
    $this->postJson("/light/{$this->id}/reglage", ['enabled' => true])->assertOk();
    expect($this->cam->fresh()->light)->toBe(['enabled' => true]);
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    expect($sync[2]['cameras'][0]['light'])->toBe(['enabled' => true]);
    $this->postJson("/light/{$this->id}/reglage", ['enabled' => false])->assertOk();
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    expect($sync[2]['cameras'][0]['light'])->toBe(['enabled' => false])->and(DB::table('audit_log')->where('action', 'light_setting')->count())->toBe(2);
    $this->get('/cameras')->assertOk()->assertSee('Lumière et sirène (Tapo)');
});

it('messages : suspension et désactivation expliqués sans détail technique', function () {
    ($this->as)($this->user);
    foreach (['locked' => 'demi-heure', 'disabled' => 'pas activé'] as $code => $word) {
        $this->core->replies['POST /light'] = [502, ['ok' => false, 'code' => $code]];
        expect($this->postJson("/light/{$this->id}/lumiere", ['on' => true])->assertStatus(502)->json('message'))->toContain($word);
    }
});
