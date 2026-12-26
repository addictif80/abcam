<?php

use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvraa'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->super = User::create(['login' => 'secours', 'name' => 'secours', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $this->user = User::create(['login' => 'u', 'name' => 'u', 'source' => 'local', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    $this->ldapAdmin = User::create(['login' => 'ladmin', 'name' => 'ladmin', 'source' => 'ldap', 'role' => 'admin', 'password' => 'x'.bin2hex(random_bytes(10)), 'groups_checked_at' => now()]);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->ldap = ['enabled' => true, 'host' => '100.64.1.2', 'port' => '636', 'security' => 'ldaps', 'tls_verify' => false, 'base_dn' => 'dc=exemple,dc=local',
        'bind_dn' => 'uid=nvr,cn=users,dc=exemple,dc=local', 'bind_password' => 'secret-service-123'];
    $this->smtp = ['host' => '192.168.1.9', 'port' => '587', 'security' => 'starttls', 'tls_verify' => false, 'username' => 'mailer', 'password' => 'mot-de-passe-smtp-456', 'from' => 'nvr@example.com', 'from_name' => 'NVR'];
});

it('réglages LDAP/SMTP : super-administrateur seulement', function () {
    $this->get('/admin/acces')->assertRedirect('/connexion');
    foreach ([$this->user, $this->ldapAdmin] as $u) {
        ($this->as)($u);
        $this->get('/admin/acces')->assertForbidden();
        $this->postJson('/admin/acces/ldap', $this->ldap)->assertForbidden();
        $this->postJson('/admin/acces/smtp', $this->smtp)->assertForbidden();
        $this->postJson('/admin/acces/ldap/test', $this->ldap)->assertForbidden();
        $this->postJson('/admin/acces/smtp/test', $this->smtp + ['to' => 'a@b.c'])->assertForbidden();
    }
    expect(Settings::has('ldap_host'))->toBeFalse();
    ($this->as)($this->super);
    $this->get('/admin/acces')->assertOk()->assertSee('Annuaire LDAP')->assertSee('Messagerie (SMTP)');
});

it('LDAP : enregistre, chiffre le mot de passe du compte de service, ne le renvoie jamais, le conserve si le champ est vide', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/acces/ldap', $this->ldap)->assertOk();
    expect(Settings::get('ldap_host'))->toBe('100.64.1.2')->and(Settings::get('ldap_tls_verify'))->toBe('0')->and(Settings::get('ldap_enabled'))->toBe('1')->and(Settings::get('ldap_group_admin'))->toBe('nvr_admins');
    $raw = DB::table('settings')->where('key', 'ldap_bind_password')->first();
    expect($raw->is_secret)->toBe(1)->and($raw->value)->toStartWith('v2:k1:')->not->toContain('secret-service-123')->and(Settings::get('ldap_bind_password'))->toBe('secret-service-123');
    $html = $this->get('/admin/acces')->getContent();
    expect($html)->not->toContain('secret-service-123')->toContain('enregistré : laisser vide')->and(preg_match('/id="l_pw"[^>]*value=/', $html))->toBe(0);
    $this->postJson('/admin/acces/ldap', array_merge($this->ldap, ['bind_password' => '', 'host' => '100.64.1.3']))->assertOk();
    expect(Settings::get('ldap_bind_password'))->toBe('secret-service-123')->and(Settings::get('ldap_host'))->toBe('100.64.1.3');
    $this->postJson('/admin/acces/ldap', array_merge($this->ldap, ['bind_password' => 'nouveau-secret-789']))->assertOk();
    expect(Settings::get('ldap_bind_password'))->toBe('nouveau-secret-789');
    expect(DB::table('audit_log')->where('action', 'ldap_settings_changed')->count())->toBe(3);
    expect(json_encode(DB::table('audit_log')->get()))->not->toContain('secret');         // jamais de secret dans le journal
});

it('LDAP : ne pas vérifier le certificat n\'est accepté que pour un réseau privé / Tailscale', function (string $host, int $expected) {
    ($this->as)($this->super);
    $this->postJson('/admin/acces/ldap', array_merge($this->ldap, ['host' => $host, 'tls_verify' => false]))->assertStatus($expected);
    if ($expected === 422) {
        $this->postJson('/admin/acces/ldap', array_merge($this->ldap, ['host' => $host, 'tls_verify' => true]))->assertOk();      // vérifié : autorisé partout
    }
})->with([['100.101.102.103', 200], ['192.168.1.20', 200], ['10.1.2.3', 200], ['172.16.5.5', 200], ['127.0.0.1', 200], ['fd7a:115c:a1e0::1', 200], ['8.8.8.8', 422], ['93.184.216.34', 422], ['100.128.0.1', 422], ['172.32.0.1', 422], ['2606:4700::1111', 422], ['nom-qui-ne-se-resout-pas.invalid', 422]]);

