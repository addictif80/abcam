<?php

use App\Jobs\SendPush;
use App\Models\User;
use App\Support\Push\Subscriptions;
use App\Support\Push\Vapid;
use App\Support\Push\WebPushGateway;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Envoi RÉEL (minishlink/web-push) vers un service de notification simulé (tools/push/fake_push.py --dir <dossier> --port 8443) : exécuté seulement si NVR_TEST_PUSH=<dossier>.
 * On rejoue ce que ferait le navigateur : le contenu est DÉCHIFFRÉ avec la clé privée de l'abonné (RFC 8291, aes128gcm) et le jeton VAPID est VÉRIFIÉ (ES256).
 */
function b64u(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function unb64u(string $s): string
{
    return base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4));
}

/** Clé publique EC P-256 (point non compressé, 65 octets) → ressource OpenSSL. */
function ecPublic(string $point)
{
    return openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$point), 64, "\n")."-----END PUBLIC KEY-----\n");
}

/** @return array{priv:mixed,pub:string} */
function newUa(): array
{
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $d = openssl_pkey_get_details($k)['ec'];

    return ['priv' => $k, 'pub' => "\x04".str_pad($d['x'], 32, "\0", STR_PAD_LEFT).str_pad($d['y'], 32, "\0", STR_PAD_LEFT)];
}

function decryptAes128gcm(string $body, $uaPriv, string $uaPub, string $auth): string
{
    $salt = substr($body, 0, 16);
    $idlen = ord($body[20]);
    $asPub = substr($body, 21, $idlen);
    $cipher = substr($body, 21 + $idlen);
    $shared = openssl_pkey_derive(ecPublic($asPub), $uaPriv, 32);
    $prk = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$uaPub.$asPub, $auth);
    $cek = hash_hkdf('sha256', $prk, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $prk, 12, "Content-Encoding: nonce\0", $salt);
    $plain = openssl_decrypt(substr($cipher, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($cipher, -16));
    if ($plain === false) {
        throw new RuntimeException('déchiffrement impossible');
    }

    $plain = rtrim($plain, "\0");        // remplissage (zéros) après le délimiteur
    if (! str_ends_with($plain, "\x02")) {
        throw new RuntimeException('délimiteur de dernier enregistrement absent');
    }

    return substr($plain, 0, -1);
}

