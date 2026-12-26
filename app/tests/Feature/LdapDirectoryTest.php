<?php

use App\Support\Directory\DirectoryRefused;
use App\Support\Directory\DirectoryUnavailable;
use App\Support\Directory\LdapConfig;
use App\Support\Directory\LdapDirectory;
use App\Support\Settings;

/**
 * Essais contre un VRAI OpenLDAP (tools/ldap/slapd.sh start <dossier>) : exécutés seulement si NVR_TEST_LDAP=1.
 * ldap://127.0.0.1:3890 (StartTLS) et ldaps://127.0.0.1:6360, certificat AUTO-SIGNÉ.
 */
beforeEach(function () {
    if (getenv('NVR_TEST_LDAP') !== '1') {
        $this->markTestSkipped('annuaire de test absent (NVR_TEST_LDAP=1)');
    }
    $base = sys_get_temp_dir().'/nvrld'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    $this->conf = function (array $over = []) {
        $v = ['enabled' => '1', 'host' => '127.0.0.1', 'port' => '6360', 'security' => 'ldaps', 'tls_verify' => '0', 'base_dn' => 'dc=test,dc=local',
            'bind_dn' => 'uid=svc,cn=users,dc=test,dc=local', 'bind_password' => 'svcpw'] + LdapConfig::DEFAULTS;
        foreach (array_merge($v, $over) as $k => $val) {
            Settings::set('ldap_'.$k, (string) $val, $k === 'bind_password');
        }

        return new LdapDirectory;
    };
});

it('authentifie par bind, rôle dérivé du groupe (le plus privilégié), e-mail et nom lus', function () {
    $d = ($this->conf)();
    $a = $d->authenticate('alice', 'alicepw');
    expect($a->role)->toBe('admin')->and($a->login)->toBe('alice')->and($a->email)->toBe('alice@example.com')->and($a->name)->toBe('Alice Admin')->and($a->groups)->toBe(['nvr_admins']);
    expect($d->authenticate('bob', 'bobpw')->role)->toBe('user')->and($d->authenticate('dave', 'davepw')->role)->toBe('viewer');
    expect($d->authenticate('ALICE', 'alicepw')->login)->toBe('alice');                          // casse ignorée
});

it('refuse mauvais mot de passe, mot de passe vide, utilisateur inconnu, sans groupe autorisé', function (string $login, string $pw) {
    expect(fn () => ($this->conf)()->authenticate($login, $pw))->toThrow(DirectoryRefused::class);
})->with([['alice', 'faux'], ['alice', ''], ['alice', "alicepw\0"], ['inconnu', 'x'], ['carol', 'carolpw'], ['eve', 'evepw'], ['bob', 'alicepw']]);

it('un mot de passe vide ne déclenche AUCUN appel réseau (bind anonyme)', function () {
    $d = ($this->conf)(['host' => '203.0.113.1']);                  // adresse injoignable : si le code tentait une connexion, on aurait DirectoryUnavailable
    expect(fn () => $d->authenticate('alice', ''))->toThrow(DirectoryRefused::class);
});

it('injection : métacaractères de filtre et de DN dans l\'identifiant', function (string $login) {
    $d = ($this->conf)();
    expect(fn () => $d->authenticate($login, 'alicepw'))->toThrow(DirectoryRefused::class);
    expect($d->lookup($login))->toBeNull();
})->with(['*', 'alice)(uid=*', 'alice)(|(uid=*', '*)(uid=*))(|(uid=*', 'ali*', 'alice,cn=users', 'a\\2a', "alice\n", 'x', str_repeat('a', 65)]);

it('un identifiant ambigu (filtre qui renverrait plusieurs entrées) est refusé', function () {
    $d = ($this->conf)(['user_filter' => '(&(objectClass=posixAccount)(uid=*)(cn={login}))']);
    expect(fn () => $d->authenticate('x', 'x'))->toThrow(DirectoryRefused::class);
});

it('relit l\'identité sans mot de passe (revalidation) ; null si plus aucun groupe', function () {
    $d = ($this->conf)();
    expect($d->lookup('bob')->role)->toBe('user')->and($d->lookup('carol'))->toBeNull()->and($d->lookup('personne'))->toBeNull();
});

it('StartTLS fonctionne aussi', function () {
    $d = ($this->conf)(['port' => '3890', 'security' => 'starttls']);
    expect($d->authenticate('bob', 'bobpw')->role)->toBe('user');
});

it('certificat auto-signé : refusé quand la vérification est activée, accepté quand elle est désactivée', function () {
    $d = ($this->conf)(['tls_verify' => '1']);
    try {
        $d->authenticate('alice', 'alicepw');
        $this->fail('la connexion aurait dû être refusée');
    } catch (DirectoryUnavailable $e) {
        expect($e->getMessage())->toContain('Vérifier le certificat');            // l'erreur explique quoi faire, sans détail interne dangereux
    }
    $d = ($this->conf)(['tls_verify' => '1', 'port' => '3890', 'security' => 'starttls']);
    expect(fn () => $d->authenticate('alice', 'alicepw'))->toThrow(DirectoryUnavailable::class);
    expect(($this->conf)(['tls_verify' => '0'])->authenticate('alice', 'alicepw')->role)->toBe('admin');
});

it('compte de service refusé / mot de passe absent : indisponible, jamais « identifiants refusés »', function () {
    expect(fn () => ($this->conf)(['bind_password' => 'mauvais'])->authenticate('alice', 'alicepw'))->toThrow(DirectoryUnavailable::class, 'compte de service');
    expect(fn () => ($this->conf)(['bind_password' => ''])->authenticate('alice', 'alicepw'))->toThrow(DirectoryUnavailable::class);
});

it('serveur injoignable : indisponible', function () {
    expect(fn () => ($this->conf)(['port' => '6399'])->authenticate('alice', 'alicepw'))->toThrow(DirectoryUnavailable::class);
});

it('test d\'administration : étapes, groupes trouvés ou introuvables', function () {
    $steps = ($this->conf)()->selfTest();
    expect($steps)->toContain('compte de service accepté')->and(implode('|', $steps))->toContain('certificat NON vérifié')->toContain('groupe « nvr_admins » trouvé');
    $steps = ($this->conf)(['group_viewer' => 'nvr_inexistant'])->selfTest();
    expect(implode('|', $steps))->toContain('groupe « nvr_inexistant » INTROUVABLE');
});
