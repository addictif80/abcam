<?php

use App\Support\Mail\MailSender;
use App\Support\Mail\MailUnavailable;
use App\Support\Settings;

/** Contre un vrai serveur SMTP de test (tools/smtp/fake_smtp.py --dir <dossier>) : exécuté seulement si NVR_TEST_SMTP=<dossier>. */
beforeEach(function () {
    $dir = getenv('NVR_TEST_SMTP');
    if (! $dir || ! is_file($dir.'/ready')) {
        $this->markTestSkipped('serveur SMTP de test absent (NVR_TEST_SMTP=<dossier>)');
    }
    $this->dir = $dir;
    $base = sys_get_temp_dir().'/nvrsm'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    $this->conf = function (array $over = []) {
        $v = ['host' => '127.0.0.1', 'port' => '2525', 'security' => 'starttls', 'username' => 'mailer', 'password' => 'mailpw', 'from' => 'nvr@example.com', 'from_name' => 'NVR test', 'tls_verify' => '0'];
        foreach (array_merge($v, $over) as $k => $val) {
            Settings::set('smtp_'.$k, (string) $val, $k === 'password');
        }

        return new MailSender;
    };
    $this->last = fn () => json_decode(collect(file($this->dir.'/mails.jsonl'))->last(), true);
});

it('envoie par STARTTLS et par TLS implicite, authentifié', function (string $port, string $sec) {
    ($this->conf)(['port' => $port, 'security' => $sec])->send('dest@example.com', 'Sujet de test', "Corps\nde test");
    $m = ($this->last)();
    expect($m['to'])->toBe(['dest@example.com'])->and($m['from'])->toBe('nvr@example.com')->and($m['subject'])->toBe('Sujet de test')->and($m['body'])->toContain('de test');
})->with([['2525', 'starttls'], ['4650', 'tls']]);

it('certificat auto-signé : refusé si la vérification est activée, avec une aide', function () {
    expect(fn () => ($this->conf)(['tls_verify' => '1'])->send('dest@example.com', 's', 'c'))->toThrow(MailUnavailable::class, 'Vérifier le certificat');
});

it('mauvais mot de passe : message utile, sans le mot de passe', function () {
    try {
        ($this->conf)(['password' => 'mauvais-secret-123'])->send('dest@example.com', 's', 'c');
        $this->fail('aurait dû échouer');
    } catch (MailUnavailable $e) {
        expect($e->getMessage())->toContain('Vérifiez l\'identifiant')->not->toContain('mauvais-secret-123');
    }
});

it('refuse destinataire invalide ou injection d\'en-tête, et SMTP non configuré', function () {
    $s = ($this->conf)();
    foreach (['pas-un-mail', "a@b.c\r\nBcc: x@y.z", ''] as $to) {
        expect(fn () => $s->send($to, 's', 'c'))->toThrow(MailUnavailable::class);
    }
    expect(fn () => $s->send('a@b.c', "sujet\r\nBcc: x@y.z", 'c'))->toThrow(MailUnavailable::class);
    Settings::set('smtp_host', '');
    expect(fn () => (new MailSender)->send('a@b.c', 's', 'c'))->toThrow(MailUnavailable::class, 'pas configuré');
});

it('serveur injoignable : erreur claire', function () {
    expect(fn () => ($this->conf)(['port' => '2599'])->send('a@b.c', 's', 'c'))->toThrow(MailUnavailable::class, 'Envoi impossible');
});
