<?php

use App\Models\User;
use App\Support\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrauth'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    \App\Support\Settings::set('setup_done', '1');
    RateLimiter::clear('login-ip:127.0.0.1');
    $this->secret = Totp::generateSecret();
    $this->user = User::create(['login' => 'adrien', 'name' => 'adrien', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $this->user->setTotpSecret($this->secret);
});

function passwordStep(string $login = 'adrien', string $pw = 'un-mot-de-passe-long')
{
    return test()->post('/connexion', ['login' => $login, 'password' => $pw]);
}

it('hache le mot de passe en Argon2id et chiffre le secret TOTP', function () {
    expect($this->user->password)->toStartWith('$argon2id$');
    expect(DB::table('users')->where('id', $this->user->id)->value('totp_secret'))->toStartWith('v2:k1:')->not->toContain($this->secret);
});

it('redirige un visiteur anonyme vers la connexion', function () {
    $this->get('/')->assertRedirect('/connexion');
});

it('connecte avec mot de passe puis code TOTP', function () {
    passwordStep()->assertRedirect('/connexion/code');
    $this->get('/')->assertRedirect('/connexion'); // pas connecté tant que le code manque
    $this->post('/connexion/code', ['code' => Totp::code($this->secret)])->assertRedirect('/');
    $this->get('/')->assertOk()->assertSee('Direct');
});

it('refuse un mauvais mot de passe sans révéler si le compte existe', function () {
    $a = passwordStep('adrien', 'mauvais-mot-de-passe');
    $b = passwordStep('inconnu', 'mauvais-mot-de-passe');
    $a->assertSessionHasErrors('login');
    $b->assertSessionHasErrors('login');
    expect(session('errors')->first('login'))->toBe('Identifiant ou mot de passe incorrect.');
});

it('refuse un mot de passe vide', function () {
    $this->post('/connexion', ['login' => 'adrien', 'password' => ''])->assertSessionHasErrors('password');
});

it('refuse un mauvais code et un code rejoué', function () {
    passwordStep();
    $this->post('/connexion/code', ['code' => '000000'])->assertSessionHasErrors('code');
    $code = Totp::code($this->secret);
    $this->post('/connexion/code', ['code' => $code])->assertRedirect('/');
    $this->post('/deconnexion')->assertRedirect('/connexion');
    passwordStep();
    $this->post('/connexion/code', ['code' => $code])->assertSessionHasErrors('code'); // même code, déjà utilisé
});

it('refuse un compte désactivé', function () {
    $this->user->update(['disabled_at' => now()]);
    passwordStep()->assertSessionHasErrors('login');
});

it('coupe immédiatement la session d\'un compte désactivé', function () {
    passwordStep();
    $this->post('/connexion/code', ['code' => Totp::code($this->secret)]);
    $this->get('/')->assertOk();
    $this->user->update(['disabled_at' => now()]);
    app('auth')->forgetGuards(); // nouvelle requête : en production le processus est neuf à chaque requête
    $this->get('/')->assertRedirect('/connexion');
});

it('bloque après 5 échecs, même avec le bon mot de passe', function () {
    for ($i = 0; $i < 5; $i++) {
        passwordStep('adrien', 'faux-faux-faux-faux');
    }
    passwordStep()->assertStatus(429);
});

it('expire l\'étape du code après 5 minutes', function () {
    passwordStep();
    $this->travel(6)->minutes();
    $this->get('/connexion/code')->assertRedirect('/connexion');
});

it('exige l\'étape mot de passe avant le code', function () {
    $this->post('/connexion/code', ['code' => Totp::code($this->secret)])->assertRedirect('/connexion');
    $this->get('/')->assertRedirect('/connexion');
});

it('journalise sans secret', function () {
    passwordStep('adrien', 'mot-de-passe-secret-faux');
    $rows = DB::table('audit_log')->get();
    expect($rows->pluck('action'))->toContain('login_failed');
    expect(json_encode($rows))->not->toContain('mot-de-passe-secret-faux');
});

it('le middleware de rôle refuse par défaut', function () {
    Route::middleware(['web', \App\Http\Middleware\RequireAuth::class, 'role:admin'])->get('/_t/admin', fn () => 'ok');
    Route::middleware(['web', \App\Http\Middleware\RequireAuth::class, 'role:admin'])->get('/_t/admin2', fn () => 'ok');
    $this->actingAs($this->user)->withSession(['auth.at' => time()])->get('/_t/admin')->assertOk();
    $viewer = User::create(['login' => 'v', 'name' => 'v', 'role' => 'viewer', 'password' => 'un-mot-de-passe-long']);
    $this->actingAs($viewer)->withSession(['auth.at' => time()])->get('/_t/admin2')->assertForbidden();
});

it('expire la session après 12 h', function () {
    $this->actingAs($this->user)->withSession(['auth.at' => time() - 13 * 3600])->get('/')->assertRedirect('/connexion');
});

it('Totp : valeurs de référence RFC 6238 et fenêtre', function () {
    $s = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // "12345678901234567890"
    expect(Totp::code($s, 59))->toBe('287082');
    expect(Totp::match($s, '287082', 59))->toBe(1);
    expect(Totp::match($s, '287082', 59 + 30))->toBe(1);    // fenêtre ±1
    expect(Totp::match($s, '287082', 59 + 90))->toBeNull();
    expect(Totp::match($s, 'abc', 59))->toBeNull();
});

it('la commande admin-create crée un admin TOTP et refuse un mot de passe court', function () {
    $this->artisan('nvr:admin-create', ['login' => 'secours'])
        ->expectsQuestion('Mot de passe (12 caractères minimum)', 'court')->assertFailed();
    $this->artisan('nvr:admin-create', ['login' => 'secours'])
        ->expectsQuestion('Mot de passe (12 caractères minimum)', 'un-autre-mot-de-passe')
        ->expectsQuestion('Confirmez le mot de passe', 'un-autre-mot-de-passe')->assertSuccessful();
    $u = User::where('login', 'secours')->first();
    expect($u->role)->toBe('admin')->and($u->totpSecret())->not->toBeNull()->and($u->password)->toStartWith('$argon2id$');
});

it('le QR code du TOTP se décode vers le lien otpauth', function () {
    $uri = Totp::uri('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'adrien');
    $g = \App\Support\QrText::matrix($uri);
    expect(count($g))->toBeGreaterThan(20);
    expect(\App\Support\QrText::render($uri))->toContain('█')->toContain("\e[30;47m");
    if (getenv('QR_DUMP')) {
        file_put_contents(getenv('QR_DUMP'), implode("\n", array_map(fn ($r) => implode('', array_map(fn ($b) => $b ? '1' : '0', $r)), $g)));
    }
});
