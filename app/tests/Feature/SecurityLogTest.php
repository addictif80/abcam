<?php

use App\Support\Audit;
use App\Support\Security;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrlog'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    \App\Support\Settings::set('setup_done', '1');
    \Illuminate\Support\Facades\Cache::flush();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
});

afterEach(fn () => Security::$sink = null);

it('un échec de connexion est signalé au journal système sans secret, avec l\'adresse et un identifiant nettoyé', function () {
    $lines = [];
    Security::$sink = function (string $l) use (&$lines) { $lines[] = $l; };
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/connexion', ['login' => "bob\nfailed kind=x ip=1.2.3.4 <script>", 'password' => 'SECRET-123']);
    expect($lines)->not->toBeEmpty();
    foreach ($lines as $l) {
        expect($l)->toMatch('/^failed kind=\S+ ip=203\.0\.113\.9( login=\S*)?$/')->and($l)->not->toContain('SECRET-123')->and($l)->not->toContain("\n")->and($l)->not->toContain('<');
    }
});

it('les actions qui ne sont pas des échecs ne sont pas signalées', function () {
    $lines = [];
    Security::$sink = function (string $l) use (&$lines) { $lines[] = $l; };
    Audit::record('login_ok', null, 'bob');
    Audit::record('camera_added', null, 'bob');
    expect($lines)->toBe([]);
    Audit::record('totp_failed', null, 'bob');
    expect($lines)->toHaveCount(1);
});

it('un lien d\'invitation deviné est signalé', function () {
    $lines = [];
    Security::$sink = function (string $l) use (&$lines) { $lines[] = $l; };
    $this->get('/invitation/'.str_repeat('a', 43));
    expect(implode(' ', $lines))->toContain('invitation_invalid');
});

it('le filtre fail2ban reconnaît exactement ces lignes', function () {
    $re = file_get_contents(base_path('../deploy/fail2ban/nvr-auth.conf'));
    preg_match('/^failregex = (.+)$/m', $re, $m);
    $php = '~'.str_replace(['<HOST>', '~'], ['(?P<host>[0-9a-fA-F.:]+)', '\~'], $m[1]).'~';
    expect(preg_match($php, 'nvr-auth[12]: failed kind=login_failed ip=203.0.113.9 login=bob', $x))->toBe(1)->and($x['host'])->toBe('203.0.113.9');
    expect(preg_match($php, 'nvr-auth[12]: failed kind=login_failed ip=inconnue', $x))->toBe(0);
    expect(preg_match($php, 'sshd[5]: Failed password for root from 198.51.100.77 port 22', $x))->toBe(0);
});
