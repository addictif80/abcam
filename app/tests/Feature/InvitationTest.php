<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Invitations;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrinv'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Settings::set('domain', 'cam.exemple.fr');
    Cache::flush();
    RateLimiter::clear('login-ip:127.0.0.1');
    $this->dir = new FakeDirectory;
    $this->dir->users = [
        'alice' => ['pw' => 'alice-pw-ok', 'role' => 'admin', 'email' => 'alice@example.com', 'name' => 'Alice Admin'],
        'bob' => ['pw' => 'bob-pw-ok', 'role' => 'user', 'email' => 'bob@example.com', 'name' => 'Bob Utilisateur'],
        'dave' => ['pw' => 'dave-pw-ok', 'role' => 'viewer', 'email' => 'dave@example.com', 'name' => 'Dave Lecteur'],
        'carol' => ['pw' => 'carol-pw-ok', 'role' => null, 'email' => 'carol@example.com'],
        'frank' => ['pw' => 'f', 'role' => 'user', 'email' => 'dup@example.com'], 'grace' => ['pw' => 'g', 'role' => 'user', 'email' => 'dup@example.com'],
    ];
    $this->mail = new FakeMailer;
    app()->instance(\App\Support\Directory\Directory::class, $this->dir);
    app()->instance(\App\Support\Mail\MailSender::class, $this->mail);
    $mk = fn ($l, $role, $src = 'local') => User::create(['login' => $l, 'name' => $l, 'source' => $src, 'role' => $role, 'password' => 'un-mot-de-passe-long', 'groups_checked_at' => now()]);
    $this->super = $mk('secours', 'admin'); $this->ladmin = $mk('ladmin', 'admin', 'ldap'); $this->user = $mk('usr', 'user'); $this->viewer = $mk('vue', 'viewer');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->c1 = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->c2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    $this->invite = fn (string $email, array $rights = null) => test()->postJson('/invitations', ['email' => $email, 'rights' => $rights ?? [['camera_id' => $this->c1->id, 'ptz' => true, 'export' => false], ['camera_id' => $this->c2->id, 'ptz' => false, 'export' => true]]]);
    $this->tokenOf = function () {
        preg_match('#https://cam\.exemple\.fr/invitation/([A-Za-z0-9_-]{43})#', end($this->mail->sent)['body'], $m);

        return $m[1] ?? null;
    };
    $this->pw = fn (string $login, string $pw) => test()->post('/connexion', ['login' => $login, 'password' => $pw]);
    $this->fullLogin = function (string $login, string $pw) {
        ($this->pw)($login, $pw)->assertRedirect('/connexion/code');

        return test()->post('/connexion/code', ['code' => $this->mail->lastCode()]);
    };
    $this->anon = function () {
        auth()->logout();
        $this->flushSession();
    };
});

it('droits : administrateurs seulement ; les autres ne peuvent ni lister ni inviter', function () {
    $this->get('/invitations')->assertRedirect('/connexion');
    foreach ([$this->user, $this->viewer] as $u) {
        ($this->as)($u);
        $this->get('/invitations')->assertForbidden();
        $this->getJson('/invitations/liste')->assertForbidden();
        ($this->invite)('bob@example.com')->assertForbidden();
        $this->postJson('/invitations/obligation', ['required' => true])->assertForbidden();
    }
    expect($this->mail->sent)->toBe([])->and(DB::table('invitations')->count())->toBe(0);
    ($this->as)($this->ladmin);
    $this->get('/invitations')->assertOk()->assertSee('Invitations')->assertDontSee('Exiger une invitation');
    $this->postJson('/invitations/obligation', ['required' => true])->assertForbidden();                                       // super-administrateur seulement
    ($this->as)($this->super);
    $this->get('/invitations')->assertOk()->assertSee('Exiger une invitation');
});

