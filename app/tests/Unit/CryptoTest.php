<?php

use App\Support\Crypto;

function tmpKeys(): string
{
    $d = sys_get_temp_dir().'/nvrkeys'.bin2hex(random_bytes(4));
    mkdir($d, 0750, true);

    return $d;
}

it('chiffre et déchiffre avec la bonne AAD', function () {
    $c = new Crypto(tmpKeys(), 'k1');
    $c->ensureKey();
    $v = $c->encrypt('rtsp-pass', 'cameras.credentials.7');
    expect($v)->toStartWith('v2:k1:')->not->toContain('rtsp-pass');
    expect($c->decrypt($v, 'cameras.credentials.7'))->toBe('rtsp-pass');
});

it('refuse une AAD différente (chiffré déplacé)', function () {
    $c = new Crypto(tmpKeys(), 'k1');
    $c->ensureKey();
    $v = $c->encrypt('x', 'cameras.credentials.7');
    expect($c->decrypt($v, 'cameras.credentials.8'))->toBeNull();
});

it('refuse le clair et les valeurs altérées', function () {
    $c = new Crypto(tmpKeys(), 'k1');
    $c->ensureKey();
    expect($c->decrypt('motdepasse-en-clair', 'a'))->toBeNull();
    $v = $c->encrypt('x', 'a');
    $tampered = substr($v, 0, -3).'AAA';
    expect($c->decrypt($tampered, 'a'))->toBeNull();
});

it('gère la rotation de clé', function () {
    $dir = tmpKeys();
    $old = new Crypto($dir, 'k1');
    $old->ensureKey();
    $v = $old->encrypt('secret', 'a');
    $new = new Crypto($dir, 'k2');
    $new->ensureKey();
    expect($new->decrypt($v, 'a'))->toBe('secret')->and($new->needsRotation($v))->toBeTrue();
    expect($new->needsRotation($new->encrypt('s', 'a')))->toBeFalse();
});

it('ne remplace jamais une clé existante', function () {
    $dir = tmpKeys();
    $c = new Crypto($dir, 'k1');
    $c->ensureKey();
    $before = file_get_contents($dir.'/k1.key');
    $c->ensureKey();
    expect(file_get_contents($dir.'/k1.key'))->toBe($before);
});
