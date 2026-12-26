<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrnp'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->alice = User::create(['login' => 'alice', 'name' => 'alice', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    $this->bob = User::create(['login' => 'bob', 'name' => 'bob', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    $this->c1 = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->c2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    DB::table('camera_user')->insert(['camera_id' => $this->c1->id, 'user_id' => $this->alice->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
    $this->ok = ['enabled' => true, 'with_image' => false, 'quiet_start' => null, 'quiet_end' => null, 'rules' => []];
});

it('page Notifications : caméras autorisées seulement, jamais l\'adresse d\'un appareil ni de secret', function () {
    DB::table('push_subscriptions')->insert(['user_id' => $this->alice->id, 'endpoint_hash' => 'h1', 'endpoint' => 'https://fcm.googleapis.com/fcm/send/SECRETENDPOINT', 'p256dh' => str_repeat('a', 87), 'auth' => 'v2:k1:chiffre', 'label' => 'Chrome sur Android']);
    DB::table('push_subscriptions')->insert(['user_id' => $this->bob->id, 'endpoint_hash' => 'h2', 'endpoint' => 'https://fcm.googleapis.com/fcm/send/AUTRE', 'p256dh' => str_repeat('a', 87), 'auth' => 'v2:k1:chiffre', 'label' => 'Firefox sur Linux']);
    ($this->as)($this->alice);
    $html = $this->get('/notifications')->assertOk()->getContent();
    expect($html)->toContain('Chrome sur Android')->not->toContain('Firefox sur Linux')->not->toContain('SECRETENDPOINT')->not->toContain('AUTRE')->not->toContain('v2:k1:')->not->toContain('Jardin');
    expect(preg_match('/<script(?![^>]*\bsrc=)/', $html))->toBe(0)->and($html)->toContain('id="n_ios"');
    preg_match_all('/\$\(\'([A-Za-z0-9_]+)\'\)/', file_get_contents(public_path('js/notifications.js')), $m);
    expect(array_values(array_filter(array_unique($m[1]), fn ($id) => ! str_contains($html, 'id="'.$id.'"'))))->toBe([]);
    auth()->logout();
    $this->flushSession();
    $this->get('/notifications')->assertRedirect('/connexion');
});

it('préférences : enregistrées, règles limitées aux caméras visibles, validation stricte', function () {
    ($this->as)($this->alice);
    $body = ['enabled' => true, 'with_image' => true, 'quiet_start' => '22:00', 'quiet_end' => '07:00', 'rules' => [(string) $this->c1->id => ['person', 'vehicle'], (string) $this->c2->id => ['motion']]];
    $this->postJson('/notifications/reglages', $body)->assertOk();
    $r = DB::table('notification_prefs')->where('user_id', $this->alice->id)->first();
    expect((bool) $r->with_image)->toBeTrue()->and($r->quiet_start)->toBe('22:00')->and(json_decode($r->rules, true))->toBe([$this->c1->id => ['person', 'vehicle']]);     // caméra 2 : non visible → ignorée
    $page = $this->get('/notifications')->getContent();
    expect($page)->toContain('quiet_start');
    foreach ([['quiet_start' => '25:00'], ['quiet_start' => '22:00', 'quiet_end' => null], ['quiet_start' => null, 'quiet_end' => '07:00'], ['with_image' => 'peut-être'], ['rules' => [(string) $this->c1->id => ['ovni']]], ['rules' => 'x'], ['rules' => [(string) $this->c1->id => 'person']]] as $bad) {
        $this->postJson('/notifications/reglages', array_merge($body, $bad))->assertStatus(422);
    }
    $this->postJson('/notifications/reglages', ['enabled' => true])->assertStatus(422);
    $this->postJson('/notifications/reglages', array_merge($this->ok, ['rules' => [(string) $this->c1->id => []]]))->assertOk();          // aucun type : permis
});

it('préférences : une personne ne modifie que les siennes', function () {
    ($this->as)($this->alice);
    $this->postJson('/notifications/reglages', array_merge($this->ok, ['with_image' => true]))->assertOk();
    ($this->as)($this->bob);
    $this->postJson('/notifications/reglages', array_merge($this->ok, ['enabled' => false]))->assertOk();
    expect((bool) DB::table('notification_prefs')->where('user_id', $this->alice->id)->value('with_image'))->toBeTrue()->and((bool) DB::table('notification_prefs')->where('user_id', $this->alice->id)->value('enabled'))->toBeTrue();
    $this->postJson('/notifications/reglages', $this->ok)->assertOk();
    expect((bool) DB::table('notification_prefs')->where('user_id', $this->bob->id)->value('enabled'))->toBeTrue();
});

it('pause temporaire : 1 h, 8 h, jusqu\'à demain 7 h (heure locale), annulation', function () {
    ($this->as)($this->alice);
    \Carbon\CarbonImmutable::setTestNow('2026-12-26 20:00:00');
    $this->postJson('/notifications/pause', ['for' => '1h'])->assertOk()->assertJsonPath('until', '2026-12-26T21:00:00Z');
    $this->postJson('/notifications/pause', ['for' => '8h'])->assertOk()->assertJsonPath('until', '2026-12-27T04:00:00Z');
    $this->postJson('/notifications/pause', ['for' => 'tomorrow'])->assertOk()->assertJsonPath('until', '2026-12-27T06:00:00Z');                // 07:00 à Paris le lendemain
    expect(DB::table('notification_prefs')->where('user_id', $this->alice->id)->value('paused_until'))->toBe('2026-12-27 06:00:00');
    $this->postJson('/notifications/pause', ['for' => 'cancel'])->assertOk()->assertJsonPath('until', null);
    expect(DB::table('notification_prefs')->where('user_id', $this->alice->id)->value('paused_until'))->toBeNull();
    $this->postJson('/notifications/pause', ['for' => 'toujours'])->assertStatus(422);
    \Carbon\CarbonImmutable::setTestNow();
});

it('après connexion, on arrive sur la page demandée (lien d\'une notification)', function () {
    $dir = new FakeDirectory;
    app()->instance(\App\Support\Directory\Directory::class, $dir);
    $this->get('/lecture?camera=1&t=2026-12-26T14%3A42%3A00Z')->assertRedirect('/connexion');
    $local = User::create(['login' => 'secours', 'name' => 'secours', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $local->setTotpSecret($secret = \App\Support\Totp::generateSecret());
    $this->post('/connexion', ['login' => 'secours', 'password' => 'un-mot-de-passe-long'])->assertRedirect('/connexion/code');
    $this->post('/connexion/code', ['code' => \App\Support\Totp::code($secret)])->assertRedirect('/lecture?camera=1&t=2026-12-26T14%3A42%3A00Z');
});

it('service worker : essais automatiques (node)', function () {
    $node = trim((string) shell_exec('command -v node'));
    if ($node === '') {
        $this->markTestSkipped('node absent');
    }
    exec(escapeshellarg($node).' '.escapeshellarg(base_path('../tools/sw-test/run.js')).' 2>&1', $out, $code);
    expect($code)->toBe(0, implode("\n", $out))->and(implode("\n", $out))->toContain('Tout est vert');
});