it('invitation : adresse vérifiée dans l\'annuaire, e-mail clair, jeton jamais stocké', function () {
    ($this->as)($this->ladmin);
    ($this->invite)('  Bob@Example.COM ')->assertOk()->assertJsonPath('login', 'bob')->assertJsonPath('name', 'Bob Utilisateur');
    expect($this->mail->sent)->toHaveCount(1);
    $m = $this->mail->sent[0];
    $token = ($this->tokenOf)();
    expect($m['to'])->toBe('bob@example.com')->and($m['subject'])->toBe('Invitation à NVR')->and($token)->not->toBeNull();
    expect($m['body'])->toContain('Bonjour Bob Utilisateur')->toContain('identifiant : bob')->toContain('ne peut servir qu\'une fois')->toContain('Il ne donne accès à rien sans votre mot de passe')->toContain('Si vous n\'attendiez pas ce message')
        ->not->toContain('mot de passe :')->not->toContain('bob-pw-ok');
    $row = DB::table('invitations')->first();
    expect($row->token_hash)->toBe(hash('sha256', $token))->and(json_encode($row))->not->toContain($token)->and($row->email)->toBe('bob@example.com')->and($row->login)->toBe('bob');
    expect(\Carbon\CarbonImmutable::parse($row->expires_at, 'UTC')->diffInHours(now('UTC'), true))->toBeGreaterThan(47)->toBeLessThan(49);                // 48 h
    expect(DB::table('audit_log')->where('action', 'invitation_sent')->count())->toBe(1)->and(DB::table('audit_log')->pluck('detail')->implode(' '))->not->toContain($token);
});

it('invitation refusée : adresse inconnue, hors groupe, ambiguë, déjà un compte, déjà invitée, SMTP ou annuaire absents', function () {
    ($this->as)($this->ladmin);
    ($this->invite)('inconnu@example.com')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Aucun compte') && str_contains($m, 'ne crée jamais de compte'));
    ($this->invite)('carol@example.com')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'aucun groupe NVR'));
    ($this->invite)('dup@example.com')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Plusieurs comptes'));
    ($this->invite)('alice@example.com')->assertStatus(403);                                                                   // administrateur de l'annuaire : seul le super-administrateur invite un administrateur
    User::create(['login' => 'dave', 'name' => 'Dave', 'source' => 'ldap', 'role' => 'viewer', 'email' => 'dave@example.com', 'password' => 'x'.bin2hex(random_bytes(8))]);
    ($this->invite)('dave@example.com')->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'déjà un compte'));
    foreach (['pas-un-mail', '', 'a@b', "bob@example.com\r\nBcc: x@y.z", 'bob@example.com,eve@example.com', str_repeat('a', 250).'@example.com'] as $bad) {
        ($this->invite)($bad)->assertStatus(422);
    }
    expect($this->mail->sent)->toBe([]);
    ($this->invite)('bob@example.com')->assertOk();
    ($this->invite)('bob@example.com')->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'déjà en attente'));
    expect(DB::table('invitations')->count())->toBe(1);
    $this->mail->isConfigured = false;
    ($this->invite)('dave@example.com')->assertStatus(409);
    $this->mail->isConfigured = true;
    $this->dir->on = false;
    ($this->invite)('dave@example.com')->assertStatus(409);
    $this->dir->on = true; $this->dir->down = true;
    ($this->invite)('dave@example.com')->assertStatus(503);
    $this->dir->down = false; Settings::set('domain', '');
    $this->dir->users['hugo'] = ['pw' => 'h', 'role' => 'user', 'email' => 'hugo@example.com'];
    ($this->invite)('hugo@example.com')->assertStatus(502);
    expect(DB::table('invitations')->count())->toBe(1);                                                                          // l'invitation sans lien possible n'est pas conservée
});

it('super-administrateur : peut inviter un compte administrateur de l\'annuaire', function () {
    ($this->as)($this->super);
    ($this->invite)('alice@example.com', [])->assertOk();
    expect(DB::table('invitations')->where('login', 'alice')->exists())->toBeTrue();
});

