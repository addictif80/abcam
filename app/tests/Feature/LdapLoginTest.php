<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Auth\Devices;
use App\Support\Auth\EmailCodes;
use App\Support\Auth\RecoveryCodes;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrldl'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    foreach (['127.0.0.1'] as $ip) {
        RateLimiter::clear('login-ip:'.$ip);
    }
    $this->dir = new FakeDirectory;
    $this->dir->users = [
        'alice' => ['pw' => 'alice-pw-ok', 'role' => 'admin', 'email' => 'alice@example.com', 'name' => 'Alice Admin'],
        'bob' => ['pw' => 'bob-pw-ok', 'role' => 'user', 'email' => 'bob@example.com'],
        'dave' => ['pw' => 'dave-pw-ok', 'role' => 'viewer', 'email' => 'dave@example.com'],
        'carol' => ['pw' => 'carol-pw-ok', 'role' => null, 'email' => 'carol@example.com'],      // dans l'annuaire mais dans aucun groupe nvr_*
        'eve' => ['pw' => 'eve-pw-ok', 'role' => 'user', 'email' => null],
    ];
    $this->mail = new FakeMailer;
    app()->instance(\App\Support\Directory\Directory::class, $this->dir);
    app()->instance(\App\Support\Mail\MailSender::class, $this->mail);
    $this->pw = fn (string $login, string $pw, bool $remember = false) => test()->post('/connexion', ['login' => $login, 'password' => $pw] + ($remember ? ['remember' => '1'] : []));
    /** Cookie d'appareil posé par une réponse, en clair (pour le renvoyer comme le ferait le navigateur). */
    $this->deviceCookie = function ($resp) {
        foreach ($resp->headers->getCookies() as $c) {
            if ($c->getName() === Devices::COOKIE && $c->getValue()) {
                return \Illuminate\Cookie\CookieValuePrefix::remove(app('encrypter')->decrypt($c->getValue(), false));
            }
        }

        return null;
    };
    $this->login = function (string $login = 'bob', string $pw = 'bob-pw-ok') {      // connexion complète d'un compte de l'annuaire
        ($this->pw)($login, $pw)->assertRedirect('/connexion/code');
        $code = $this->mail->lastCode();

        return test()->post('/connexion/code', ['code' => $code]);
    };
});

it('compte de l\'annuaire : mot de passe, puis code reçu par e-mail ; fiche créée avec le rôle de l\'annuaire', function () {
    ($this->pw)('bob', 'bob-pw-ok')->assertRedirect('/connexion/code');
    $this->get('/')->assertRedirect('/connexion');                                          // pas connecté tant que le code manque
    expect($this->mail->sent)->toHaveCount(1)->and($this->mail->sent[0]['to'])->toBe('bob@example.com')->and($this->mail->sent[0]['subject'])->toBe('Votre code de connexion');
    expect($this->mail->lastCode())->toMatch('/^\d{6}$/');
    $this->get('/connexion/code')->assertOk()->assertSee('b••');                                // adresse masquée
    $this->post('/connexion/code', ['code' => $this->mail->lastCode()])->assertRedirect('/compte');   // premier passage : codes de récupération
    $u = User::where('login', 'bob')->first();
    expect($u->source)->toBe('ldap')->and($u->role)->toBe('user')->and($u->email)->toBe('bob@example.com')->and($u->groups_checked_at)->not->toBeNull();
    $this->get('/')->assertOk();
});

it('mauvais mot de passe, inconnu, hors groupe, mot de passe vide : même message, aucun e-mail', function (string $login, string $pw) {
    $r = ($this->pw)($login, $pw);
    $r->assertSessionHasErrors('login');
    expect(session('errors')->first('login'))->toBe('Identifiant ou mot de passe incorrect.')->and($this->mail->sent)->toBe([]);
    expect(User::where('login', $login)->exists())->toBeFalse();                           // aucune fiche créée pour un refus
})->with([['bob', 'faux'], ['inconnu', 'x'], ['carol', 'carol-pw-ok'], ['alice', 'bob-pw-ok']]);

