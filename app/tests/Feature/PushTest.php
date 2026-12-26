<?php

use App\Jobs\SendPush;
use App\Models\User;
use App\Support\Push\PushEndpoint;
use App\Support\Push\PushResult;
use App\Support\Push\Subscriptions;
use App\Support\Push\Vapid;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrpush'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->alice = User::create(['login' => 'alice', 'name' => 'alice', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    $this->bob = User::create(['login' => 'bob', 'name' => 'bob', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
    $this->gw = new FakePushGateway;
    app()->instance(\App\Support\Push\PushGateway::class, $this->gw);
    $this->key = fn () => rtrim(strtr(base64_encode(random_bytes(65)), '+/', '-_'), '=');
    $this->sub = fn (string $ep = null) => ['endpoint' => $ep ?? 'https://fcm.googleapis.com/fcm/send/'.bin2hex(random_bytes(20)), 'keys' => ['p256dh' => ($this->key)(), 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]];
});

it('clé VAPID : créée au premier usage, publique accessible sans session, privée chiffrée et jamais exposée', function () {
    $r = $this->getJson('/push/cle')->assertOk();
    expect($r->json('key'))->toMatch('/^[A-Za-z0-9_-]{87}$/')->and($r->headers->get('Cache-Control'))->toContain('no-store');
    expect($this->getJson('/push/cle')->json('key'))->toBe($r->json('key'));                                  // stable
    $raw = DB::table('settings')->where('key', 'push_vapid_private')->first();
    expect($raw->is_secret)->toBe(1)->and($raw->value)->toStartWith('v2:k1:')->and(Settings::get('push_vapid_private'))->toMatch('/^[A-Za-z0-9_-]{43}$/');
    expect($r->getContent())->not->toContain(Settings::get('push_vapid_private'));
});

it('adresses de notification : seuls les services connus, en HTTPS (pas d\'IP, d\'identifiants, de port, de réseau interne)', function (string $url, bool $ok) {
    expect(PushEndpoint::valid($url))->toBe($ok);
})->with([
    ['https://fcm.googleapis.com/fcm/send/abc', true], ['https://updates.push.services.mozilla.com/wpush/v2/abc', true], ['https://web.push.apple.com/QAbc', true],
    ['https://wns2-par02p.notify.windows.com/w/?token=abc', true], ['https://android.googleapis.com/gcm/send/abc', true],
    ['http://fcm.googleapis.com/x', false], ['https://127.0.0.1/x', false], ['https://192.168.1.10/x', false], ['https://[::1]/x', false], ['https://localhost/x', false],
    ['https://evil.example.com/x', false], ['https://fcm.googleapis.com.evil.com/x', false], ['https://evilfcm.googleapis.com.evil.net/x', false], ['https://notfcm.googleapis.comx/x', false],
    ['https://user:pw@fcm.googleapis.com/x', false], ['https://fcm.googleapis.com:8443/x', false], ['https://fcm.googleapis.com/x#frag', false], ["https://fcm.googleapis.com/x\r\nHost: evil", false],
    ['https://metadata.google.internal/x', false], ['ftp://fcm.googleapis.com/x', false], ['', false], ['https://fcm.googleapis.com/'.str_repeat('a', 800), false],
]);

it('abonnement : enregistré, secret chiffré, adresse jamais renvoyée, plafonné à 10 appareils, une adresse = une personne', function () {
    ($this->as)($this->alice);
    $s = ($this->sub)();
    $id = $this->postJson('/push/abonnement', $s)->assertOk()->json('id');
    $row = DB::table('push_subscriptions')->where('id', $id)->first();
    expect($row->user_id)->toBe($this->alice->id)->and($row->auth)->toStartWith('v2:k1:')->not->toContain($s['keys']['auth'])->and($row->endpoint_hash)->toBe(hash('sha256', $s['endpoint']))->and($row->label)->toBeString();
    expect(Subscriptions::plain($id))->toBe(['endpoint' => $s['endpoint'], 'p256dh' => $s['keys']['p256dh'], 'auth' => $s['keys']['auth']]);
    expect(DB::table('notification_prefs')->where('user_id', $this->alice->id)->exists())->toBeTrue();
    $this->postJson('/push/abonnement', $s)->assertOk()->assertJsonPath('id', $id);                                  // idempotent
    expect(DB::table('push_subscriptions')->count())->toBe(1);
    ($this->as)($this->bob);                                                                                           // la même adresse présentée par une autre personne : reprise
    $this->postJson('/push/abonnement', $s)->assertOk();
    expect(DB::table('push_subscriptions')->count())->toBe(1)->and(DB::table('push_subscriptions')->value('user_id'))->toBe($this->bob->id);
    for ($i = 0; $i < 12; $i++) {
        $this->postJson('/push/abonnement', ($this->sub)())->assertOk();
    }
    expect(DB::table('push_subscriptions')->where('user_id', $this->bob->id)->count())->toBe(10);
});

