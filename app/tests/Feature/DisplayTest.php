<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Display;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrdisp'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Cache::flush();
    $mk = fn ($l, $role, $src = 'local') => User::create(['login' => $l, 'name' => $l, 'source' => $src, 'role' => $role, 'password' => 'un-mot-de-passe-long', 'groups_checked_at' => now()]);
    $this->super = $mk('secours', 'admin'); $this->ladmin = $mk('ladmin', 'admin', 'ldap'); $this->user = $mk('usr', 'user');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->c1 = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->c2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    $this->c3 = Camera::create(['name' => 'Chambre', 'ip' => '192.168.1.23', 'credentials' => 'x']);
    $this->form = fn (array $o = []) => $o + ['name' => 'Salon', 'camera_ids' => [$this->c1->id, $this->c2->id], 'size' => 'auto', 'rotate_s' => 0, 'allow_main' => false, 'clock' => true, 'names' => true, 'networks' => ''];
    // Écran qui demande un code
    $this->ask = function () {
        $r = test()->postJson('/ecran/code')->assertOk();

        return [$r->json('code'), $r->json('secret')];
    };
    // Le cookie renvoyé par le serveur est chiffré ; les essais le renvoient en clair (Laravel le rechiffre).
    $this->plain = fn ($c) => \Illuminate\Cookie\CookieValuePrefix::remove(decrypt($c->getValue(), false));
    // Retour à un visiteur anonyme : ni session, ni cookie (l'instance de test les conserve d'une requête à l'autre).
    $this->anon = function () {
        auth()->logout();
        $this->flushSession();
        $this->defaultCookies = [];
        $this->withCredentials = false;
    };
    // Parcours complet : retourne le cookie d'écran (en clair) et l'identifiant
    $this->pair = function (array $o = []) {
        [$code, $secret] = ($this->ask)();
        ($this->as)($this->super);
        $id = test()->postJson('/admin/ecrans/associer', ($this->form)($o) + ['code' => $code])->assertOk()->json('id');
        auth()->logout();
        $r = test()->flushSession()->postJson('/ecran/etat', ['secret' => $secret])->assertOk();
        $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === Display::COOKIE);

        return [($this->plain)($cookie), $id, $cookie];
    };
    $this->stream = fn (string $cookie, string $src, array $h = []) => ($cookie === '' ? test() : test()->withCredentials()->withCookie(Display::COOKIE, $cookie))->withHeaders($h + ['X-Stream-Src' => $src, 'Origin' => ''])->get('/internal/auth/stream');
});

it('appairage : code court, secret propre à l\'écran, jeton remis une seule fois dans un cookie sécurisé sans expiration pratique', function () {
    [$code, $secret] = ($this->ask)();
    expect($code)->toMatch('/^[A-HJKMNP-Z2-9]{4}-[A-HJKMNP-Z2-9]{4}$/')->and($secret)->toMatch('/^[a-f0-9]{64}$/');
    $this->postJson('/ecran/etat', ['secret' => $secret])->assertOk()->assertJson(['state' => 'waiting']);
    ($this->as)($this->super);
    $id = $this->postJson('/admin/ecrans/associer', ($this->form)() + ['code' => strtolower(str_replace('-', ' ', $code))])->assertOk()->json('id');       // saisie tolérante
    $r = $this->withSession([])->postJson('/ecran/etat', ['secret' => $secret])->assertOk()->assertJson(['state' => 'paired']);
    $c = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === Display::COOKIE);
    expect($c)->not->toBeNull()->and($c->isHttpOnly())->toBeTrue()->and($c->isSecure())->toBeTrue()->and($c->getExpiresTime() - time())->toBeGreaterThan(86400 * 365 * 9);
    // le jeton n'est jamais stocké en clair, et n'est livré qu'une fois
    $row = DB::table('displays')->find($id);
    expect($row->token_hash)->toMatch('/^[a-f0-9]{64}$/')->and(DB::table('display_pairings')->count())->toBe(0);
    $this->postJson('/ecran/etat', ['secret' => $secret])->assertStatus(410);
    // un code ne sert qu'une fois
    ($this->as)($this->super);
    $this->postJson('/admin/ecrans/associer', ($this->form)() + ['code' => $code])->assertStatus(422);
});