it('e-mail non parti : rien n\'est conservé et l\'erreur est claire', function () {
    ($this->as)($this->ladmin);
    $this->mail->ok = false;
    ($this->invite)('bob@example.com')->assertStatus(502)->assertJsonPath('message', fn ($m) => str_contains($m, 'n\'a pas pu être envoyé'));
    expect(DB::table('invitations')->count())->toBe(0);
});

it('droits préparés : validation (caméras existantes, pas de doublon)', function () {
    ($this->as)($this->ladmin);
    foreach ([[['camera_id' => 9999, 'ptz' => false, 'export' => false]], [['camera_id' => $this->c1->id, 'ptz' => false, 'export' => false], ['camera_id' => $this->c1->id, 'ptz' => true, 'export' => false]], [['camera_id' => $this->c1->id]]] as $bad) {
        ($this->invite)('bob@example.com', $bad)->assertStatus(422);
    }
    expect($this->mail->sent)->toBe([]);
});

it('parcours complet : lien → connexion avec le compte de l\'annuaire → droits appliqués → accueil guidé ; usage unique', function () {
    ($this->as)($this->ladmin);
    ($this->invite)('bob@example.com')->assertOk();
    $token = ($this->tokenOf)();
    ($this->anon)();
    $page = $this->get("/invitation/{$token}")->assertOk()->assertSee('Bienvenue Bob Utilisateur')->assertSee('identifiant : ', false)->assertSee('2 caméras');
    expect($page->getContent())->not->toContain('Entrée')->not->toContain('Jardin');                                          // aucun nom de caméra avant la connexion
    $this->post('/invitation/connexion')->assertRedirect('/connexion');
    expect(User::where('login', 'bob')->exists())->toBeFalse();                                                                 // le lien seul ne crée rien
    $r = ($this->fullLogin)('bob', 'bob-pw-ok');
    $r->assertRedirect('/compte');                                                                                              // premier passage : codes de récupération, puis la suite guidée
    $this->get('/compte')->assertSee('la suite', false);
    $bob = User::where('login', 'bob')->first();
    $rights = DB::table('camera_user')->where('user_id', $bob->id)->get()->keyBy('camera_id');
    expect($rights)->toHaveCount(2)->and((bool) $rights[$this->c1->id]->can_ptz)->toBeTrue()->and((bool) $rights[$this->c1->id]->can_export)->toBeFalse()->and((bool) $rights[$this->c2->id]->can_export)->toBeTrue()
        ->and((bool) $rights[$this->c2->id]->can_view)->toBeTrue();
    expect(DB::table('invitations')->value('used_at'))->not->toBeNull()->and(DB::table('audit_log')->where('action', 'invitation_accepted')->count())->toBe(1);
    $this->get('/bienvenue')->assertOk()->assertSee('Bienvenue Bob Utilisateur')->assertSee('Entrée · PTZ')->assertSee('Jardin · export')->assertSee("Sur l'écran d'accueil", false);
    // usage unique : le même lien ne sert plus
    ($this->anon)();
    $this->get("/invitation/{$token}")->assertNotFound()->assertSee('Invitation invalide ou expirée');
    expect(DB::table('camera_user')->where('user_id', $bob->id)->count())->toBe(2);
});