it('abonnement : refuse les adresses hors liste et les clés mal formées', function (array $over) {
    ($this->as)($this->alice);
    $s = ($this->sub)();
    $bad = array_replace_recursive($s, $over);
    $this->postJson('/push/abonnement', $bad)->assertStatus(422);
    expect(DB::table('push_subscriptions')->count())->toBe(0);
})->with([
    [['endpoint' => 'https://192.168.1.5/x']], [['endpoint' => 'https://evil.example.com/x']], [['endpoint' => 'http://fcm.googleapis.com/x']],
    [['keys' => ['p256dh' => 'court']]], [['keys' => ['auth' => 'x']]], [['keys' => ['p256dh' => str_repeat('é', 85)]]], [['keys' => ['auth' => str_repeat('a', 30)]]], [['expirationTime' => 'demain']],
]);

it('abonnement : session obligatoire ; désabonnement et retrait limités à ses propres appareils', function () {
    $this->postJson('/push/abonnement', ($this->sub)())->assertStatus(401);
    $this->postJson('/push/test')->assertStatus(401);
    ($this->as)($this->alice);
    $s = ($this->sub)();
    $id = $this->postJson('/push/abonnement', $s)->json('id');
    ($this->as)($this->bob);
    $this->postJson('/push/desabonnement', ['endpoint' => $s['endpoint']])->assertOk()->assertJsonPath('removed', 0);
    $this->postJson("/push/appareils/$id/retirer")->assertNotFound();
    expect(DB::table('push_subscriptions')->count())->toBe(1);
    ($this->as)($this->alice);
    $this->postJson('/push/desabonnement', ['endpoint' => $s['endpoint']])->assertOk()->assertJsonPath('removed', 1);
});

it('renouvellement (service worker, sans session) : exige l\'ancienne adresse ET son secret', function () {
    ($this->as)($this->alice);
    $old = ($this->sub)();
    $this->postJson('/push/abonnement', $old)->assertOk();
    $this->flushSession();
    $new = ($this->sub)();
    $body = ['old_endpoint' => $old['endpoint'], 'old_auth' => $old['keys']['auth'], 'subscription' => $new];
    foreach ([['old_auth' => 'x'.$old['keys']['auth']], ['old_endpoint' => 'https://fcm.googleapis.com/fcm/send/inconnue'], ['old_auth' => null]] as $bad) {
        $this->postJson('/push/renouveler', array_merge($body, $bad))->assertStatus(in_array(array_keys($bad)[0], ['old_auth', 'old_endpoint'], true) && $bad !== ['old_auth' => null] ? 404 : 422);
    }
    expect(DB::table('push_subscriptions')->value('endpoint'))->toBe($old['endpoint']);                              // rien n'a changé
    $this->postJson('/push/renouveler', array_merge($body, ['subscription' => ['endpoint' => 'https://evil.example.com/x'] + $new]))->assertStatus(422);
    $this->postJson('/push/renouveler', $body)->assertOk();
    $r = DB::table('push_subscriptions')->first();
    expect(DB::table('push_subscriptions')->count())->toBe(1)->and($r->endpoint)->toBe($new['endpoint'])->and($r->user_id)->toBe($this->alice->id)->and(Subscriptions::plain($r->id)['auth'])->toBe($new['keys']['auth']);
    $this->postJson('/push/renouveler', $body)->assertStatus(404);                                                    // l'ancien n'existe plus : pas de rejeu
    expect(DB::table('audit_log')->where('action', 'push_renewed')->count())->toBe(1);
});

it('renouvellement : refusé pour un compte désactivé', function () {
    ($this->as)($this->alice);
    $old = ($this->sub)();
    $this->postJson('/push/abonnement', $old)->assertOk();
    $this->alice->forceFill(['disabled_at' => now()])->save();
    $this->flushSession();
    $this->postJson('/push/renouveler', ['old_endpoint' => $old['endpoint'], 'old_auth' => $old['keys']['auth'], 'subscription' => ($this->sub)()])->assertStatus(404);
});

