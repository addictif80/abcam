<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvreb'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    app()->instance(\App\Support\CoreClient::class, new FakeCore);
    $this->alice = User::create(['login' => 'alice', 'name' => 'alice', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    $this->cam = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    DB::table('camera_user')->insert(['camera_id' => $this->cam->id, 'user_id' => $this->alice->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->ev = DB::table('events')->insertGetId(['camera_id' => $this->cam->id, 'started_at' => now('UTC')->format('Y-m-d H:i:s'), 'ended_at' => now('UTC')->addSeconds(9)->format('Y-m-d H:i:s'), 'type' => 'person', 'confidence' => 70, 'source' => 'motion', 'locked' => 0,
        'bbox' => json_encode([0.25, 0.3, 0.3, 0.4]), 'image_path' => 'ev/cam1/20261227T100000Z_7.jpg', 'thumb_path' => 'ev/cam1/20261227T100000Z_7_t.jpg', 'bbox_image_path' => 'ev/cam1/20261227T100000Z_7_b.jpg']);
});

it('événements : le cadre (bbox) est fourni à la galerie, au détail et à la relecture', function () {
    ($this->as)($this->alice);
    $l = $this->getJson('/evenements/liste')->assertOk()->json('events.0');
    expect($l['bbox'])->toBe([0.25, 0.3, 0.3, 0.4])->and($l['has_boxed'])->toBeTrue();
    expect($this->getJson('/evenements/'.$this->ev)->json('bbox'))->toBe([0.25, 0.3, 0.3, 0.4]);
    $from = now('UTC')->subHour()->format('Y-m-d\TH:i:s\Z'); $to = now('UTC')->addHour()->format('Y-m-d\TH:i:s\Z');
    $p = $this->getJson("/rec/{$this->cam->id}/range?from=$from&to=$to")->assertOk()->json('events.0');
    expect($p['bbox'])->toBe([0.25, 0.3, 0.3, 0.4]);
});

it('événements : l\'image annotée est servie (droit « voir » vérifié), l\'original aussi', function () {
    ($this->as)($this->alice);
    $r = $this->get('/evenements/'.$this->ev.'/annotee')->assertOk();
    expect($r->headers->get('X-Accel-Redirect'))->toBe('/_e/cam1/20261227T100000Z_7_b.jpg')->and($r->headers->get('Cache-Control'))->toContain('no-store');
    expect($this->get('/evenements/'.$this->ev.'/image')->headers->get('X-Accel-Redirect'))->toBe('/_e/cam1/20261227T100000Z_7.jpg');
    $other = User::create(['login' => 'bob', 'name' => 'bob', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    ($this->as)($other);
    $this->get('/evenements/'.$this->ev.'/annotee')->assertForbidden();
    DB::table('events')->where('id', $this->ev)->update(['bbox_image_path' => '../../etc/passwd']);
    ($this->as)($this->alice);
    $this->get('/evenements/'.$this->ev.'/annotee')->assertNotFound();                                   // chemin non conforme : jamais d'en-tête construit dessus
});

it('notification : l\'image signée montre le cadre rouge quand il existe, sinon l\'image d\'origine', function () {
    $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('notif.image', now()->addMinutes(5), ['event' => $this->ev, 'u' => $this->alice->id], false);
    expect($this->get($url)->assertOk()->headers->get('X-Accel-Redirect'))->toBe('/_e/cam1/20261227T100000Z_7_b.jpg');
    DB::table('events')->where('id', $this->ev)->update(['bbox_image_path' => null]);
    expect($this->get($url)->assertOk()->headers->get('X-Accel-Redirect'))->toBe('/_e/cam1/20261227T100000Z_7.jpg');
});

it('actifs : le cadre n\'est plus invisible (épaisseur en pixels) et le script commun est chargé', function () {
    expect(file_get_contents(public_path('css/app.css')))->toContain('stroke:#ff3b3b')->toContain('#evrect{');
    ($this->as)($this->alice);
    $h = $this->get('/evenements')->getContent();
    expect($h)->toContain('js/box.js')->not->toContain('stroke-width="0.006"');
    expect($this->get('/lecture')->getContent())->toContain('js/box.js');
    expect(file_get_contents(public_path('js/box.js')))->toContain('NvrBox');
});
