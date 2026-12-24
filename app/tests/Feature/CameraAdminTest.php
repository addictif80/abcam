<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\CoreClient;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

class FakeCore extends CoreClient
{
    public array $calls = [];

    public array $replies = [];

    public bool $down = false;

    public function __construct()
    {
        parent::__construct('/nonexistent');
    }

    public function request(string $method, string $path, ?array $body = null, int $timeout = 20): array
    {
        if ($this->down) {
            throw new \App\Support\CoreUnavailable('down');
        }
        $this->calls[] = [$method, $path, $body];
        foreach ($this->replies as $prefix => $reply) {
            if (str_starts_with($method.' '.$path, $prefix)) {
                return $reply;
            }
        }

        return [200, ['added' => 0]];
    }
}

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrcamadm'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Settings::set('scan_subnets', json_encode(['192.168.1.0/24']));
    $this->core = new FakeCore;
    app()->instance(CoreClient::class, $this->core);
    $mk = fn ($l, $r) => User::create(['login' => $l, 'name' => $l, 'role' => $r, 'password' => 'un-mot-de-passe-long']);
    $this->admin = $mk('admin', 'admin');
    $this->viewer = $mk('viewer', 'viewer');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
});

it('réserve la gestion des caméras aux administrateurs', function () {
    $this->get('/cameras')->assertRedirect('/connexion');
    ($this->as)($this->viewer);
    $this->get('/cameras')->assertForbidden();
    $this->postJson('/cameras/scan')->assertForbidden();
    $this->postJson('/cameras/probe', ['ip' => '192.168.1.21', 'username' => 'a', 'password' => 'b'])->assertForbidden();
    $this->postJson('/cameras', ['items' => [['name' => 'x', 'ip' => '192.168.1.21', 'username' => 'a', 'password' => 'b']]])->assertForbidden();
    expect($this->core->calls)->toBeEmpty();
    expect(Camera::count())->toBe(0);
});

it('lance une recherche sur les seuls sous-réseaux de l\'administrateur', function () {
    ($this->as)($this->admin);
    $this->core->replies['POST /scan'] = [202, ['job_id' => str_repeat('a', 32)]];
    $this->postJson('/cameras/scan')->assertStatus(202)->assertJson(['job_id' => str_repeat('a', 32)]);
    expect($this->core->calls[0])->toBe(['POST', '/scan', ['subnets' => ['192.168.1.0/24']]]);
});

it('annote les résultats : déjà ajoutée, adresse modifiée, sans champ superflu', function () {
    ($this->as)($this->admin);
    $cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'mac' => 'aa:bb:cc:00:11:22', 'credentials' => 'x']);
    $this->core->replies['GET /scan/'] = [200, ['state' => 'done', 'progress' => 100, 'results' => [
        ['ip' => '192.168.1.21', 'mac' => 'aa:bb:cc:00:11:22', 'onvif' => true, 'rtsp' => true, 'onvif_port' => 2020, 'hint_model' => 'C520WS', 'hint_name' => null, 'secret' => 'x'],
        ['ip' => '192.168.1.77', 'mac' => 'aa:bb:cc:00:11:22', 'onvif' => true, 'rtsp' => true, 'onvif_port' => 2020, 'hint_model' => null, 'hint_name' => null],
        ['ip' => '192.168.1.30', 'mac' => null, 'onvif' => false, 'rtsp' => true, 'onvif_port' => 2020, 'hint_model' => null, 'hint_name' => null],
    ]]];
    $r = $this->getJson('/cameras/scan/'.str_repeat('b', 32))->assertOk()->json('results');
    expect($r[0]['already'])->toBeTrue()->and($r[0]['ip_changed'])->toBeFalse()->and(array_key_exists('secret', $r[0]))->toBeFalse();
    expect($r[1]['already'])->toBeTrue()->and($r[1]['ip_changed'])->toBeTrue()->and($r[1]['camera_id'])->toBe($cam->id);
    expect($r[2]['already'])->toBeFalse();
    $this->getJson('/cameras/scan/../etc')->assertNotFound();
    $this->getJson('/cameras/scan/xyz')->assertNotFound();
});

it('refuse sonde et aperçu hors des sous-réseaux autorisés', function () {
    ($this->as)($this->admin);
    $this->postJson('/cameras/probe', ['ip' => '192.168.9.9', 'username' => 'a', 'password' => 'b'])->assertStatus(422);
    $this->postJson('/cameras/probe', ['ip' => '8.8.8.8', 'username' => 'a', 'password' => 'b'])->assertStatus(422);
    $this->postJson('/cameras/snapshot', ['ip' => '127.0.0.1', 'username' => 'a', 'password' => 'b'])->assertStatus(422);
    $this->postJson('/cameras/probe', ['ip' => '192.168.1.21', 'username' => 'a', 'password' => 'b', 'main_path' => '../x'])->assertStatus(422);
    expect($this->core->calls)->toBeEmpty();
});

