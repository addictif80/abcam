<?php

use App\Models\User;
use App\Support\BackupStatus;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrbk'.bin2hex(random_bytes(4));
    mkdir($base); mkdir($base.'/req');
    config(['nvr.key_dir' => $base.'/keys', 'nvr.backup_status_file' => $base.'/status.json', 'nvr.backup_request_dir' => $base.'/req']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Cache::flush();
    $this->base = $base;
    $mk = fn ($l, $role, $src = 'local') => User::create(['login' => $l, 'name' => $l, 'source' => $src, 'role' => $role, 'password' => 'un-mot-de-passe-long', 'groups_checked_at' => now()]);
    $this->super = $mk('secours', 'admin'); $this->ladmin = $mk('ladmin', 'admin', 'ldap'); $this->user = $mk('usr', 'user');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->write = fn (array $s) => file_put_contents($base.'/status.json', json_encode($s));
    $this->okStatus = fn () => ['configured' => true, 'repo' => ['kind' => 'sftp', 'display' => 'sftp:u@nas:/b'], 'backup' => ['ok' => true, 'last_ok_at' => now('UTC')->subHours(3)->format('Y-m-d\TH:i:s\Z'), 'locked_files' => 12, 'added_bytes' => 5242880, 'duration_s' => 42],
        'check' => ['ok' => true, 'at' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'subset' => '3/7'], 'restore_test' => ['ok' => true, 'at' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'files' => 9, 'details' => ['9/9 fichiers identiques']],
        'integrity' => ['ok' => true, 'at' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'rows' => 12345, 'chain_ok' => true, 'anchor_ok' => true]];
});

it('droits : super-administrateur seulement', function () {
    $this->get('/admin/sauvegarde')->assertRedirect('/connexion');
    foreach ([$this->user, $this->ladmin] as $u) {
        ($this->as)($u);
        $this->get('/admin/sauvegarde')->assertForbidden();
        $this->getJson('/admin/sauvegarde/etat')->assertForbidden();
        $this->postJson('/admin/sauvegarde/action', ['action' => 'run'])->assertForbidden();
    }
    expect(scandir($this->base.'/req'))->toBe(['.', '..']);
});

it('page : non configurée → consigne en ligne de commande, aucune action possible', function () {
    ($this->as)($this->super);
    $this->get('/admin/sauvegarde')->assertOk()->assertSee('Pas encore configurée')->assertSee('nvr_core.backup setup');
    $this->postJson('/admin/sauvegarde/action', ['action' => 'run'])->assertStatus(409);
    expect(scandir($this->base.'/req'))->toBe(['.', '..']);
});

it('page : tout va bien / alertes / échecs détaillés, échappés, sans secret', function () {
    ($this->as)($this->super);
    ($this->write)(($this->okStatus)());
    $h = $this->get('/admin/sauvegarde')->assertOk()->getContent();
    expect($h)->toContain('Tout va bien')->toContain('sftp:u@nas:/b')->toContain('12 fichiers verrouillés')->toContain('intacte')->toContain('12 345');
    $s = ($this->okStatus)();
    $s['backup'] = ['ok' => false, 'error' => 'repo', 'detail' => '<script>alert(1)</script> connexion refusée', 'last_ok_at' => now('UTC')->subHours(50)->format('Y-m-d\TH:i:s\Z')];
    $s['integrity'] = ['ok' => false, 'chain_ok' => true, 'anchor_ok' => false, 'mismatched' => ['rec/cam1/<b>x</b>.mp4'], 'missing' => ['rec/cam1/y.mp4'], 'mismatched_n' => 1, 'missing_n' => 1, 'rows' => 5];
    $s['restore_test'] = ['ok' => false, 'error' => 'integrity', 'problems' => ['rec/cam1/z.mp4 : le fichier local diffère de la sauvegarde'], 'at' => now('UTC')->format('Y-m-d\TH:i:s\Z')];
    ($this->write)($s);
    $h = $this->get('/admin/sauvegarde')->assertOk()->getContent();
    expect($h)->toContain('À traiter')->toContain('depuis 50 h')->toContain('en échec (repo)')->toContain('INTÉGRITÉ')->toContain('Intégrité compromise')->toContain('Disparu sans trace')->toContain('le fichier local diffère')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')->not->toContain('<script>alert(1)')->toContain('&lt;b&gt;x&lt;/b&gt;');
});

it('actions : déposent une demande (le web n\'exécute rien), pas de doublon, valeurs inconnues refusées, auditées', function () {
    ($this->as)($this->super);
    ($this->write)(($this->okStatus)());
    $this->postJson('/admin/sauvegarde/action', ['action' => 'run'])->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'demandé'));
    expect(file_exists($this->base.'/req/run'))->toBeTrue();
    $this->postJson('/admin/sauvegarde/action', ['action' => 'run'])->assertStatus(409);                   // déjà en attente
    $this->postJson('/admin/sauvegarde/action', ['action' => 'verify'])->assertOk();
    foreach (['rm -rf', '../x', 'RUN', '', 'restore_test'] as $bad) {
        $this->postJson('/admin/sauvegarde/action', ['action' => $bad])->assertStatus(422);
    }
    expect(array_values(array_diff(scandir($this->base.'/req'), ['.', '..'])))->toBe(['run', 'verify']);
    expect(DB::table('audit_log')->where('action', 'backup_requested')->pluck('detail')->all())->toBe(['run', 'verify']);
    chmod($this->base.'/req', 0555);
    if (posix_geteuid() !== 0) {                                                                           // (root ignore les droits : cas vérifié seulement hors root)
        $this->postJson('/admin/sauvegarde/action', ['action' => 'check'])->assertStatus(409);
    }
    chmod($this->base.'/req', 0755);
});

