<?php

use App\Jobs\SendPush;
use App\Models\Camera;
use App\Models\User;
use App\Support\HouseMode;
use App\Support\Push\Notifier;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrnt'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Queue::fake();
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $mk = fn ($l, $role = 'user') => User::create(['login' => $l, 'name' => $l, 'role' => $role, 'password' => 'un-mot-de-passe-long']);
    $this->alice = $mk('alice'); $this->bob = $mk('bob'); $this->carol = $mk('carol', 'viewer');
    $this->c1 = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->c2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    $grant = fn ($u, $cam) => DB::table('camera_user')->insert(['camera_id' => $cam->id, 'user_id' => $u->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    $grant($this->alice, $this->c1); $grant($this->bob, $this->c2); $grant($this->carol, $this->c1);
    $this->dev = fn (User $u, int $n = 1) => collect(range(1, $n))->map(fn ($i) => DB::table('push_subscriptions')->insertGetId(['user_id' => $u->id, 'endpoint_hash' => hash('sha256', $u->login.$i.random_int(0, 99999)), 'endpoint' => 'https://fcm.googleapis.com/x'.$u->id.$i,
        'p256dh' => str_repeat('a', 87), 'auth' => 'x', 'label' => 'Chrome sur Android']))->all();
    ($this->dev)($this->alice); ($this->dev)($this->bob); ($this->dev)($this->carol);
    $this->event = fn (int $cam, string $type = 'motion', ?string $at = null, ?string $image = null) => (object) ['id' => DB::table('events')->insertGetId(['camera_id' => $cam, 'started_at' => $at ?? now('UTC')->format('Y-m-d H:i:s'), 'type' => $type, 'source' => 'motion', 'image_path' => $image]),
        'camera_id' => $cam, 'started_at' => $at ?? now('UTC')->format('Y-m-d H:i:s'), 'type' => $type, 'image_path' => $image];
    $this->notifier = new Notifier;
    $this->jobs = fn () => Queue::pushed(SendPush::class);
    $this->owner = fn ($job) => DB::table('push_subscriptions')->where('id', $job->subscriptionId)->value('user_id');
    $this->prefs = fn (User $u, array $v) => DB::table('notification_prefs')->updateOrInsert(['user_id' => $u->id], $v);
});

it('notifie les personnes qui voient la caméra, avec le bon contenu et le lien vers l\'instant de l\'événement', function () {
    $e = ($this->event)($this->c1->id, 'person', '2026-12-26 14:42:05');
    CarbonImmutable::setTestNow('2026-12-26 14:42:07');
    expect($this->notifier->handle($e))->toBe(2);                                                     // alice et carol (lecteur) voient « Portail » ; bob non
    $jobs = ($this->jobs)();
    expect($jobs)->toHaveCount(2)->and($jobs->map(fn ($j) => ($this->owner)($j))->sort()->values()->all())->toBe([$this->alice->id, $this->carol->id]);
    $p = $jobs->first()->payload;
    expect($p['title'])->toBe('Portail')->and($p['body'])->toBe('Personne détectée · 15:42')->and($p['tag'])->toBe('cam-'.$this->c1->id)->and($p['url'])->toBe('/lecture?camera='.$this->c1->id.'&t=2026-12-26T14%3A42%3A00Z')
        ->and($p['ts'])->toBe(CarbonImmutable::parse('2026-12-26 14:42:05', 'UTC')->getTimestamp())->and($p['event'])->toBe($e->id)->and($p)->not->toHaveKey('image');
    expect(DB::table('notification_log')->where('outcome', 'queued')->count())->toBe(2);
    CarbonImmutable::setTestNow();
});

it('un appareil = un envoi ; plusieurs appareils = plusieurs envois', function () {
    ($this->dev)($this->alice, 2);
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(4);                          // alice 3 appareils + carol 1
});