it('ajoute en lot, chiffre, synchronise et détaille les refus', function () {
    ($this->as)($this->admin);
    $items = [
        ['name' => 'Entrée', 'ip' => '192.168.1.21', 'mac' => 'AA:BB:CC:00:11:22', 'model' => 'C520WS', 'username' => 'cam', 'password' => 'p@ss'],
        ['name' => 'Jardin', 'ip' => '192.168.1.22', 'username' => 'cam', 'password' => 'p@ss'],
        ['name' => 'Dehors', 'ip' => '8.8.8.8', 'username' => 'cam', 'password' => 'p@ss'],
        ['name' => 'Doublon', 'ip' => '192.168.1.21', 'username' => 'cam', 'password' => 'p@ss'],
        ['name' => '', 'ip' => '192.168.1.23', 'username' => 'cam', 'password' => 'p@ss'],
    ];
    $res = $this->postJson('/cameras', ['items' => $items])->assertOk()->json();
    expect(array_column($res['results'], 'ok'))->toBe([true, true, false, false, false]);
    expect(Camera::count())->toBe(2);
    $c = Camera::where('ip', '192.168.1.21')->first();
    expect($c->mac)->toBe('aa:bb:cc:00:11:22');
    expect(DB::table('cameras')->where('id', $c->id)->value('credentials'))->not->toContain('p@ss');
    expect($c->credentialsPlain())->toBe(['u' => 'cam', 'p' => 'p@ss']);
    [$m, $path, $body] = end($this->core->calls);
    expect([$m, $path])->toBe(['POST', '/sync'])->and(count($body['cameras']))->toBe(2)->and($body['cameras'][0]['password'])->toBe('p@ss');
    expect(json_encode($res))->not->toContain('p@ss');
    expect(DB::table('audit_log')->where('action', 'camera_added')->count())->toBe(2);
    expect(json_encode(DB::table('audit_log')->get()))->not->toContain('p@ss');
});

it('enregistre même si nvr-core est injoignable (synchro différée)', function () {
    ($this->as)($this->admin);
    $this->core->down = true;
    $r = $this->postJson('/cameras', ['items' => [['name' => 'A', 'ip' => '192.168.1.21', 'username' => 'u', 'password' => 'p']]])->assertOk()->json();
    expect($r['results'][0]['ok'])->toBeTrue()->and($r['sync'])->toBe('différée');
    $this->postJson('/cameras/scan')->assertStatus(503)->assertJsonFragment(['error' => 'Le service de caméras (nvr-core) est injoignable.']);
});

it('supprime une caméra et met à jour l\'adresse par MAC', function () {
    ($this->as)($this->admin);
    $c = Camera::create(['name' => 'A', 'ip' => '192.168.1.21', 'mac' => 'aa:bb:cc:00:11:22', 'credentials' => 'x']);
    $c->setCredentials('u', 'p');
    $this->postJson("/cameras/{$c->id}/ip", ['ip' => '8.8.8.8'])->assertStatus(422);
    $this->postJson("/cameras/{$c->id}/ip", ['ip' => '192.168.1.50'])->assertOk();
    expect($c->fresh()->ip)->toBe('192.168.1.50');
    $this->postJson("/cameras/{$c->id}/supprimer")->assertOk();
    expect(Camera::count())->toBe(0);
});

it('l\'instantané est servi sans cache', function () {
    ($this->as)($this->admin);
    $this->core->replies['POST /snapshot'] = [200, ['jpeg_b64' => base64_encode("\xff\xd8\xff")]];
    $r = $this->postJson('/cameras/snapshot', ['ip' => '192.168.1.21', 'username' => 'a', 'password' => 'b'])->assertOk();
    expect($r->headers->get('Content-Type'))->toBe('image/jpeg')->and($r->headers->get('Cache-Control'))->toContain('no-store');
});

it('la page ne contient aucun script en ligne ni identifiant', function () {
    ($this->as)($this->admin);
    $c = Camera::create(['name' => 'A', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $c->setCredentials('compte-secret', 'mdp-secret');
    $html = $this->get('/cameras')->assertOk()->getContent();
    expect($html)->toContain('src="/js/cameras.js"')->not->toContain('secret');
    expect(preg_match('/<script(?![^>]*\bsrc=)/', $html))->toBe(0);
});