it('état : JSON lisible, fichier absent / corrompu = vide sans erreur', function () {
    ($this->as)($this->super);
    expect($this->getJson('/admin/sauvegarde/etat')->assertOk()->json('status'))->toBe([]);
    file_put_contents($this->base.'/status.json', '{pas du json');
    expect($this->getJson('/admin/sauvegarde/etat')->assertOk()->json('alerts'))->toBe([]);
    ($this->write)(($this->okStatus)());
    expect($this->getJson('/admin/sauvegarde/etat')->json('status.repo.kind'))->toBe('sftp');
});

it('alertes : mêmes règles que le service Python', function () {
    $now = CarbonImmutable::parse('2026-12-31 12:00:00', 'UTC');
    $ok = ['configured' => true, 'backup' => ['ok' => true, 'last_ok_at' => '2026-12-31T03:20:00Z'], 'check' => ['ok' => true], 'restore_test' => ['ok' => true], 'integrity' => ['ok' => true]];
    expect(BackupStatus::alerts($ok, $now))->toBe([])->and(BackupStatus::alerts([], $now))->toBe([]);
    expect(BackupStatus::alerts(array_merge($ok, ['backup' => ['ok' => true, 'last_ok_at' => '2026-12-29T03:20:00Z']]), $now)[0])->toContain('depuis 56 h');
    expect(BackupStatus::alerts(['configured' => true, 'backup' => []], $now)[0])->toContain('toujours');
    $bad = array_merge($ok, ['backup' => ['ok' => false, 'error' => 'repo', 'last_ok_at' => '2026-12-31T03:20:00Z'], 'check' => ['ok' => false, 'error' => 'restic'], 'restore_test' => ['ok' => false, 'error' => 'integrity']]);
    expect(BackupStatus::alerts($bad, $now))->toHaveCount(3);
    expect(BackupStatus::alerts(array_merge($ok, ['integrity' => ['ok' => false, 'chain_ok' => false]]), $now)[0])->toContain('chaîne rompue');
    expect(BackupStatus::alerts(array_merge($ok, ['integrity' => ['ok' => false, 'chain_ok' => true, 'anchor_ok' => false]]), $now)[0])->toContain('ancre');
    expect(BackupStatus::alerts(array_merge($ok, ['integrity' => ['ok' => false, 'chain_ok' => true, 'anchor_ok' => true, 'mismatched_n' => 2, 'missing_n' => 1]]), $now)[0])->toContain('2 fichier(s) modifié(s), 1 disparu(s)');
});

it('surveillance : alerte les administrateurs (jamais les autres), une seule fois par problème, sans rien si tout va bien', function () {
    Queue::fake();
    $this->super; $this->ladmin;
    foreach ([$this->super, $this->ladmin, $this->user] as $u) {
        DB::table('push_subscriptions')->insert(['user_id' => $u->id, 'endpoint_hash' => hash('sha256', $u->login), 'endpoint' => 'https://fcm.googleapis.com/x'.$u->id, 'p256dh' => str_repeat('a', 87), 'auth' => 'x', 'label' => 'Chrome']);
    }
    ($this->write)(($this->okStatus)());
    $this->artisan('nvr:backup-watch')->assertSuccessful();
    Queue::assertNothingPushed();
    $s = ($this->okStatus)();
    $s['integrity'] = ['ok' => false, 'chain_ok' => false, 'rows' => 3];
    ($this->write)($s);
    $this->artisan('nvr:backup-watch')->assertSuccessful();
    $jobs = Queue::pushed(\App\Jobs\SendPush::class);
    expect($jobs)->toHaveCount(2);                                                                          // les deux administrateurs, pas l'utilisateur simple
    $owners = $jobs->map(fn ($j) => DB::table('push_subscriptions')->where('id', $j->subscriptionId)->value('user_id'))->sort()->values()->all();
    expect($owners)->toBe([$this->super->id, $this->ladmin->id])->and($jobs->first()->payload['title'])->toBe('Intégrité des enregistrements')->and($jobs->first()->payload['url'])->toBe('/admin/sauvegarde');
    $this->artisan('nvr:backup-watch')->assertSuccessful();
    expect(Queue::pushed(\App\Jobs\SendPush::class))->toHaveCount(2);                                      // pas de harcèlement
    expect(DB::table('audit_log')->where('action', 'backup_alert')->count())->toBe(1);
});

it('navigation : le lien Sauvegarde n\'est proposé qu\'au super-administrateur ; commande planifiée', function () {
    ($this->as)($this->ladmin);
    expect($this->get('/')->getContent())->not->toContain('href="/admin/sauvegarde"');
    ($this->as)($this->super);
    expect($this->get('/')->getContent())->toContain('href="/admin/sauvegarde"');
    expect(collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->contains(fn ($e) => str_contains((string) $e->command, 'nvr:backup-watch')))->toBeTrue();
});