it('types choisis par caméra : seul ce qui est coché est notifié', function () {
    ($this->prefs)($this->alice, ['enabled' => true, 'rules' => json_encode([$this->c1->id => ['person', 'vehicle']])]);
    $this->notifier->handle(($this->event)($this->c1->id, 'motion'));
    expect(($this->jobs)()->map(fn ($j) => ($this->owner)($j))->all())->toBe([$this->carol->id]);         // alice : « mouvement » non coché
    Queue::fake();
    DB::table('notification_state')->delete();                                                            // (fenêtre anti-rafale ouverte par la première)
    $this->notifier->handle(($this->event)($this->c1->id, 'person'));
    expect(($this->jobs)()->map(fn ($j) => ($this->owner)($j))->sort()->values()->all())->toBe([$this->alice->id, $this->carol->id]);
    Queue::fake();
    ($this->prefs)($this->alice, ['enabled' => true, 'rules' => json_encode([$this->c1->id => []])]);   // aucun type : rien de cette caméra
    DB::table('notification_state')->delete();
    $this->notifier->handle(($this->event)($this->c1->id, 'person'));
    expect(($this->jobs)()->map(fn ($j) => ($this->owner)($j))->all())->toBe([$this->carol->id]);
});

it('désactivé, en pause, heures calmes, compte désactivé, accès retiré : aucune notification', function () {
    ($this->prefs)($this->alice, ['enabled' => false]);
    ($this->prefs)($this->carol, ['enabled' => true, 'paused_until' => now('UTC')->addHour()->format('Y-m-d H:i:s')]);
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(0);
    expect(DB::table('notification_log')->where('user_id', $this->carol->id)->value('outcome'))->toBe('skipped:paused');
    ($this->prefs)($this->carol, ['enabled' => true, 'paused_until' => now('UTC')->subMinute()->format('Y-m-d H:i:s')]);        // pause échue
    ($this->prefs)($this->alice, ['enabled' => true]);
    $this->alice->forceFill(['disabled_at' => now()])->save();
    DB::table('notification_state')->delete();
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(1);                           // seule carol
    $this->alice->forceFill(['disabled_at' => null])->save();
    DB::table('camera_user')->where('user_id', $this->carol->id)->delete();                            // droit retiré à l'instant
    DB::table('notification_state')->delete();
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(1);                           // seule alice
});

it('heures calmes (dont celles qui traversent minuit), heure locale du serveur', function (string $nowUtc, string $start, string $end, bool $quiet) {
    CarbonImmutable::setTestNow($nowUtc);                                                              // décembre : Paris = UTC + 1
    ($this->prefs)($this->alice, ['enabled' => true, 'quiet_start' => $start, 'quiet_end' => $end]);
    DB::table('camera_user')->where('user_id', $this->carol->id)->delete();
    $n = $this->notifier->handle(($this->event)($this->c1->id, 'motion', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')));
    expect($n)->toBe($quiet ? 0 : 1);
    CarbonImmutable::setTestNow();
})->with([
    ['2026-12-26 22:30:00', '22:00', '07:00', true],     // 23:30 à Paris, dans 22:00 → 07:00
    ['2026-12-26 05:30:00', '22:00', '07:00', true],     // 06:30 à Paris
    ['2026-12-26 06:30:00', '22:00', '07:00', false],    // 07:30 à Paris : fini
    ['2026-12-26 12:00:00', '22:00', '07:00', false],
    ['2026-12-26 12:30:00', '13:00', '14:00', true],     // plage sans passage de minuit
    ['2026-12-26 12:30:00', '13:30', '13:30', false],    // début = fin : aucune plage
]);

it('anti-rafale : la première détection part, les suivantes sont comptées puis résumées en UNE notification', function () {
    DB::table('camera_user')->where('user_id', $this->carol->id)->delete();
    CarbonImmutable::setTestNow('2026-12-26 10:00:00');
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(1);
    for ($i = 0; $i < 3; $i++) {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(10));
        expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(0);                      // dans la fenêtre
    }
    expect(DB::table('notification_state')->first()->suppressed)->toBe(3);
    expect($this->notifier->flushSummaries())->toBe(0);                                                  // fenêtre encore ouverte
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(31));
    expect($this->notifier->flushSummaries())->toBe(1);
    $p = ($this->jobs)()->last()->payload;
    expect($p['body'])->toBe('3 autres détections sur cette caméra')->and($p['tag'])->toBe('cam-'.$this->c1->id);       // même étiquette : remplace l'alerte précédente
    expect(DB::table('notification_state')->first()->suppressed)->toBe(0);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(30));
    expect($this->notifier->flushSummaries())->toBe(0);                                                  // rien de nouveau : pas de résumé vide
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));                                    // calme revenu : nouvelle alerte immédiate
    expect($this->notifier->handle(($this->event)($this->c1->id, 'motion', CarbonImmutable::now()->format('Y-m-d H:i:s'))))->toBe(1);
    expect(DB::table('notification_log')->where('outcome', 'skipped:grouped')->count())->toBe(3);
    CarbonImmutable::setTestNow();
});

