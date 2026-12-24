<?php

use App\Support\Settings;
use App\Support\Setup;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrsetup'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys', 'nvr.setup_token_file' => $base.'/setup.token']);
    file_put_contents($base.'/setup.token', 'jeton-de-test-0123456789abcdef');
    $this->tokenFile = $base.'/setup.token';
});

it('redirige tout vers l\'installation tant qu\'elle n\'est pas faite', function () {
    $this->get('/')->assertRedirect('/installation');
    $this->get('/healthz')->assertOk();
});

it('refuse un mauvais jeton et empêche la finalisation sans jeton', function () {
    $this->post('/installation/jeton', ['token' => 'mauvais-jeton-mauvais'])->assertSessionHasErrors('token');
    $this->post('/installation/terminer', ['domain' => 'cam.exemple.fr', 'trusted_proxies' => '192.168.1.2', 'scan_subnets' => '192.168.10.0/24'])->assertForbidden();
    expect(Setup::isDone())->toBeFalse();
});

it('limite les essais de jeton', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->post('/installation/jeton', ['token' => 'faux-faux-faux-faux'.$i]);
    }
    $this->post('/installation/jeton', ['token' => 'jeton-de-test-0123456789abcdef'])->assertStatus(429);
});

it('refuse un sous-réseau public', function () {
    $this->post('/installation/jeton', ['token' => 'jeton-de-test-0123456789abcdef']);
    $this->post('/installation/terminer', ['domain' => 'cam.exemple.fr', 'trusted_proxies' => '192.168.1.2', 'scan_subnets' => '8.8.8.0/24'])
        ->assertSessionHasErrors('scan_subnets');
    expect(Setup::isDone())->toBeFalse();
});

it('termine l\'installation, brûle le jeton et ferme l\'assistant', function () {
    $this->post('/installation/jeton', ['token' => 'jeton-de-test-0123456789abcdef'])->assertRedirect('/installation');
    $this->post('/installation/terminer', ['domain' => 'Cam.Exemple.fr', 'trusted_proxies' => '192.168.1.2', 'scan_subnets' => '192.168.10.0/24'])
        ->assertRedirect('/');
    expect(Setup::isDone())->toBeTrue()
        ->and(Settings::get('domain'))->toBe('cam.exemple.fr')
        ->and(file_exists($this->tokenFile))->toBeFalse();
    $this->get('/installation')->assertNotFound();
});

it('dépose une demande validable pour l\'assistant root', function () {
    $dir = sys_get_temp_dir().'/nvrpend'.bin2hex(random_bytes(4));
    mkdir($dir);
    config(['nvr.pending_dir' => $dir]);
    $this->post('/installation/jeton', ['token' => 'jeton-de-test-0123456789abcdef']);
    $this->post('/installation/terminer', ['domain' => 'cam.exemple.fr', 'trusted_proxies' => '192.168.1.2, 192.168.1.3', 'scan_subnets' => '192.168.10.0/24']);
    $req = json_decode(file_get_contents($dir.'/apply.json'), true);
    expect($req['domain'])->toBe('cam.exemple.fr')->and($req['trusted_proxies'])->toBe(['192.168.1.2', '192.168.1.3']);
});

it('refuse l\'accès aux flux tant que les droits ne sont pas implémentés', function () {
    $this->get('/internal/auth/stream')->assertForbidden();
});

it('n\'accepte jamais un jeton brûlé (zéros)', function () {
    file_put_contents($this->tokenFile, str_repeat('0', 64));
    $this->post('/installation/jeton', ['token' => str_repeat('0', 64)])->assertSessionHasErrors('token');
});

it('ne plante pas si le jeton ne peut pas être supprimé', function () {
    $this->post('/installation/jeton', ['token' => 'jeton-de-test-0123456789abcdef']);
    chmod(dirname($this->tokenFile), 0555); // dossier non inscriptible : suppression impossible
    $r = $this->post('/installation/terminer', ['domain' => 'cam.exemple.fr', 'trusted_proxies' => '192.168.1.2', 'scan_subnets' => '192.168.10.0/24']);
    chmod(dirname($this->tokenFile), 0755);
    $r->assertRedirect('/');
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root ignore les droits de dossier');

it('healthz ne pose aucun cookie ni session', function () {
    $r = $this->get('/healthz');
    $r->assertOk();
    expect($r->headers->getCookies())->toBeEmpty();
});