it('après les codes de récupération déjà notés (connexion suivante), l\'accueil s\'ouvre directement', function () {
    ($this->as)($this->ladmin);
    $u = User::create(['login' => 'dave', 'name' => 'Dave', 'source' => 'ldap', 'role' => 'viewer', 'email' => 'dave@example.com', 'password' => 'x'.bin2hex(random_bytes(8))]);
    \App\Support\Auth\RecoveryCodes::regenerate($u);
    DB::table('invitations')->insert(['email' => 'dave@example.com', 'login' => 'dave', 'name' => 'Dave', 'token_hash' => hash('sha256', $t = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')), 'rights' => json_encode([['camera_id' => $this->c1->id, 'ptz' => true, 'export' => true]]),
        'created_at' => now('UTC'), 'expires_at' => now('UTC')->addHours(48), 'sends' => 1]);
    ($this->anon)();
    $this->get("/invitation/{$t}")->assertOk();
    ($this->fullLogin)('dave', 'dave-pw-ok')->assertRedirect('/bienvenue');
    $row = DB::table('camera_user')->where('user_id', $u->id)->first();
    expect((bool) $row->can_view)->toBeTrue()->and((bool) $row->can_ptz)->toBeFalse()->and((bool) $row->can_export)->toBeFalse();       // « lecteur » : jamais PTZ ni export, même demandés
});

it('connexion déjà ouverte avec le bon compte : droits appliqués tout de suite ; avec un autre compte : refus', function () {
    ($this->as)($this->ladmin);
    ($this->invite)('bob@example.com')->assertOk();
    $token = ($this->tokenOf)();
    ($this->anon)();
    ($this->fullLogin)('bob', 'bob-pw-ok');                                                                                    // connexion ordinaire, sans passer par le lien
    $bob = User::where('login', 'bob')->first();
    expect(DB::table('camera_user')->where('user_id', $bob->id)->count())->toBe(0);                                          // le lien n'a pas été ouvert : rien appliqué
    $this->get("/invitation/{$token}")->assertRedirect('/bienvenue');
    expect(DB::table('camera_user')->where('user_id', $bob->id)->count())->toBe(2)->and(DB::table('invitations')->value('used_at'))->not->toBeNull();
    // un autre compte connecté ne peut pas consommer l'invitation d'un tiers
    ($this->as)($this->ladmin);
    ($this->invite)('dave@example.com')->assertOk();
    $t2 = ($this->tokenOf)();
    ($this->as)($this->user);
    $this->get("/invitation/{$t2}")->assertForbidden()->assertSee('destinée à un autre compte');
    expect(DB::table('invitations')->where('login', 'dave')->value('used_at'))->toBeNull();
});

it('un autre compte qui se connecte après avoir ouvert le lien ne reçoit aucun droit, et l\'invitation reste en attente', function () {
    ($this->as)($this->ladmin);
    ($this->invite)('bob@example.com')->assertOk();
    $token = ($this->tokenOf)();
    ($this->anon)();
    $this->get("/invitation/{$token}")->assertOk();
    ($this->fullLogin)('dave', 'dave-pw-ok');                                                                                  // quelqu'un d'autre, avec SON mot de passe
    $dave = User::where('login', 'dave')->first();
    expect(DB::table('camera_user')->where('user_id', $dave->id)->count())->toBe(0)->and(DB::table('invitations')->value('used_at'))->toBeNull();
    expect(DB::table('audit_log')->where('action', 'invitation_not_applied')->count())->toBe(1);
});

it('adresse de l\'annuaire modifiée depuis l\'invitation : droits non appliqués', function () {
    ($this->as)($this->ladmin);
    ($this->invite)('bob@example.com')->assertOk();
    $token = ($this->tokenOf)();
    $this->dir->users['bob']['email'] = 'bob.autre@example.com';
    ($this->anon)();
    $this->get("/invitation/{$token}")->assertOk();
    ($this->fullLogin)('bob', 'bob-pw-ok');
    $bob = User::where('login', 'bob')->first();
    expect(DB::table('camera_user')->where('user_id', $bob->id)->count())->toBe(0)->and(DB::table('invitations')->value('used_at'))->toBeNull();
});

it('liens invalides : inconnu, mal formé, expiré, révoqué ; même réponse pour tous', function () {
    ($this->as)($this->ladmin);
    ($this->invite)('bob@example.com')->assertOk();
    $token = ($this->tokenOf)();
    $id = DB::table('invitations')->value('id');
    ($this->anon)();
    foreach ([str_repeat('a', 43), 'trop-court', str_repeat('A', 43), "{$token}x", 'a/b', '%00'] as $bad) {
        $r = $this->get('/invitation/'.rawurlencode($bad));
        expect($r->status())->toBeIn([404]);
    }
    DB::table('invitations')->where('id', $id)->update(['expires_at' => now('UTC')->subMinute()]);
    $this->get("/invitation/{$token}")->assertNotFound()->assertSee('Invitation invalide ou expirée');
    DB::table('invitations')->where('id', $id)->update(['expires_at' => now('UTC')->addHour(), 'revoked_at' => now('UTC')]);
    $a = $this->get("/invitation/{$token}");
    $b = $this->get('/invitation/'.str_repeat('z', 43));
    expect($a->status())->toBe(404)->and($a->getContent())->toBe($b->getContent());                                           // révoquée = inconnue : rien à deviner
    expect(User::where('login', 'bob')->exists())->toBeFalse();
});

it('renvoi : nouveau lien (l\'ancien cesse), délai minimal, nombre maximal ; révocation', function () {
    ($this->as)($this->ladmin);
    ($this->invite)('bob@example.com')->assertOk();
    $t1 = ($this->tokenOf)(); $id = DB::table('invitations')->value('id');
    $this->postJson("/invitations/{$id}/renvoyer")->assertStatus(429);                                                         // trop tôt
    DB::table('invitations')->where('id', $id)->update(['last_sent_at' => now('UTC')->subMinutes(10)]);
    $this->postJson("/invitations/{$id}/renvoyer")->assertOk();
    $t2 = ($this->tokenOf)();
    expect($t2)->not->toBe($t1)->and($this->mail->sent)->toHaveCount(2);
    ($this->anon)();
    $this->get("/invitation/{$t1}")->assertNotFound();
    $this->get("/invitation/{$t2}")->assertOk();
    ($this->as)($this->ladmin);
    DB::table('invitations')->where('id', $id)->update(['last_sent_at' => now('UTC')->subMinutes(10), 'sends' => Invitations::MAX_SENDS]);
    $this->postJson("/invitations/{$id}/renvoyer")->assertStatus(429)->assertJsonPath('message', fn ($m) => str_contains($m, 'maximal'));
    $this->postJson("/invitations/{$id}/revoquer")->assertOk();
    ($this->anon)();
    $this->get("/invitation/{$t2}")->assertNotFound();
    ($this->as)($this->ladmin);
    $this->postJson("/invitations/{$id}/renvoyer")->assertStatus(409);
    ($this->invite)('bob@example.com')->assertOk();                                                                            // nouvelle invitation possible après révocation
});

it('un administrateur de l\'annuaire ne gère pas l\'invitation d\'un compte administrateur', function () {
    ($this->as)($this->super);
    ($this->invite)('alice@example.com', [])->assertOk();
    $id = DB::table('invitations')->value('id');
    User::create(['login' => 'alice', 'name' => 'Alice', 'source' => 'ldap', 'role' => 'admin', 'email' => 'alice@example.com', 'password' => 'x'.bin2hex(random_bytes(8))]);
    ($this->as)($this->ladmin);
    $this->postJson("/invitations/{$id}/revoquer")->assertForbidden();
    expect(DB::table('invitations')->value('revoked_at'))->toBeNull();
});

it('invitation obligatoire pour les nouveaux comptes : refus sans lien, accepté avec le bon lien, comptes existants inchangés', function () {
    ($this->as)($this->super);
    $this->postJson('/invitations/obligation', ['required' => true])->assertOk();
    expect(Settings::get('invite_required'))->toBe('1');
    $existing = User::create(['login' => 'dave', 'name' => 'Dave', 'source' => 'ldap', 'role' => 'viewer', 'email' => 'dave@example.com', 'password' => 'x'.bin2hex(random_bytes(8))]);
    ($this->invite)('bob@example.com')->assertOk();
    $token = ($this->tokenOf)();
    ($this->anon)();
    $r = ($this->pw)('bob', 'bob-pw-ok');                                                                                       // pas passé par le lien
    $r->assertSessionHasErrors('login');
    expect(session('errors')->first('login'))->toContain('nécessite une invitation')->and(User::where('login', 'bob')->exists())->toBeFalse()->and($this->mail->sent)->toHaveCount(1);   // aucun code envoyé
    ($this->pw)('bob', 'faux')->assertSessionHasErrors('login');
    expect(session('errors')->first('login'))->toBe('Identifiant ou mot de passe incorrect.');                                    // mauvais mot de passe : message habituel, rien ne fuit sur l'obligation
    ($this->pw)('dave', 'dave-pw-ok')->assertRedirect('/connexion/code');                                                       // compte déjà existant : comme avant
    ($this->anon)();
    $this->get("/invitation/{$token}")->assertOk();
    ($this->pw)('dave', 'dave-pw-ok');                                                                                          // un autre compte avec le lien de bob : toujours rien pour lui (il existe déjà) 
    ($this->anon)();
    $this->get("/invitation/{$token}")->assertOk();
    ($this->fullLogin)('bob', 'bob-pw-ok')->assertRedirect('/compte');
    expect(User::where('login', 'bob')->exists())->toBeTrue()->and(DB::table('camera_user')->where('user_id', User::where('login', 'bob')->value('id'))->count())->toBe(2);
    // un compte neuf avec le lien d'un autre reste refusé
    ($this->anon)();
    ($this->as)($this->ladmin);
    $this->dir->users['zoe'] = ['pw' => 'zoe-pw-ok', 'role' => 'user', 'email' => 'zoe@example.com'];
    ($this->invite)('zoe@example.com')->assertOk();
    $tz = ($this->tokenOf)();
    ($this->anon)();
    $this->get("/invitation/{$tz}")->assertOk();
    $this->dir->users['yan'] = ['pw' => 'yan-pw-ok', 'role' => 'user', 'email' => 'yan@example.com'];
    ($this->pw)('yan', 'yan-pw-ok')->assertSessionHasErrors('login');
    expect(User::where('login', 'yan')->exists())->toBeFalse();
});

it('limitation de débit sur le lien public ; nettoyage des invitations anciennes', function () {
    ($this->anon)();
    $codes = [];
    for ($i = 0; $i < 33; $i++) {
        $codes[] = $this->get('/invitation/'.str_repeat('q', 43))->status();
    }
    expect($codes[0])->toBe(404)->and(end($codes))->toBe(429);
    $old = ['email' => 'a@example.com', 'login' => 'a', 'rights' => '[]', 'created_at' => now('UTC')->subDays(200), 'sends' => 1];
    DB::table('invitations')->insert([$old + ['token_hash' => str_repeat('1', 64), 'expires_at' => now('UTC')->subDays(100)], $old + ['token_hash' => str_repeat('2', 64), 'expires_at' => now('UTC')->addDay()]]);
    expect(Invitations::purge())->toBe(1)->and(DB::table('invitations')->count())->toBe(1);
});

it('liste : statuts et caméras préparées, sans jeton ni empreinte', function () {
    ($this->as)($this->ladmin);
    ($this->invite)('bob@example.com')->assertOk();
    $raw = $this->getJson('/invitations/liste')->assertOk()->getContent();
    $j = json_decode($raw, true)['invitations'][0];
    expect($j['status'])->toBe('pending')->and($j['by'])->toBe('ladmin')->and($j['cameras'])->toBe(['Entrée (PTZ)', 'Jardin (export)']);
    expect($raw)->not->toContain('token')->not->toContain(hash('sha256', ($this->tokenOf)()));
});