it('anti-rafale : un événement qui arrive juste après la fin de la fenêtre ne fait pas perdre le compte des précédents', function () {
    DB::table('camera_user')->where('user_id', $this->carol->id)->delete();
    CarbonImmutable::setTestNow('2026-12-26 10:00:00');
    $this->notifier->handle(($this->event)($this->c1->id));
    for ($i = 0; $i < 2; $i++) {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(20));
        $this->notifier->handle(($this->event)($this->c1->id));
    }
    CarbonImmutable::setTestNow('2026-12-26 10:01:05');                                               // fenêtre échue, résumé pas encore parti
    $this->notifier->handle(($this->event)($this->c1->id, 'motion', '2026-12-26 10:01:05'));
    expect(($this->jobs)()->last()->payload['body'])->toEndWith('(+2 avant)');
    expect($this->notifier->flushSummaries())->toBe(0);                                                  // plus rien à résumer : pas de doublon
    CarbonImmutable::setTestNow();
});

it('anti-rafale : une fenêtre par personne ET par caméra', function () {
    DB::table('camera_user')->insert(['camera_id' => $this->c2->id, 'user_id' => $this->alice->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    DB::table('camera_user')->where('user_id', $this->carol->id)->delete();
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(1)->and($this->notifier->handle(($this->event)($this->c2->id)))->toBe(2);        // alice (cam 2) + bob (cam 2)
});

it('résumé non envoyé si la personne a mis en pause entre-temps', function () {
    DB::table('camera_user')->where('user_id', $this->carol->id)->delete();
    CarbonImmutable::setTestNow('2026-12-26 10:00:00');
    $this->notifier->handle(($this->event)($this->c1->id)); $this->notifier->handle(($this->event)($this->c1->id));
    ($this->prefs)($this->alice, ['enabled' => true, 'paused_until' => now('UTC')->addHour()->format('Y-m-d H:i:s')]);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(61));
    expect($this->notifier->flushSummaries())->toBe(0);
    CarbonImmutable::setTestNow();
});

it('mode Maison / Absent : les notifications d\'une caméra peuvent être coupées dans un mode', function () {
    $this->c1->forceFill(['mode_profiles' => ['home' => ['notify' => null], 'away' => ['notify' => false]]])->save();
    HouseMode::set(HouseMode::HOME);
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(2);
    HouseMode::set(HouseMode::AWAY);
    DB::table('notification_state')->delete();
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(0);
    $this->c1->forceFill(['mode_profiles' => ['home' => ['notify' => false], 'away' => ['notify' => true]]])->save();
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(2);                             // Absent : renforcé
});

it('compte de l\'annuaire qui a perdu ses groupes : plus de notification', function () {
    $dir = new FakeDirectory; $dir->users = ['alice' => ['pw' => 'x', 'role' => 'user']];
    app()->instance(\App\Support\Directory\Directory::class, $dir);
    $this->alice->forceFill(['source' => 'ldap', 'groups_checked_at' => now()->subMinutes(3)])->save();
    DB::table('camera_user')->where('user_id', $this->carol->id)->delete();
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(1);                              // toujours dans l'annuaire
    $dir->users['alice']['role'] = null;
    $this->alice->forceFill(['groups_checked_at' => now()->subMinutes(3)])->save();
    DB::table('notification_state')->delete();
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(0);
});

it('événement trop ancien, caméra désactivée : ignorés', function () {
    expect($this->notifier->handle(($this->event)($this->c1->id, 'motion', now('UTC')->subMinutes(10)->format('Y-m-d H:i:s'))))->toBe(0);
    $this->c1->forceFill(['enabled' => false])->save();
    expect($this->notifier->handle(($this->event)($this->c1->id)))->toBe(0);
});

it('traitement continu : n\'avance que sur les nouveaux événements, jamais l\'historique au premier démarrage', function () {
    ($this->event)($this->c1->id);                                                                         // avant le premier démarrage
    expect($this->notifier->pump())->toBe(0);                                                              // initialise le curseur, ne notifie pas
    expect((int) Settings::get('notifier_last_event_id'))->toBe((int) DB::table('events')->max('id'));
    $e = ($this->event)($this->c1->id);
    expect($this->notifier->pump())->toBe(2)->and((int) Settings::get('notifier_last_event_id'))->toBe($e->id);
    expect($this->notifier->pump())->toBe(0);                                                              // pas de doublon
});

it('traitement continu : attend l\'image quelques secondes si quelqu\'un la veut', function () {
    $this->notifier->pump();
    ($this->prefs)($this->alice, ['enabled' => true, 'with_image' => true]);
    $e = ($this->event)($this->c1->id);                                                                    // sans image, à l'instant
    expect($this->notifier->pump())->toBe(0);                                                              // on attend
    DB::table('events')->where('id', $e->id)->update(['image_path' => 'ev/cam1/20261226T100000Z_1.jpg']);
    expect($this->notifier->pump())->toBeGreaterThan(0);
    $p = ($this->jobs)()->first(fn ($j) => ($this->owner)($j) === $this->alice->id)->payload;
    expect($p['image'])->toStartWith('/notif/image/'.$e->id.'?')->toContain('signature=')->toContain('expires=');
});

it('image : jamais sans que la personne l\'ait demandé', function () {
    $this->notifier->handle(($this->event)($this->c1->id, 'motion', null, 'ev/cam1/20261226T100000Z_1.jpg'));
    foreach (($this->jobs)() as $j) {
        expect($j->payload)->not->toHaveKey('image');
    }
});

it('image signée : valable 5 minutes, pour la personne, tant qu\'elle a accès à la caméra', function () {
    ($this->prefs)($this->alice, ['enabled' => true, 'with_image' => true]);
    $e = ($this->event)($this->c1->id, 'motion', null, 'ev/cam'.$this->c1->id.'/20261226T100000Z_7.jpg');
    $this->notifier->handle($e);
    $url = ($this->jobs)()->first(fn ($j) => ($this->owner)($j) === $this->alice->id)->payload['image'];
    $r = $this->get($url)->assertOk();                                                                     // sans session
    expect($r->headers->get('X-Accel-Redirect'))->toBe('/_e/cam'.$this->c1->id.'/20261226T100000Z_7.jpg')->and($r->headers->get('Cache-Control'))->toContain('no-store')->and($r->headers->get('Content-Type'))->toBe('image/jpeg');
    $this->get(preg_replace('/signature=[a-f0-9]+/', 'signature=0000', $url))->assertForbidden();         // signature falsifiée
    $this->get(str_replace('u='.$this->alice->id, 'u='.$this->bob->id, $url))->assertForbidden();           // autre personne : la signature ne correspond plus
    $this->get('/notif/image/'.$e->id.'?u='.$this->alice->id)->assertForbidden();                           // non signée
    $this->get(str_replace('/'.$e->id.'?', '/'.($e->id + 1).'?', $url))->assertForbidden();                 // autre événement
    DB::table('camera_user')->where('user_id', $this->alice->id)->delete();
    $this->get($url)->assertForbidden();                                                                    // accès retiré depuis
    DB::table('camera_user')->insert(['camera_id' => $this->c1->id, 'user_id' => $this->alice->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    $this->travel(6)->minutes();
    $this->get($url)->assertForbidden();                                                                    // expirée
});

it('image signée : chemins suspects et image absente', function (?string $path, int $code) {
    ($this->prefs)($this->alice, ['enabled' => true, 'with_image' => true]);
    $id = DB::table('events')->insertGetId(['camera_id' => $this->c1->id, 'started_at' => now('UTC')->format('Y-m-d H:i:s'), 'type' => 'motion', 'source' => 'motion', 'image_path' => $path]);
    $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('notif.image', now()->addMinutes(5), ['event' => $id, 'u' => $this->alice->id], absolute: false);
    $this->get($url)->assertStatus($code);
})->with([[null, 404], ['../../etc/passwd', 404], ['ev/cam1/../x.jpg', 404], ['rec/cam1/20261226T100000Z.mp4', 404], ["ev/cam1/20261226T100000Z_1.jpg\r\nX: 1", 404]]);
