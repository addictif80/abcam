<?php

use App\Support\CoreClient;
use App\Support\Directory\CoreDirectory;
use App\Support\Directory\DirectoryRefused;
use App\Support\Directory\DirectoryUnavailable;
use App\Support\Directory\LdapConfig;
use App\Support\Settings;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrcd'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    foreach (['enabled' => '1', 'host' => '100.64.0.9', 'base_dn' => 'dc=x,dc=y', 'bind_dn' => 'uid=s,dc=x,dc=y', 'tls_verify' => '0'] as $k => $v) {
        Settings::set('ldap_'.$k, $v);
    }
    Settings::set('ldap_bind_password', 'pw-service', true);
    $this->core = new FakeCore;
    $this->dir = new CoreDirectory($this->core);
});

it('envoie la configuration et l\'identifiant à nvr-core, lit l\'identité', function () {
    $this->core->replies['POST /ldap/authenticate'] = [200, ['identity' => ['login' => 'bob', 'dn' => 'uid=bob,dc=x', 'email' => null, 'name' => 'Bob', 'role' => 'user', 'groups' => ['nvr_users']]]];
    $i = $this->dir->authenticate('bob', 'mdp');
    expect($i->role)->toBe('user')->and($i->email)->toBeNull()->and($i->groups)->toBe(['nvr_users']);
    $call = $this->core->calls[0];
    expect($call[1])->toBe('/ldap/authenticate')->and($call[2]['login'])->toBe('bob')->and($call[2]['password'])->toBe('mdp')->and($call[2]['config']['verify'])->toBeFalse();
});

it('401 = refusé ; 503 / 400 / panne du service = indisponible (jamais confondus)', function () {
    $this->core->replies['POST /ldap/authenticate'] = [401, ['error' => 'refused']];
    expect(fn () => $this->dir->authenticate('bob', 'x'))->toThrow(DirectoryRefused::class);
    foreach ([[503, ['error' => 'Connexion LDAPS impossible']], [400, ['error' => 'configuration LDAP invalide']], [500, []]] as $reply) {
        $this->core->replies['POST /ldap/authenticate'] = $reply;
        expect(fn () => $this->dir->authenticate('bob', 'x'))->toThrow(DirectoryUnavailable::class);
    }
    $this->core->down = true;
    expect(fn () => $this->dir->authenticate('bob', 'x'))->toThrow(DirectoryUnavailable::class, 'nvr-core');
    expect(fn () => $this->dir->lookup('bob'))->toThrow(DirectoryUnavailable::class);
});

it('lookup : 404 = n\'existe plus (null), 200 = identité', function () {
    $this->core->replies['POST /ldap/lookup'] = [404, ['error' => 'introuvable']];
    expect($this->dir->lookup('bob'))->toBeNull();
    $this->core->replies['POST /ldap/lookup'] = [200, ['identity' => ['login' => 'bob', 'dn' => 'd', 'email' => 'b@x.y', 'name' => 'Bob', 'role' => 'viewer', 'groups' => ['nvr_viewers']]]];
    expect($this->dir->lookup('bob')->role)->toBe('viewer');
});

it('désactivé tant que l\'hôte ou le DN de base manquent', function () {
    Settings::set('ldap_enabled', '1'); Settings::set('ldap_host', '');
    expect($this->dir->enabled())->toBeFalse();
    Settings::set('ldap_host', '100.64.0.9'); Settings::set('ldap_enabled', '0');
    expect($this->dir->enabled())->toBeFalse();
});