it('appairage : droits, codes invalides ou expirés, limites de demandes', function () {
    [$code] = ($this->ask)();
    foreach ([$this->user, $this->ladmin] as $u) {
        ($this->as)($u);
        $this->postJson('/admin/ecrans/associer', ($this->form)() + ['code' => $code])->assertForbidden();
        $this->getJson('/admin/ecrans/etat')->assertForbidden();
        $this->get('/admin/ecrans')->assertForbidden();
    }
    expect(DB::table('displays')->count())->toBe(0);
    test()->actingAs($this->super)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->subHour()->timestamp]);
    $this->postJson('/admin/ecrans/associer', ($this->form)() + ['code' => $code])->assertForbidden();                          // connexion récente exigée
    ($this->as)($this->super);
    foreach (['AAAAAAAA', '', 'abc', '1234-5678'] as $bad) {
        $this->postJson('/admin/ecrans/associer', ($this->form)() + ['code' => $bad])->assertStatus(422);
    }
    DB::table('display_pairings')->update(['expires_at' => now('UTC')->subMinute()]);
    $this->postJson('/admin/ecrans/associer', ($this->form)() + ['code' => $code])->assertStatus(422);                           // expiré
    expect(DB::table('display_pairings')->count())->toBe(0);
    $this->postJson('/ecran/etat', ['secret' => str_repeat('a', 64)])->assertStatus(410);
    $this->postJson('/ecran/etat', ['secret' => 'pas-un-secret'])->assertStatus(422);
    // 3 demandes en attente par adresse au maximum
    for ($i = 0; $i < 3; $i++) {
        $this->postJson('/ecran/code')->assertOk();
    }
    $this->postJson('/ecran/code')->assertStatus(429);
});

it('appairage depuis un autre site refusé (Origin étrangère)', function () {
    $this->withHeaders(['Origin' => 'https://evil.example.org'])->postJson('/ecran/code')->assertForbidden();
    expect(DB::table('display_pairings')->count())->toBe(0);
});

it('validation des réglages : caméras existantes, tailles, rotations, réseaux', function () {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);                   // beaucoup d'essais d'affilée : la limite de débit a son propre test
    [$code] = ($this->ask)();
    ($this->as)($this->super);
    foreach ([['camera_ids' => []], ['camera_ids' => [9999]], ['size' => 5], ['size' => 'x'], ['rotate_s' => 7], ['name' => ''], ['name' => str_repeat('a', 61)], ['name' => '<b>'], ['networks' => 'pas-un-réseau'], ['networks' => '10.0.0.0/40'], ['networks' => '1.2.3.4/abc'], ['allow_main' => 'oui?']] as $bad) {
        $this->postJson('/admin/ecrans/associer', ($this->form)($bad) + ['code' => $code])->assertStatus(422);
    }
    expect(DB::table('displays')->count())->toBe(0);
    $this->postJson('/admin/ecrans/associer', ($this->form)(['networks' => '192.168.1.0/24, 100.64.0.0/10, fd00::/8']) + ['code' => $code])->assertOk();
    expect(DB::table('displays')->value('networks'))->toBe('192.168.1.0/24,100.64.0.0/10,fd00::/8');
});

it('l\'écran lit sa configuration : noms et identifiants seulement, aucun secret ni chemin', function () {
    [$cookie] = ($this->pair)(['rotate_s' => 30, 'size' => 4]);
    $r = $this->withCredentials()->withCookie(Display::COOKIE, $cookie)->getJson('/ecran/config')->assertOk();
    expect($r->json('cameras'))->toBe([['id' => $this->c1->id, 'name' => 'Entrée'], ['id' => $this->c2->id, 'name' => 'Jardin']])->and($r->json('config'))->toMatchArray(['size' => 4, 'rotate_s' => 30, 'allow_main' => false]);
    $raw = $r->getContent();
    expect($raw)->not->toContain('192.168.1')->not->toContain('credentials')->not->toContain('Chambre');
    ($this->anon)();
    $this->getJson('/ecran/config')->assertStatus(401);                                                                  // sans cookie
    $this->withCredentials()->withCookie(Display::COOKIE, 'faux')->getJson('/ecran/config')->assertStatus(401);
    expect($this->get('/ecran')->assertOk()->getContent())->toContain('data-paired="0"');
    expect($this->withCredentials()->withCookie(Display::COOKIE, $cookie)->get('/ecran')->assertOk()->getContent())->toContain('data-paired="1"');
});

it('le cookie d\'écran est renouvelé à chaque lecture de la configuration (les navigateurs plafonnent la durée : l\'échéance glisse)', function () {
    [$cookie] = ($this->pair)();
    $r = $this->withCredentials()->withCookie(Display::COOKIE, $cookie)->getJson('/ecran/config')->assertOk();
    $c = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === Display::COOKIE);
    expect($c)->not->toBeNull()->and($c->getExpiresTime() - time())->toBeGreaterThan(86400 * 365 * 9)->and(($this->plain)($c))->toBe($cookie);
    // une configuration refusée ne renouvelle rien
    ($this->anon)();
    expect(collect($this->getJson('/ecran/config')->assertStatus(401)->headers->getCookies())->contains(fn ($c) => $c->getName() === Display::COOKIE))->toBeFalse();
});