it('LDAP : validation stricte des entrées', function (array $over) {
    ($this->as)($this->super);
    $this->postJson('/admin/acces/ldap', array_merge($this->ldap, $over))->assertStatus(422);
    expect(Settings::has('ldap_host'))->toBeFalse();
})->with([
    [['host' => '']], [['host' => 'ldaps://x']], [['host' => "a b"]], [['port' => '0']], [['port' => '70000']], [['port' => 'abc']], [['security' => 'none']], [['security' => 'ldap']],
    [['base_dn' => '']], [['base_dn' => 'pas-un-dn']], [['bind_dn' => '']], [['user_filter' => '(uid=*)']], [['user_filter' => '(uid={login})(uid={login})']], [['user_filter' => 'uid={login}']], [['user_filter' => '(&(uid={login})']],
    [['group_admin' => 'a)(b']], [['group_admin' => 'nvr_users']], [['attr_mail' => 'mail)(x']], [['user_base' => "cn=us\ners"]],
]);

it('LDAP : les tests passent par nvr-core avec les valeurs saisies (même non enregistrées) ; rien n\'est enregistré', function () {
    $core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $core);
    $core->replies['POST /ldap/test'] = [200, ['steps' => ['LDAPS établi', 'compte de service accepté']]];
    $core->replies['POST /ldap/authenticate'] = [200, ['identity' => ['login' => 'alice', 'dn' => 'uid=alice', 'email' => 'a@b.c', 'name' => 'Alice', 'role' => 'admin', 'groups' => ['nvr_admins']]]];
    ($this->as)($this->super);
    $r = $this->postJson('/admin/acces/ldap/test', $this->ldap)->assertOk();
    expect($r->json('ok'))->toBeTrue()->and($r->json('steps'))->toBe(['LDAPS établi', 'compte de service accepté'])->and(Settings::has('ldap_host'))->toBeFalse();
    $sent = collect($core->calls)->first(fn ($c) => $c[1] === '/ldap/test')[2]['config'];
    expect($sent['host'])->toBe('100.64.1.2')->and($sent['verify'])->toBeFalse()->and($sent['bind_password'])->toBe('secret-service-123')->and($sent['groups'])->toBe(['admin' => 'nvr_admins', 'user' => 'nvr_users', 'viewer' => 'nvr_viewers'])
        ->and($sent['user_base'])->toBe('cn=users,dc=exemple,dc=local');
    $t = $this->postJson('/admin/acces/ldap/test-connexion', array_merge($this->ldap, ['test_login' => 'alice', 'test_password' => 'x']))->assertOk();
    expect($t->json('role'))->toBe('admin')->and($t->json('groups'))->toBe(['nvr_admins']);
    $this->postJson('/admin/acces/ldap/test-connexion', array_merge($this->ldap, ['test_login' => 'alice']))->assertStatus(422);
    expect(json_encode(DB::table('audit_log')->get()))->not->toContain('secret-service');
    $core->replies['POST /ldap/test'] = [503, ['error' => 'Connexion LDAPS impossible : certificat']];
    expect($this->postJson('/admin/acces/ldap/test', $this->ldap)->json())->toBe(['ok' => false, 'error' => 'Connexion LDAPS impossible : certificat']);
    $core->replies['POST /ldap/authenticate'] = [401, ['error' => 'refused']];
    expect($this->postJson('/admin/acces/ldap/test-connexion', array_merge($this->ldap, ['test_login' => 'alice', 'test_password' => 'x']))->json('ok'))->toBeFalse();
    $core->down = true;
    expect($this->postJson('/admin/acces/ldap/test', $this->ldap)->json('error'))->toContain('nvr-core');
});

it('SMTP : enregistre (mot de passe chiffré), valide, refuse le non chiffré et le certificat ignoré hors réseau privé', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/acces/smtp', $this->smtp)->assertOk();
    $raw = DB::table('settings')->where('key', 'smtp_password')->first();
    expect($raw->value)->toStartWith('v2:k1:')->not->toContain('mot-de-passe-smtp-456')->and(Settings::get('smtp_password'))->toBe('mot-de-passe-smtp-456')->and(Settings::get('smtp_tls_verify'))->toBe('0');
    expect($this->get('/admin/acces')->getContent())->not->toContain('mot-de-passe-smtp-456');
    $pub = ['host' => '93.184.216.34'];
    $this->postJson('/admin/acces/smtp', array_merge($this->smtp, $pub))->assertStatus(422);                                          // certificat ignoré, serveur public
    $this->postJson('/admin/acces/smtp', array_merge($this->smtp, $pub, ['tls_verify' => true, 'security' => 'none']))->assertStatus(422);   // en clair, serveur public
    $this->postJson('/admin/acces/smtp', array_merge($this->smtp, $pub, ['tls_verify' => true]))->assertOk();
    foreach ([['from' => 'pas-un-mail'], ['from' => "a@b.c\r\nBcc: x@y.z"], ['from_name' => "X\r\nBcc: a@b.c"], ['from_name' => 'X<script>'], ['port' => '99999'], ['security' => 'ssl'], ['host' => ''], ['username' => "a\nb"]] as $bad) {
        $this->postJson('/admin/acces/smtp', array_merge($this->smtp, ['tls_verify' => true], $bad))->assertStatus(422);
    }
});

