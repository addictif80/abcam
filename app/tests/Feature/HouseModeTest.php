<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\HouseMode;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrhm'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $mk = fn ($l, $role) => User::create(['login' => $l, 'name' => $l, 'role' => $role, 'password' => 'un-mot-de-passe-long']);
    $this->admin = $mk('adm', 'admin'); $this->user = $mk('usr', 'user'); $this->viewer = $mk('vue', 'viewer');
    $this->cam = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x', 'record_mode' => 'continuous', 'detect' => ['enabled' => true, 'sensitivity' => 5, 'zones' => [], 'masks' => []]]);
    $this->cam->setCredentials('u', 'p');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
    $this->sent = fn () => collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    $this->rec = fn () => collect(($this->sent)()[2]['cameras'])->firstWhere('id', $this->cam->id);
    $this->win = fn (array $days, string $from, string $to) => ['days' => $days, 'from' => $from, 'to' => $to];
});

it('le planning « Absent » : plages, minuit, fin exclue, heure locale', function (string $utc, bool $away) {
    Settings::set('house_mode_schedule', json_encode([['days' => [1, 2, 3, 4, 5], 'from' => '08:00', 'to' => '18:00'], ['days' => [5], 'from' => '22:00', 'to' => '06:00']]));
    expect(HouseMode::scheduled(CarbonImmutable::parse($utc, 'UTC')))->toBe($away ? 'away' : 'home');
})->with([
    ['2026-12-21 06:59:00', false],   // lundi 07:59 à Paris
    ['2026-12-21 07:00:00', true],    // lundi 08:00
    ['2026-12-21 16:59:00', true],    // lundi 17:59
    ['2026-12-21 17:00:00', false],   // lundi 18:00 : fin exclue
    ['2026-12-26 12:00:00', false],   // samedi midi
    ['2026-12-25 21:30:00', true],    // vendredi 22:30 : fenêtre qui traverse minuit
    ['2026-12-26 04:00:00', true],    // samedi 05:00 : suite de la fenêtre du vendredi
    ['2026-12-26 05:30:00', false],   // samedi 06:30 : fini
]);

it('bascule manuelle : administrateurs et utilisateurs, pas les lecteurs ; les caméras sont resynchronisées', function () {
    $this->postJson('/mode', ['mode' => 'away'])->assertStatus(401);
    ($this->as)($this->viewer);
    $this->postJson('/mode', ['mode' => 'away'])->assertForbidden();
    $this->getJson('/mode')->assertOk()->assertJsonPath('mode', 'home');                                    // tout le monde peut le lire
    ($this->as)($this->user);
    $this->postJson('/mode', ['mode' => 'away'])->assertOk()->assertJsonPath('mode', 'away')->assertJsonPath('auto', false);
    expect(HouseMode::current())->toBe('away')->and(collect($this->core->calls)->contains(fn ($c) => $c[1] === '/sync'))->toBeTrue();
    $n = count($this->core->calls);
    $this->postJson('/mode', ['mode' => 'away'])->assertOk();
    expect(count($this->core->calls))->toBe($n);                                                           // inchangé : pas de resynchronisation inutile
    $this->postJson('/mode', ['mode' => 'nimporte'])->assertStatus(422);
    expect(DB::table('audit_log')->where('action', 'house_mode_set')->count())->toBe(2);
});

it('profils par caméra : enregistrement, détection, patrouille appliqués selon le mode, envoyés à nvr-core', function () {
    ($this->as)($this->admin);
    $this->postJson("/modes/cameras/{$this->cam->id}", ['home' => ['record' => 'event', 'detect' => true, 'patrol' => true, 'notify' => false], 'away' => ['record' => 'continuous', 'detect' => null, 'patrol' => false, 'notify' => true]])->assertOk();
    expect(($this->rec)()['record']['mode'])->toBe('event')->and(($this->rec)()['record']['detect']['enabled'])->toBeTrue();        // mode Maison courant
    HouseMode::set('away');
    \App\Support\CameraSync::push();
    $r = ($this->rec)();
    expect($r['record']['mode'])->toBe('continuous')->and($r['ptz_plan']['patrols'])->toBe([])->and($r['record']['detect']['sensitivity'])->toBe(5);       // la détection garde ses réglages
    $this->postJson("/modes/cameras/{$this->cam->id}", ['home' => ['record' => null, 'detect' => null, 'patrol' => null, 'notify' => null], 'away' => ['record' => 'off', 'detect' => false, 'patrol' => null, 'notify' => null]])->assertOk();
    $r = ($this->rec)();
    expect($r['record']['mode'])->toBe('off')->and($r['record']['detect']['enabled'])->toBeFalse();
    expect($this->cam->fresh()->record_mode)->toBe('continuous')->and($this->cam->fresh()->detect['enabled'])->toBeTrue();               // les réglages propres de la caméra ne sont jamais modifiés
    HouseMode::set('home');
    \App\Support\CameraSync::push();
    expect(($this->rec)()['record']['mode'])->toBe('continuous');                                                                         // retour « comme d'habitude »
});