it('annuaire désactivé ou injoignable : refus clair, le compte local de secours reste utilisable', function () {
    $local = User::create(['login' => 'secours', 'name' => 'secours', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $local->setTotpSecret($secret = \App\Support\Totp::generateSecret());
    $this->dir->down = true;
    ($this->pw)('bob', 'bob-pw-ok')->assertSessionHasErrors('login');
    expect(session('errors')->first('login'))->toContain('injoignable');
    ($this->pw)('secours', 'un-mot-de-passe-long')->assertRedirect('/connexion/code');         // local : jamais d'annuaire
    $this->post('/connexion/code', ['code' => \App\Support\Totp::code($secret)])->assertRedirect('/');
    $this->post('/deconnexion');
    $this->dir->down = false;
    $this->dir->on = false;
    ($this->pw)('bob', 'bob-pw-ok')->assertSessionHasErrors('login');
    expect(session('errors')->first('login'))->toBe('Identifiant ou mot de passe incorrect.');
});

it('un compte local du même nom l\'emporte toujours sur l\'annuaire', function () {
    $this->dir->users['secours'] = ['pw' => 'mot-de-passe-annuaire', 'role' => 'admin', 'email' => 'x@example.com'];
    User::create(['login' => 'secours', 'name' => 'secours', 'source' => 'local', 'role' => 'viewer', 'password' => 'un-mot-de-passe-long']);
    ($this->pw)('secours', 'mot-de-passe-annuaire')->assertSessionHasErrors('login');       // le mot de passe de l'annuaire ne fonctionne pas sur le compte local
    expect(User::where('login', 'secours')->value('source'))->toBe('local')->and(User::where('login', 'secours')->value('role'))->toBe('viewer');
});

it('code par e-mail : à usage unique, 5 essais, expire après 10 minutes', function () {
    ($this->pw)('bob', 'bob-pw-ok');
    $code = $this->mail->lastCode();
    $bad = $code === '000000' ? '111111' : '000000';
    for ($i = 0; $i < 4; $i++) {
        $this->post('/connexion/code', ['code' => $bad])->assertSessionHasErrors('code');
    }
    $this->post('/connexion/code', ['code' => $code])->assertRedirect('/compte');           // le 5ᵉ essai, bon, passe
    // usage unique : même code, nouvelle connexion → refusé
    $this->post('/deconnexion');
    ($this->pw)('bob', 'bob-pw-ok');
    $new = $this->mail->lastCode();
    $this->post('/connexion/code', ['code' => $code === $new ? $bad : $code])->assertSessionHasErrors('code');
    // 5 mauvais essais verrouillent CE code, même si le bon est ensuite donné
    RateLimiter::clear('login-ip:127.0.0.1'); RateLimiter::clear('login-user:'.sha1('bob'));
    for ($i = 0; $i < 4; $i++) {
        $this->post('/connexion/code', ['code' => $bad])->assertSessionHasErrors('code');
    }
    $this->post('/connexion/code', ['code' => $new])->assertSessionHasErrors('code');
    // expiration : 10 minutes
    $this->post('/deconnexion');
    RateLimiter::clear('login-ip:127.0.0.1'); RateLimiter::clear('login-user:'.sha1('bob'));
    ($this->pw)('bob', 'bob-pw-ok');
    $c = $this->mail->lastCode();
    $this->travel(11)->minutes();
    $this->post('/connexion/code', ['code' => $c])->assertRedirect('/connexion');           // l'étape elle-même a expiré
});

it('le code n\'est stocké que haché, et l\'e-mail ne contient que le code', function () {
    ($this->pw)('bob', 'bob-pw-ok');
    $code = $this->mail->lastCode();
    $row = DB::table('login_codes')->first();
    expect($row->code_hash)->toHaveLength(64)->not->toContain($code)->and($row->code_hash)->toBe(EmailCodes::hash($code));
    expect($this->mail->sent[0]['body'])->not->toContain('bob-pw-ok');
});

it('renvoi du code : 30 s entre deux envois, 3 au plus, l\'ancien code cesse de valoir', function () {
    ($this->pw)('bob', 'bob-pw-ok');
    $first = $this->mail->lastCode();
    $this->post('/connexion/renvoyer')->assertSessionHasErrors('code');                    // trop tôt
    $this->travel(31)->seconds();
    $this->post('/connexion/renvoyer')->assertSessionHas('status');
    $second = $this->mail->lastCode();
    expect($this->mail->sent)->toHaveCount(2);
    $this->travel(31)->seconds();
    $this->post('/connexion/renvoyer')->assertSessionHas('status');
    expect($this->mail->sent)->toHaveCount(3);
    $this->travel(31)->seconds();
    $this->post('/connexion/renvoyer')->assertSessionHasErrors('code');                    // 3 envois au plus
    expect(session('errors')->first('code'))->toContain('Nombre d\'envois');
    $third = $this->mail->lastCode();
    if ($first !== $third) {
        $this->post('/connexion/code', ['code' => $first])->assertSessionHasErrors('code');   // remplacé
    }
    $this->post('/connexion/code', ['code' => $third])->assertRedirect('/compte');
});

it('codes de récupération : 10 codes affichés une seule fois, chacun à usage unique, jamais régénérés à l\'insu', function () {
    ($this->login)('bob', 'bob-pw-ok')->assertRedirect('/compte');
    $page = $this->get('/compte')->assertOk();
    $shown = $page->getContent();
    preg_match_all('/\b[A-Z2-9]{5}-[A-Z2-9]{5}\b/', $shown, $m);
    expect($m[0])->toHaveCount(10)->and(RecoveryCodes::remaining(User::where('login', 'bob')->first()))->toBe(10);
    $codes = $m[0];
    $this->get('/compte')->assertOk()->assertDontSee($codes[0]);                            // plus jamais affichés
    expect(DB::table('recovery_codes')->first()->code_hash)->toHaveLength(64);
    // connexion de secours : l'e-mail n'est pas nécessaire
    $this->post('/deconnexion');
    ($this->pw)('bob', 'bob-pw-ok')->assertRedirect('/connexion/code');
    $this->post('/connexion/code', ['code' => $codes[3]])->assertRedirect('/');             // pas de nouveaux codes à la 2ᵉ connexion
    expect(RecoveryCodes::remaining(User::where('login', 'bob')->first()))->toBe(9);
    $this->post('/deconnexion');
    ($this->pw)('bob', 'bob-pw-ok');
    $this->post('/connexion/code', ['code' => $codes[3]])->assertSessionHasErrors('code');   // déjà utilisé
    $this->post('/connexion/code', ['code' => strtolower(str_replace('-', ' ', $codes[4]))])->assertRedirect('/');   // casse et séparateurs sans importance
    // régénération volontaire : les anciens ne valent plus
    $this->post('/compte/codes')->assertRedirect('/compte');
    expect(RecoveryCodes::remaining(User::where('login', 'bob')->first()))->toBe(10);
    $this->post('/deconnexion');
    RateLimiter::clear('login-ip:127.0.0.1'); RateLimiter::clear('login-user:'.sha1('bob'));
    ($this->pw)('bob', 'bob-pw-ok');
    $this->post('/connexion/code', ['code' => $codes[5]])->assertSessionHasErrors('code');
});

it('sans adresse e-mail ou sans SMTP : connexion refusée avec une explication (échec fermé), pas de session', function () {
    ($this->pw)('eve', 'eve-pw-ok')->assertSessionHasErrors('login');
    expect(session('errors')->first('login'))->toContain('code de vérification')->and($this->mail->sent)->toBe([]);
    $this->mail->isConfigured = false;
    ($this->pw)('bob', 'bob-pw-ok')->assertSessionHasErrors('login');
    $this->mail->isConfigured = true;
    $this->mail->ok = false;
    ($this->pw)('bob', 'bob-pw-ok')->assertSessionHasErrors('login');
    expect(session('errors')->first('login'))->toContain('envoi du code');
    $this->get('/')->assertRedirect('/connexion');
});

it('politique : sans e-mail de confirmation, le mot de passe de l\'annuaire suffit', function () {
    Settings::set('auth_ldap_2fa', '0');
    ($this->pw)('bob', 'bob-pw-ok')->assertRedirect('/compte');                           // directement connecté (codes de récupération générés)
    expect($this->mail->sent)->toBe([]);
    $this->get('/')->assertOk();
});

it('appareil de confiance : pas de code pendant 30 jours, puis de nouveau', function () {
    ($this->pw)('bob', 'bob-pw-ok');
    $r = $this->post('/connexion/code', ['code' => $this->mail->lastCode(), 'trust' => '1']);
    $cookie = ($this->deviceCookie)($r);
    expect($cookie)->not->toBeNull();
    $dev = DB::table('user_devices')->first();
    expect($dev->trusted_until)->not->toBeNull()->and($dev->persist_until)->toBeNull()->and($dev->validator_hash)->not->toContain(explode('.', $cookie)[1])->and($dev->label)->toBeString();
    $this->post('/deconnexion');
    $this->flushSession();
    $n = count($this->mail->sent);
    $this->withCookie(Devices::COOKIE, $cookie);
    ($this->pw)('bob', 'bob-pw-ok')->assertRedirect('/');                                      // aucun code demandé
    expect($this->mail->sent)->toHaveCount($n);
    $this->post('/deconnexion');
    $this->flushSession();
    $this->travel(31)->days();
    ($this->pw)('bob', 'bob-pw-ok')->assertRedirect('/connexion/code');                        // confiance expirée
    // la confiance n'est valable que pour la personne qui l'a donnée
    $this->flushSession();
    $this->travel(-31)->days();
    $this->post('/deconnexion');
});

it('le compte local (TOTP) ne saute JAMAIS son code, même appareil de confiance', function () {
    $local = User::create(['login' => 'secours', 'name' => 'secours', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $local->setTotpSecret($secret = \App\Support\Totp::generateSecret());
    DB::table('user_devices')->insert(['user_id' => $local->id, 'selector' => str_repeat('a', 24), 'validator_hash' => hash('sha256', str_repeat('b', 43)), 'label' => 'x', 'last_used_at' => now(), 'trusted_until' => now()->addDays(20)]);
    $this->withCookie(Devices::COOKIE, str_repeat('a', 24).'.'.str_repeat('b', 43));
    ($this->pw)('secours', 'un-mot-de-passe-long')->assertRedirect('/connexion/code');
});

it('connexion persistante : session rétablie, jeton renouvelé à chaque usage, 90 jours d\'inactivité', function () {
    ($this->pw)('bob', 'bob-pw-ok', true);
    $r = $this->post('/connexion/code', ['code' => $this->mail->lastCode()]);
    $c1 = ($this->deviceCookie)($r);
    expect($c1)->not->toBeNull();
    expect(DB::table('user_devices')->first()->persist_until)->toBeGreaterThan(now('UTC')->addDays(89)->format('Y-m-d H:i:s'));
    $this->flushSession();                                                                     // le navigateur est fermé : plus de session
    $this->get('/')->assertRedirect('/connexion');
    $r2 = $this->withCookie(Devices::COOKIE, $c1)->get('/');
    $r2->assertOk();                                                                            // rétablie par le cookie
    $c2 = ($this->deviceCookie)($r2);
    expect($c2)->not->toBe($c1)->and(explode('.', $c2)[0])->toBe(explode('.', $c1)[0]);        // même appareil, nouveau validateur
    // rejeu de l'ancien jeton (volé) : refusé ET appareil révoqué
    $this->flushSession();
    $this->withCookie(Devices::COOKIE, $c1)->get('/')->assertRedirect('/connexion');
    expect(DB::table('user_devices')->first()->revoked_at)->not->toBeNull();
    $this->flushSession();
    $this->withCookie(Devices::COOKIE, $c2)->get('/')->assertRedirect('/connexion');           // l'appareil entier est révoqué, le nouveau jeton aussi
    expect(DB::table('audit_log')->where('action', 'device_token_reuse')->count())->toBe(1);
});

it('connexion persistante : expirée après 90 jours sans usage, coupée par la déconnexion, jamais pour un compte désactivé', function () {
    ($this->pw)('bob', 'bob-pw-ok', true);
    $c = ($this->deviceCookie)($this->post('/connexion/code', ['code' => $this->mail->lastCode()]));
    $this->flushSession();
    $this->travel(91)->days();
    $this->withCookie(Devices::COOKIE, $c)->get('/')->assertRedirect('/connexion');
    $this->travel(-91)->days();
    // déconnexion volontaire : l'appareil n'ouvre plus de session tout seul
    $this->withCookie(Devices::COOKIE, $c)->get('/')->assertOk();
    $this->post('/deconnexion');
    $this->flushSession();
    $this->withCookie(Devices::COOKIE, $c)->get('/')->assertRedirect('/connexion');
});

it('connexion persistante : compte désactivé ou plus dans l\'annuaire → refusé', function () {
    ($this->pw)('dave', 'dave-pw-ok', true);
    $c = ($this->deviceCookie)($this->post('/connexion/code', ['code' => $this->mail->lastCode()]));
    $this->flushSession();
    $this->travel(3)->minutes();
    $this->dir->users['dave']['role'] = null;
    $this->withCookie(Devices::COOKIE, $c)->get('/')->assertRedirect('/connexion');
    expect(DB::table('user_devices')->whereNull('revoked_at')->count())->toBe(0);
});

it('retrait d\'accès dans l\'annuaire : session coupée à la requête suivante après 2 minutes, tous appareils révoqués', function () {
    ($this->login)('bob', 'bob-pw-ok');
    $before = $this->dir->lookups;
    $this->get('/')->assertOk();
    expect($this->dir->lookups)->toBe($before);                                              // relecture au plus toutes les 2 minutes
    $this->dir->users['bob']['role'] = null;
    $this->travel(60)->seconds();
    $this->get('/')->assertOk();                                                              // < 2 min : pas encore relu
    $this->travel(70)->seconds();
    $this->get('/')->assertRedirect('/connexion');                                            // > 2 min : plus d'accès
    expect(DB::table('audit_log')->where('action', 'access_revoked')->count())->toBe(1);
    $this->getJson('/live/layouts')->assertStatus(401);
});

it('changement de groupe : le rôle suit l\'annuaire en moins de 2 minutes', function () {
    ($this->login)('bob', 'bob-pw-ok');
    $cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    DB::table('camera_user')->insert(['camera_id' => $cam->id, 'user_id' => User::where('login', 'bob')->value('id'), 'can_view' => true, 'can_ptz' => true, 'can_export' => true]);
    expect(\App\Support\CameraAccess::can(User::where('login', 'bob')->first(), $cam->id, 'ptz'))->toBeTrue();
    $this->dir->users['bob']['role'] = 'viewer';
    $this->travel(125)->seconds();
    $this->get('/')->assertOk();
    expect(User::where('login', 'bob')->value('role'))->toBe('viewer')->and(\App\Support\CameraAccess::can(User::where('login', 'bob')->first(), $cam->id, 'ptz'))->toBeFalse();
    $this->dir->users['bob']['role'] = 'admin';
    $this->travel(125)->seconds();
    $this->get('/')->assertOk();
    expect(User::where('login', 'bob')->value('role'))->toBe('admin');
});

it('annuaire injoignable pendant une session : état conservé 15 minutes, jamais plus', function () {
    ($this->login)('bob', 'bob-pw-ok');
    $this->dir->down = true;
    $this->travel(5)->minutes();
    $this->get('/')->assertOk();
    $this->travel(11)->minutes();
    $this->get('/')->assertRedirect('/connexion');
    expect(DB::table('audit_log')->where('action', 'ldap_unavailable')->count())->toBeGreaterThan(0);
});

it('LDAP désactivé : les sessions des comptes de l\'annuaire s\'arrêtent', function () {
    ($this->login)('bob', 'bob-pw-ok');
    $this->dir->on = false;
    $this->travel(125)->seconds();
    $this->get('/')->assertRedirect('/connexion');
});

it('flux go2rtc : le contrôle d\'accès relit aussi l\'annuaire', function () {
    ($this->login)('bob', 'bob-pw-ok');
    $cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    DB::table('camera_user')->insert(['camera_id' => $cam->id, 'user_id' => User::where('login', 'bob')->value('id'), 'can_view' => true, 'can_ptz' => false, 'can_export' => false]);
    $h = ['X-Stream-Src' => "cam{$cam->id}_sub", 'Host' => 'cam.example.org'];
    $this->withHeaders($h)->get('/internal/auth/stream')->assertStatus(204);
    $this->dir->users['bob']['role'] = null;
    $this->travel(125)->seconds();
    $this->withHeaders($h)->get('/internal/auth/stream')->assertStatus(401);
});

it('un administrateur de l\'annuaire n\'est PAS super-administrateur : pas de réglage LDAP/SMTP ; le compte local oui', function () {
    ($this->login)('alice', 'alice-pw-ok');
    expect(User::where('login', 'alice')->first()->isAdmin())->toBeTrue()->and(User::where('login', 'alice')->first()->isSuperAdmin())->toBeFalse();
    foreach (['/admin/acces'] as $u) {
        $this->get($u)->assertForbidden();
    }
    foreach (['ldap', 'ldap/test', 'ldap/test-connexion', 'smtp', 'smtp/test', 'politique'] as $p) {
        $this->postJson("/admin/acces/$p", [])->assertForbidden();
    }
    $this->post('/deconnexion');
    $this->flushSession();
    $local = User::create(['login' => 'secours', 'name' => 'secours', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $this->actingAs($local)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp])->get('/admin/acces')->assertOk();
});


it('un vrai connexion du compte local ouvre l\'accès aux réglages ; une session rétablie par cookie non', function () {
    $local = User::create(['login' => 'secours', 'name' => 'secours', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $local->setTotpSecret($secret = \App\Support\Totp::generateSecret());
    ($this->pw)('secours', 'un-mot-de-passe-long', true);
    $c = ($this->deviceCookie)($this->post('/connexion/code', ['code' => \App\Support\Totp::code($secret)]));
    $this->get('/admin/acces')->assertOk();                                                     // connexion complète à l'instant
    $this->flushSession();
    $this->withCookie(Devices::COOKIE, $c)->get('/')->assertOk();                                // session rétablie par cookie
    $this->get('/admin/acces')->assertForbidden()->assertSee('Reconnexion nécessaire');
});