it('aucune session ni cookie de session n\'est créé par les routes de l\'écran', function () {
    $r = $this->postJson('/ecran/code')->assertOk();
    $names = collect($r->headers->getCookies())->map(fn ($c) => $c->getName())->all();
    expect($names)->not->toContain(config('session.cookie'))->and($names)->not->toContain('XSRF-TOKEN');
    $this->get('/ecran')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

it('flux : seules les caméras choisies, secondaire par défaut, principal sur autorisation, Origin vérifiée', function () {
    [$cookie, $id] = ($this->pair)();
    $s = fn (string $src, array $h = []) => ($this->stream)($cookie, $src, $h);
    $s("cam{$this->c1->id}_sub")->assertNoContent();
    $s("cam{$this->c2->id}_sub")->assertNoContent();
    $s("cam{$this->c3->id}_sub")->assertForbidden();                                                                    // caméra non choisie
    $s("cam{$this->c1->id}_main")->assertForbidden();                                                                   // principal non autorisé
    $s('cam1_sub; rm -rf')->assertForbidden();
    $s("cam{$this->c1->id}_sub", ['Origin' => 'https://evil.example.org'])->assertForbidden();
    ($this->anon)();
    ($this->stream)('', "cam{$this->c1->id}_sub")->assertStatus(401);
    expect(DB::table('audit_log')->where('action', 'stream_denied')->where('login', 'like', 'écran:%')->count())->toBeGreaterThanOrEqual(3);
    DB::table('displays')->where('id', $id)->update(['config' => json_encode(Display::config(['allow_main' => true]))]);
    $s("cam{$this->c1->id}_main")->assertNoContent();
    $s("cam{$this->c3->id}_main")->assertForbidden();
    DB::table('cameras')->where('id', $this->c2->id)->update(['enabled' => false]);
    $s("cam{$this->c2->id}_sub")->assertForbidden();                                                                    // caméra désactivée ensuite
});

it('le cookie d\'écran n\'ouvre RIEN d\'autre : ni site, ni PTZ, ni relecture, ni export, ni événements', function () {
    [$cookie] = ($this->pair)();
    $c = $this->withCredentials()->withCookie(Display::COOKIE, $cookie);
    foreach (['/', '/cameras', '/evenements/liste', '/admin/ecrans', '/admin/sauvegarde', '/mode', '/compte', '/stats'] as $u) {
        $r = $c->get($u);
        expect($r->status())->toBeIn([302, 401, 403, 404]);
        if ($r->status() === 302) {
            expect($r->headers->get('Location'))->toContain('/connexion');
        }
    }
    foreach (['/cameras/'.$this->c1->id.'/ptz', '/rec/'.$this->c1->id.'/verrou', '/admin/ecrans/associer'] as $u) {
        expect($c->postJson($u, [])->status())->toBeIn([401, 403, 404, 405]);
    }
    expect($c->getJson('/rec/'.$this->c1->id.'/range?from=2026-01-01T00:00:00Z&to=2026-01-02T00:00:00Z')->status())->toBeIn([401, 403, 404]);
});

it('alertes : événements des seules caméras de l\'écran, sans chemin de fichier', function () {
    [$cookie] = ($this->pair)();
    $ev = fn ($cam, $type = 'person') => DB::table('events')->insertGetId(['camera_id' => $cam, 'started_at' => now('UTC')->format('Y-m-d H:i:s.v'), 'type' => $type, 'source' => 'motion', 'image_path' => 'ev/cam'.$cam.'/20261224T100000Z_1.jpg']);
    $a = $ev($this->c1->id); $b = $ev($this->c3->id); $c = $ev($this->c2->id, 'vehicle');
    $r = $this->withCredentials()->withCookie(Display::COOKIE, $cookie)->getJson('/ecran/alertes')->assertOk();
    expect(array_column($r->json('events'), 'id'))->toBe([$a, $c])->and($r->json('last_id'))->toBe($c)->and($r->getContent())->not->toContain('ev/cam')->not->toContain('image_path');
    $d = $ev($this->c1->id);
    expect(array_column($this->withCredentials()->withCookie(Display::COOKIE, $cookie)->getJson('/ecran/alertes?since_id='.$c)->json('events'), 'id'))->toBe([$d]);
    ($this->anon)();
    $this->getJson('/ecran/alertes')->assertStatus(401);
});

it('révocation : l\'écran perd tout accès immédiatement, y compris après « réactivation » du cookie', function () {
    [$cookie, $id] = ($this->pair)();
    $this->withCredentials()->withCookie(Display::COOKIE, $cookie)->getJson('/ecran/config')->assertOk();
    ($this->as)($this->super);
    $this->postJson("/admin/ecrans/{$id}/revoquer")->assertOk();
    $this->withCredentials()->withCookie(Display::COOKIE, $cookie)->getJson('/ecran/config')->assertStatus(401);
    $this->getJson('/admin/ecrans/etat')->assertJsonPath('displays.0.revoked', true);
    ($this->anon)();
    ($this->stream)($cookie, "cam{$this->c1->id}_sub")->assertStatus(401);
    ($this->as)($this->super);
    DB::table('displays')->where('id', $id)->update(['revoked_at' => null]);                                              // même « réactivé » en base : le jeton a été détruit
    $this->withCredentials()->withCookie(Display::COOKIE, $cookie)->getJson('/ecran/config')->assertStatus(401);
    expect(DB::table('audit_log')->whereIn('action', ['display_paired', 'display_revoked'])->count())->toBe(2);
    $this->deleteJson("/admin/ecrans/{$id}")->assertOk();
    expect(DB::table('displays')->count())->toBe(0);
});

it('réassociation : nouveau jeton, l\'ancien cesse de fonctionner ; modification des caméras appliquée', function () {
    [$old, $id] = ($this->pair)();
    [$code, $secret] = ($this->ask)();
    ($this->as)($this->super);
    expect($this->postJson('/admin/ecrans/associer', ($this->form)(['camera_ids' => [$this->c3->id]]) + ['code' => $code, 'replace_id' => $id])->assertOk()->json('id'))->toBe($id);
    $r = $this->flushSession()->postJson('/ecran/etat', ['secret' => $secret])->assertOk();
    $new = ($this->plain)(collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === Display::COOKIE));
    $this->withCredentials()->withCookie(Display::COOKIE, $old)->getJson('/ecran/config')->assertStatus(401);
    expect($this->withCredentials()->withCookie(Display::COOKIE, $new)->getJson('/ecran/config')->json('cameras.0.name'))->toBe('Chambre')->and(DB::table('displays')->count())->toBe(1);
    ($this->as)($this->super);
    $this->putJson("/admin/ecrans/{$id}", ($this->form)(['camera_ids' => [$this->c1->id], 'name' => 'Cuisine']))->assertOk();
    $j = $this->withCredentials()->withCookie(Display::COOKIE, $new)->getJson('/ecran/config')->json();
    expect($j['name'])->toBe('Cuisine')->and(array_column($j['cameras'], 'id'))->toBe([$this->c1->id]);
});

it('réseaux autorisés : l\'écran n\'est reconnu que depuis ces adresses', function () {
    [$cookie, $id] = ($this->pair)(['networks' => '192.168.1.0/24, 100.64.0.0/10']);
    $get = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->withCredentials()->withCookie(Display::COOKIE, $cookie)->getJson('/ecran/config');
    $get('192.168.1.50')->assertOk();
    $get('100.101.2.3')->assertOk();
    $get('203.0.113.9')->assertStatus(401);
    $get('192.168.2.5')->assertStatus(401);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withCredentials()->withCookie(Display::COOKIE, $cookie)->withHeaders(['X-Stream-Src' => "cam{$this->c1->id}_sub"])->get('/internal/auth/stream')->assertStatus(401);
});

it('suivi : dernière activité, adresse et navigateur mémorisés (au plus une écriture par minute)', function () {
    [$cookie, $id] = ($this->pair)();
    $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.60'])->withHeaders(['User-Agent' => "Mozilla/5.0 (SMART-TV)\x01\x02"])->withCredentials()->withCookie(Display::COOKIE, $cookie)->getJson('/ecran/config')->assertOk();
    $d = DB::table('displays')->find($id);
    expect($d->last_ip)->toBe('192.168.1.60')->and($d->last_seen_at)->not->toBeNull()->and($d->last_ua)->toContain('SMART-TV')->not->toContain("\x01");
    ($this->as)($this->super);
    $j = $this->getJson('/admin/ecrans/etat')->assertOk()->json('displays.0');
    expect($j['online'])->toBeTrue()->and($j['name'])->toBe('Salon')->and(json_encode($j))->not->toContain('token');
    $this->get('/admin/ecrans')->assertOk()->assertSee('Écrans d\'affichage')->assertSee('sans expiration');
});