it('le mode « sur événement » d\'un profil exige la détection dans ce mode ; la détection est forcée à l\'application', function () {
    ($this->as)($this->admin);
    $this->cam->forceFill(['detect' => ['enabled' => false]])->save();
    $this->postJson("/modes/cameras/{$this->cam->id}", ['home' => ['record' => 'event'], 'away' => ['record' => null]])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Maison'));
    $this->postJson("/modes/cameras/{$this->cam->id}", ['home' => ['record' => 'event', 'detect' => true], 'away' => ['record' => null]])->assertOk();
    $this->postJson("/modes/cameras/{$this->cam->id}", ['home' => ['record' => null], 'away' => ['record' => 'event', 'detect' => false]])->assertStatus(422);
    expect(HouseMode::effective($this->cam->fresh())['detect']['enabled'])->toBeTrue();
    // défense en profondeur : un profil incohérent déjà enregistré ne coupe pas la détection d'un enregistrement sur événement
    $this->cam->forceFill(['record_mode' => 'event', 'mode_profiles' => ['home' => ['detect' => false], 'away' => []]])->save();
    expect(HouseMode::effective($this->cam->fresh())['detect']['enabled'])->toBeTrue();
});

it('profils : validation et droits', function (array $payload) {
    ($this->as)($this->admin);
    $this->postJson("/modes/cameras/{$this->cam->id}", $payload)->assertStatus(422);
})->with([[['home' => ['record' => 'toujours'], 'away' => []]], [['home' => ['detect' => 'oui'], 'away' => []]], [['home' => []]], [[]], [['home' => 'x', 'away' => 'y']]]);

it('écran Modes et planning : administrateurs seulement', function () {
    foreach ([$this->user, $this->viewer] as $u) {
        ($this->as)($u);
        $this->get('/modes')->assertForbidden();
        $this->postJson('/modes/planning', ['windows' => []])->assertForbidden();
        $this->postJson("/modes/cameras/{$this->cam->id}", ['home' => [], 'away' => []])->assertForbidden();
    }
    ($this->as)($this->admin);
    $html = $this->get('/modes')->assertOk()->getContent();
    expect(preg_match('/<script(?![^>]*\bsrc=)/', $html))->toBe(0)->and($html)->toMatch('#src="/js/modes\.js\?v=\d+"#');
    preg_match_all('/\$\(\'([A-Za-z0-9_]+)\'\)/', file_get_contents(public_path('js/modes.js')), $m);
    expect(array_values(array_filter(array_unique($m[1]), fn ($id) => ! str_contains($html, 'id="'.$id.'"'))))->toBe([]);
});

it('planning : validé ; le mode automatique le suit, le choix manuel le quitte', function () {
    ($this->as)($this->admin);
    $this->postJson('/mode', ['mode' => 'auto'])->assertStatus(422);                                           // pas de planning
    foreach ([[['days' => [], 'from' => '08:00', 'to' => '09:00']], [['days' => [8], 'from' => '08:00', 'to' => '09:00']], [['days' => [1], 'from' => '8h', 'to' => '09:00']], [['days' => [1], 'from' => '08:00', 'to' => '08:00']],
        [['days' => [1], 'from' => '24:00', 'to' => '09:00']], array_fill(0, 15, ($this->win)([1], '08:00', '09:00'))] as $bad) {
        $this->postJson('/modes/planning', ['windows' => $bad])->assertStatus(422);
    }
    $this->postJson('/modes/planning', ['windows' => [($this->win)([1, 2, 3, 4, 5, 6, 7], '00:00', '24:00')]])->assertOk()->assertJsonPath('has_schedule', true);        // « Absent » en permanence
    $this->postJson('/mode', ['mode' => 'auto'])->assertOk()->assertJsonPath('mode', 'away')->assertJsonPath('auto', true);
    expect(HouseMode::tick())->toBeFalse();                                                                    // déjà à jour
    $this->postJson('/modes/planning', ['windows' => [($this->win)([1, 2, 3, 4, 5, 6, 7], '00:00', '24:00')]]);
    CarbonImmutable::setTestNow('2026-12-26 12:00:00');
    Settings::set('house_mode_schedule', json_encode([($this->win)([1], '08:00', '09:00')]));                  // samedi : hors plage
    expect(HouseMode::tick())->toBeTrue()->and(HouseMode::current())->toBe('home');
    expect(DB::table('audit_log')->where('action', 'house_mode_auto')->count())->toBe(1);
    $this->postJson('/mode', ['mode' => 'away'])->assertOk()->assertJsonPath('auto', false);                  // choix manuel : le planning ne le change plus
    expect(HouseMode::tick())->toBeFalse()->and(HouseMode::current())->toBe('away');
    CarbonImmutable::setTestNow();
    $this->postJson('/mode', ['mode' => 'auto'])->assertOk();
    $this->postJson('/modes/planning', ['windows' => []])->assertOk()->assertJsonPath('auto', false)->assertJsonPath('mode', 'home');               // plus de planning : retour manuel
});

it('commande nvr:house-mode : applique le planning et resynchronise', function () {
    Settings::set('house_mode_schedule', json_encode([($this->win)([1, 2, 3, 4, 5, 6, 7], '00:00', '24:00')]));
    Settings::set('house_mode_auto', '1');
    $this->artisan('nvr:house-mode')->assertSuccessful();
    expect(HouseMode::current())->toBe('away')->and(collect($this->core->calls)->contains(fn ($c) => $c[1] === '/sync'))->toBeTrue();
});

it('la page du direct montre la bascule, désactivée pour un lecteur', function () {
    ($this->as)($this->user);
    $h = $this->get('/')->assertOk()->getContent();
    expect($h)->toContain('id="hm_home"')->toContain('id="hm_away"')->not->toMatch('/id="hm_home"[^>]*disabled/');
    expect($h)->toMatch('#src="/js/housemode\.js\?v=\d+"#');
    ($this->as)($this->viewer);
    expect($this->get('/')->getContent())->toMatch('/id="hm_home"[^>]*disabled/');
});