beforeEach(function () {
    $dir = getenv('NVR_TEST_PUSH');
    if (! $dir || ! is_file($dir.'/ready')) {
        $this->markTestSkipped('service de notification de test absent (NVR_TEST_PUSH=<dossier>)');
    }
    $this->dir = $dir;
    putenv('no_proxy=push.test.local,127.0.0.1,localhost'); putenv('NO_PROXY=push.test.local,127.0.0.1,localhost');        // (environnements d'essai derrière un proxy HTTP)
    file_put_contents($dir.'/pushes.jsonl', '');
    $base = sys_get_temp_dir().'/nvrpd'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys', 'nvr.push_extra_hosts' => 'push.test.local', 'nvr.push_verify_tls' => false]);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('domain', 'nvr.example.org');
    $this->user = User::create(['login' => 'alice', 'name' => 'alice', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    $this->subscribe = function (string $path = 'push/abc') {
        $ua = newUa();
        $auth = random_bytes(16);
        $in = ['endpoint' => 'https://push.test.local:8443/'.$path, 'keys' => ['p256dh' => b64u($ua['pub']), 'auth' => b64u($auth)]];
        expect(Subscriptions::validate($in))->toBe([]);
        $id = Subscriptions::upsert($this->user, $in, request());

        return [$id, $ua, $auth];
    };
    $this->received = fn () => collect(file($this->dir.'/pushes.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))->map(fn ($l) => json_decode($l, true))->values();
});

it('envoie un push chiffré que l\'abonné sait déchiffrer, signé VAPID, avec les bons en-têtes', function () {
    [$id, $ua, $auth] = ($this->subscribe)();
    $payload = ['title' => 'Portail', 'body' => 'Personne détectée · 15:42', 'tag' => 'cam-1', 'url' => '/lecture?camera=1&t=2026-12-26T14%3A42%3A00Z', 'ts' => 1798300000, 'renotify' => true];
    (new SendPush($id, $payload, 300))->handle(new WebPushGateway);
    $r = ($this->received)();
    expect($r)->toHaveCount(1);
    $h = $r[0]['headers'];
    expect($r[0]['path'])->toBe('/push/abc')->and($h['content-encoding'])->toBe('aes128gcm')->and($h['ttl'])->toBe('300')->and($h['urgency'])->toBe('high')->and($h['topic'])->toBe('cam-1')->and($h['content-type'])->toBe('application/octet-stream');
    $body = base64_decode($r[0]['body_b64']);
    expect(strlen($body))->toBeGreaterThan(100)->and(strlen($body))->toBeLessThan(4096)->and($body)->not->toContain('Portail')->not->toContain('Personne');          // chiffré : le service ne voit rien
    expect(json_decode(decryptAes128gcm($body, $ua['priv'], $ua['pub'], $auth), true))->toBe($payload);                                                       // l'abonné lit exactement le message
    // VAPID : « vapid t=<jwt>, k=<clé publique> »
    expect($h['authorization'])->toMatch('/^vapid t=[\w-]+\.[\w-]+\.[\w-]+, k=[\w-]{87}$/');
    preg_match('/t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)/', $h['authorization'], $m);
    [$head, $claims, $sig, $k] = [json_decode(unb64u($m[1]), true), json_decode(unb64u($m[2]), true), unb64u($m[3]), $m[4]];
    expect($k)->toBe(Vapid::publicKey())->and($head['alg'])->toBe('ES256')->and($claims['aud'])->toStartWith('https://push.test.local')->and($claims['sub'])->toBe('https://nvr.example.org')
        ->and($claims['exp'])->toBeGreaterThan(time())->toBeLessThan(time() + 86400 + 60);
    $der = (function (string $raw) {                                                              // signature JWS (r||s) → DER pour openssl_verify
        $enc = fn (string $i) => (ord($i[0]) > 127 ? "\0" : '').ltrim($i, "\0") ?: "\0";
        [$r, $s] = [$enc(substr($raw, 0, 32)), $enc(substr($raw, 32))];
        $seq = "\x02".chr(strlen($r)).$r."\x02".chr(strlen($s)).$s;

        return "\x30".chr(strlen($seq)).$seq;
    })($sig);
    expect(openssl_verify($m[1].'.'.$m[2], $der, ecPublic(unb64u($k)), OPENSSL_ALGO_SHA256))->toBe(1);                                                         // le jeton est signé par NOTRE clé
});

it('un autre abonné ne peut pas déchiffrer ; l\'adresse du service reçoit seulement du chiffré', function () {
    [$id] = ($this->subscribe)('push/x');
    $other = newUa();
    (new SendPush($id, ['title' => 'secret', 'body' => 'x', 'tag' => 't', 'url' => '/'], 60))->handle(new WebPushGateway);
    $body = base64_decode(($this->received)()[0]['body_b64']);
    expect(fn () => decryptAes128gcm($body, $other['priv'], $other['pub'], random_bytes(16)))->toThrow(RuntimeException::class);
});

it('réponses du service : 410 → abonnement supprimé ; 503 → réessayé ; 401 → refus définitif', function () {
    [$gone] = ($this->subscribe)('gone/1');
    (new SendPush($gone, ['title' => 't', 'body' => 'b', 'tag' => 't', 'url' => '/']))->handle(new WebPushGateway);
    expect(DB::table('push_subscriptions')->where('id', $gone)->exists())->toBeFalse();
    [$fail] = ($this->subscribe)('fail/1');
    expect(fn () => (new SendPush($fail, ['title' => 't', 'body' => 'b', 'tag' => 't', 'url' => '/']))->handle(new WebPushGateway))->toThrow(RuntimeException::class);
    expect(DB::table('push_subscriptions')->where('id', $fail)->value('failures'))->toBe(1);
    [$refuse] = ($this->subscribe)('refuse/1');
    (new SendPush($refuse, ['title' => 't', 'body' => 'b', 'tag' => 't', 'url' => '/']))->handle(new WebPushGateway);                                           // ne lève rien : échec définitif
    expect(DB::table('push_subscriptions')->where('id', $refuse)->value('failures'))->toBe(1);
});

it('service injoignable ou certificat refusé : échec propre, jamais d\'exception brute', function () {
    config(['nvr.push_verify_tls' => true]);                                                                   // certificat auto-signé du service de test : doit être refusé
    [$id] = ($this->subscribe)('push/y');
    expect(fn () => (new SendPush($id, ['title' => 't', 'body' => 'b', 'tag' => 't', 'url' => '/']))->handle(new WebPushGateway))->toThrow(RuntimeException::class);
    expect(($this->received)())->toHaveCount(0);
    $r = (new WebPushGateway)->send(['endpoint' => 'https://push.test.local:8499/x', 'p256dh' => b64u(newUa()['pub']), 'auth' => b64u(random_bytes(16))], '{}', 60, 't');
    expect($r->ok)->toBeFalse()->and($r->gone)->toBeFalse();
});