it('test : met un envoi en file par appareil de la personne, jamais ceux des autres', function () {
    Queue::fake();
    ($this->as)($this->alice);
    $this->postJson('/push/test')->assertStatus(422);                                                                  // aucun appareil
    $this->postJson('/push/abonnement', ($this->sub)());
    $this->postJson('/push/abonnement', ($this->sub)());
    ($this->as)($this->bob);
    $this->postJson('/push/abonnement', ($this->sub)());
    ($this->as)($this->alice);
    $this->postJson('/push/test')->assertOk()->assertJsonPath('devices', 2);
    Queue::assertPushed(SendPush::class, 2);
    Queue::assertPushed(SendPush::class, fn ($j) => $j->payload['tag'] === 'test' && $j->payload['url'] === '/notifications' && DB::table('push_subscriptions')->where('id', $j->subscriptionId)->value('user_id') === $this->alice->id);
});

it('envoi : succès, abonnement expiré supprimé, refus définitif sans réessai, panne réessayée', function () {
    ($this->as)($this->alice);
    $id = $this->postJson('/push/abonnement', ($this->sub)())->json('id');
    $payload = ['title' => 'Portail', 'body' => 'Mouvement', 'tag' => 'cam-1', 'url' => '/lecture?camera=1'];
    (new SendPush($id, $payload))->handle($this->gw);
    expect($this->gw->sent)->toHaveCount(1)->and($this->gw->sent[0]['topic'])->toBe('cam-1')->and($this->gw->sent[0]['ttl'])->toBe(300)->and($this->gw->sent[0]['payload']['title'])->toBe('Portail');
    expect(DB::table('push_subscriptions')->where('id', $id)->value('last_success_at'))->not->toBeNull();
    DB::table('push_subscriptions')->where('id', $id)->update(['failures' => 2]);
    $this->gw->script = [new PushResult(false, 503, false, 'indisponible')];
    expect(fn () => (new SendPush($id, $payload))->handle($this->gw))->toThrow(RuntimeException::class);              // sera réessayé par la file
    expect(DB::table('push_subscriptions')->where('id', $id)->value('failures'))->toBe(3);
    $this->gw->script = [new PushResult(false, 401, false, 'vapid')];
    $job = new SendPush($id, $payload);
    $job->handle($this->gw);                                                                                           // refus définitif : pas d'exception (donc pas de réessai)
    $this->gw->script = [new PushResult(true, 201, false)];
    (new SendPush($id, $payload))->handle($this->gw);
    expect(DB::table('push_subscriptions')->where('id', $id)->value('failures'))->toBe(0);
    foreach ([410, 404] as $code) {                                                                                   // service : « abonnement disparu »
        $id2 = DB::table('push_subscriptions')->insertGetId(['user_id' => $this->alice->id, 'endpoint_hash' => hash('sha256', "x$code"), 'endpoint' => 'https://fcm.googleapis.com/x'.$code, 'p256dh' => str_repeat('a', 87),
            'auth' => \App\Support\Crypto::fromConfig()->encrypt(str_repeat('b', 22), 'push_subscriptions.auth.'.hash('sha256', "x$code")), 'label' => 'x']);
        $this->gw->script = [new PushResult(false, $code, $code === 410, 'gone')];
        (new SendPush($id2, $payload))->handle($this->gw);
        expect(DB::table('push_subscriptions')->where('id', $id2)->exists())->toBeFalse();
    }
    (new SendPush(99999, $payload))->handle($this->gw);                                                                // abonnement inconnu : sans effet
});

it('manifeste, page hors ligne et icônes : valides', function () {
    $m = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, 512, JSON_THROW_ON_ERROR);
    expect($m['display'])->toBe('standalone')->and($m['start_url'])->toBe('/')->and($m['scope'])->toBe('/')->and($m['lang'])->toBe('fr')->and($m['name'])->not->toBeEmpty();
    $purposes = [];
    foreach ($m['icons'] as $i) {
        [$w, $h] = getimagesize(public_path(ltrim($i['src'], '/')));
        expect($i['sizes'])->toBe("{$w}x{$h}")->and($w)->toBe($h)->and($w)->toBeGreaterThanOrEqual(192);
        $purposes[] = $i['purpose'];
    }
    expect($purposes)->toContain('any')->toContain('maskable');
    expect(getimagesize(public_path('icons/apple-touch-icon.png'))[0])->toBe(180)->and(is_file(public_path('icons/badge-96.png')))->toBeTrue();
    expect(file_get_contents(public_path('offline.html')))->not->toContain('<script')->not->toContain('csrf');           // page générique : aucune donnée
});

it('toutes les pages référencent manifeste, icône et script PWA', function () {
    expect($this->get('/connexion')->getContent())->toContain('data-auth="0"');
    ($this->as)($this->alice);
    $html = $this->get('/compte')->assertOk()->getContent();
    expect($html)->toContain('rel="manifest" href="/manifest.webmanifest"')->toContain('apple-touch-icon')->toContain('name="theme-color"')->toMatch('#src="/js/pwa\.js\?v=\d+"#')->toContain('data-auth="1"');
});