it('SMTP : le test d\'envoi signale une erreur lisible (serveur injoignable), sans enregistrer', function () {
    ($this->as)($this->super);
    $r = $this->postJson('/admin/acces/smtp/test', array_merge($this->smtp, ['host' => '127.0.0.1', 'port' => '2599', 'to' => 'moi@example.com']))->assertOk();
    expect($r->json('ok'))->toBeFalse()->and($r->json('error'))->toContain('Envoi impossible')->not->toContain('mot-de-passe-smtp-456');
    $this->postJson('/admin/acces/smtp/test', $this->smtp)->assertStatus(422);                       // destinataire manquant
    $this->postJson('/admin/acces/smtp/test', $this->smtp + ['to' => 'invalide'])->assertStatus(422);
    expect(Settings::has('smtp_host'))->toBeFalse();
});

it('politique de connexion : modifiable seulement par le super-administrateur, journalisée', function () {
    ($this->as)($this->ldapAdmin);
    $this->postJson('/admin/acces/politique', ['ldap_2fa' => false])->assertForbidden();
    ($this->as)($this->super);
    $this->postJson('/admin/acces/politique', ['ldap_2fa' => false])->assertOk();
    expect(Settings::get('auth_ldap_2fa'))->toBe('0')->and(DB::table('audit_log')->where('action', 'auth_policy_changed')->value('detail'))->toContain('NON');
    $this->postJson('/admin/acces/politique', [])->assertStatus(422);
});

it('la page Accès contient tous les éléments utilisés par son script, sans script en ligne', function () {
    ($this->as)($this->super);
    $html = $this->get('/admin/acces')->assertOk()->getContent();
    expect(preg_match('/<script(?![^>]*\bsrc=)/', $html))->toBe(0)->and($html)->toMatch('#src="/js/access\.js\?v=\d+"#');
    $js = file_get_contents(public_path('js/access.js'));
    preg_match_all('/\$\(\'([A-Za-z0-9_]+)\'\)/', $js, $m);
    expect(array_values(array_filter(array_unique($m[1]), fn ($id) => ! str_contains($html, 'id="'.$id.'"'))))->toBe([]);
});

it('« Mon compte » : liste les appareils, retire le sien, jamais celui d\'un autre', function () {
    ($this->as)($this->user);
    $mine = DB::table('user_devices')->insertGetId(['user_id' => $this->user->id, 'selector' => str_repeat('m', 24), 'validator_hash' => str_repeat('0', 64), 'label' => 'Chrome sur Android', 'last_used_at' => now(), 'persist_until' => now()->addDays(10)]);
    $theirs = DB::table('user_devices')->insertGetId(['user_id' => $this->super->id, 'selector' => str_repeat('t', 24), 'validator_hash' => str_repeat('0', 64), 'label' => 'Firefox sur Linux', 'last_used_at' => now(), 'persist_until' => now()->addDays(10)]);
    $html = $this->get('/compte')->assertOk()->getContent();
    expect($html)->toContain('Chrome sur Android')->not->toContain('Firefox sur Linux')->not->toContain(str_repeat('m', 24));
    $this->postJson("/compte/appareils/$theirs/retirer")->assertNotFound();
    expect(DB::table('user_devices')->where('id', $theirs)->value('revoked_at'))->toBeNull();
    $this->postJson("/compte/appareils/$mine/retirer")->assertOk();
    expect(DB::table('user_devices')->where('id', $mine)->value('revoked_at'))->not->toBeNull();
    $this->postJson("/compte/appareils/$mine/retirer")->assertNotFound();
    $this->postJson('/compte/appareils/autres/retirer')->assertOk();
    $this->post('/compte/codes')->assertNotFound();                                              // codes de récupération : comptes de l'annuaire seulement
});


it('réglages sensibles : exigent une vraie connexion récente (pas une session rétablie par cookie)', function () {
    $stale = fn () => test()->actingAs($this->super)->withSession(['auth.at' => now()->timestamp]);          // pas de auth.fresh_at
    $stale()->get('/admin/acces')->assertForbidden()->assertSee('Reconnexion nécessaire');
    $stale()->postJson('/admin/acces/ldap', $this->ldap)->assertForbidden()->assertJsonPath('message', fn ($m) => str_contains($m, 'Reconnectez-vous'));
    expect(Settings::has('ldap_host'))->toBeFalse();
    test()->actingAs($this->super)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->subMinutes(31)->timestamp])->get('/admin/acces')->assertForbidden();
    test()->actingAs($this->super)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->subMinutes(29)->timestamp])->get('/admin/acces')->assertOk();
});
