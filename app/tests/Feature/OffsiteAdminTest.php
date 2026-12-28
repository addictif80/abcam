<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Offsite;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvroff'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Cache::flush();
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $mk = fn ($l, $role, $src = 'local') => User::create(['login' => $l, 'name' => $l, 'source' => $src, 'role' => $role, 'password' => 'un-mot-de-passe-long', 'groups_checked_at' => now()]);
    $this->super = $mk('secours', 'admin'); $this->ladmin = $mk('ladmin', 'admin', 'ldap'); $this->user = $mk('usr', 'user');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->body = ['host' => '100.64.0.9', 'port' => 445, 'user' => 'nvr', 'password' => 'Un-Mot-De-Passe-NAS', 'share' => 'sauvegardes', 'folder' => 'NVR-Maison'];
    $this->cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->enable = function () {
        Settings::set('offsite_enabled', '1'); Settings::set('offsite_host', '100.64.0.9'); Settings::set('offsite_user', 'nvr'); Settings::set('offsite_password', 'Un-Mot-De-Passe-NAS', true);
        Settings::set('offsite_share', 'sauvegardes'); Settings::set('offsite_folder', 'NVR'); Settings::set('offsite_key', 'NVRK-AAAA-BBBB', true);
    };
});

it('droits : super-administrateur seulement, rien n\'est enregistré ni transmis sinon', function () {
    $this->get('/admin/sauvegarde')->assertRedirect('/connexion');
    foreach ([$this->user, $this->ladmin] as $u) {
        ($this->as)($u);
        $this->get('/admin/sauvegarde')->assertForbidden();
        $this->getJson('/admin/sauvegarde/etat')->assertForbidden();
        foreach (['partages', 'dossiers', 'dossiers/creer', 'essai', 'enregistrer', 'desactiver', 'cle', 'action/verify'] as $p) {
            $this->postJson('/admin/sauvegarde/'.$p, $this->body + ['path' => 'x'])->assertForbidden();
        }
    }
    expect(Settings::has('offsite_host'))->toBeFalse()->and($this->core->calls)->toBe([]);
    ($this->as)($this->super);
    $this->get('/admin/sauvegarde')->assertOk()->assertSee('Sauvegarde hors site')->assertSee('à la volée');
});

it('connexion récente exigée (la clé et la destination sont sensibles)', function () {
    test()->actingAs($this->super)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->subHour()->timestamp]);
    $this->postJson('/admin/sauvegarde/cle')->assertForbidden();
    $this->postJson('/admin/sauvegarde/enregistrer', $this->body)->assertForbidden();
});

it('navigation : les identifiants partent à nvr-core, rien n\'est enregistré, le mot de passe n\'est jamais renvoyé', function () {
    ($this->as)($this->super);
    $this->core->replies['POST /offsite/shares'] = [200, ['ok' => true, 'data' => [['name' => 'sauvegardes', 'comment' => '']]]];
    $r = $this->postJson('/admin/sauvegarde/partages', ['host' => '100.64.0.9', 'user' => 'nvr', 'password' => 'Un-Mot-De-Passe-NAS'])->assertOk();
    expect($r->json('data.0.name'))->toBe('sauvegardes')->and($r->getContent())->not->toContain('Un-Mot-De-Passe-NAS')
        ->and($this->core->calls[0][1])->toBe('/offsite/shares')->and($this->core->calls[0][2]['password'])->toBe('Un-Mot-De-Passe-NAS')->and(Settings::has('offsite_host'))->toBeFalse();
    $this->core->replies['POST /offsite/folders'] = [200, ['ok' => true, 'data' => [['name' => 'Videos', 'mtime' => 1]]]];
    $this->postJson('/admin/sauvegarde/dossiers', $this->body + ['path' => 'Videos'])->assertOk()->assertJsonPath('data.0.name', 'Videos');
    expect(end($this->core->calls)[2])->toMatchArray(['share' => 'sauvegardes', 'path' => 'Videos']);
    // erreurs : codes courts → messages lisibles, jamais le texte brut du serveur
    foreach (['auth' => 'refusé', 'network' => 'injoignable', 'perm' => 'droit', 'share' => 'n\'existe pas'] as $code => $word) {
        $this->core->replies['POST /offsite/shares'] = [200, ['ok' => false, 'code' => $code]];
        $x = $this->postJson('/admin/sauvegarde/partages', ['host' => '100.64.0.9', 'user' => 'nvr', 'password' => 'p'])->assertOk();
        expect($x->json('ok'))->toBeFalse()->and($x->json('message'))->toContain($word);
    }
    $this->core->down = true;
    $this->postJson('/admin/sauvegarde/partages', ['host' => '100.64.0.9', 'user' => 'nvr', 'password' => 'p'])->assertStatus(503);
});

it('validation : adresse, compte, partage, chemins et mot de passe', function () {
    ($this->as)($this->super);
    foreach ([['host' => 'a b'], ['host' => 'x;rm'], ['host' => ''], ['user' => 'a\\b'], ['user' => 'a/b'], ['port' => 70000], ['share' => 'a/b'], ['share' => 'a:b'], ['password' => '']] as $bad) {
        $this->postJson('/admin/sauvegarde/dossiers', $bad + $this->body)->assertStatus(422);
    }
    expect($this->core->calls)->toBe([]);
    $this->postJson('/admin/sauvegarde/partages', ['host' => '100.64.0.9', 'user' => 'nvr'])->assertStatus(422);       // pas de mot de passe et rien d'enregistré
});

it('mot de passe enregistré : réutilisé pour le même serveur et le même compte seulement', function () {
    ($this->as)($this->super);
    ($this->enable)();
    $this->core->replies['POST /offsite/shares'] = [200, ['ok' => true, 'data' => []]];
    $this->postJson('/admin/sauvegarde/partages', ['host' => '100.64.0.9', 'user' => 'nvr'])->assertOk();
    expect(end($this->core->calls)[2]['password'])->toBe('Un-Mot-De-Passe-NAS');
    $this->postJson('/admin/sauvegarde/partages', ['host' => '203.0.113.5', 'user' => 'nvr'])->assertStatus(422);                    // autre serveur : jamais le mot de passe enregistré
    $this->postJson('/admin/sauvegarde/partages', ['host' => '100.64.0.9', 'user' => 'autre'])->assertStatus(422);
});

it('enregistrement : clé générée par nvr-core et affichée une seule fois, secrets chiffrés, synchronisation', function () {
    ($this->as)($this->super);
    $this->core->replies['POST /offsite/newkey'] = [200, ['key' => 'NVRK-TEST-TEST-KEY1']];
    $r = $this->postJson('/admin/sauvegarde/enregistrer', $this->body + ['kbps' => 500])->assertOk();
    expect($r->json('new_key'))->toBe('NVRK-TEST-TEST-KEY1')->and(Offsite::enabled())->toBeTrue();
    foreach (['offsite_password', 'offsite_key'] as $k) {
        expect((int) DB::table('settings')->where('key', $k)->value('is_secret'))->toBe(1)->and((string) DB::table('settings')->where('key', $k)->value('value'))->not->toContain('NVRK-TEST')->not->toContain('Un-Mot-De-Passe');
    }
    $sync = collect($this->core->calls)->first(fn ($c) => $c[1] === '/sync');
    expect($sync[2]['offsite'])->toMatchArray(['enabled' => true, 'host' => '100.64.0.9', 'user' => 'nvr', 'password' => 'Un-Mot-De-Passe-NAS', 'share' => 'sauvegardes', 'folder' => 'NVR-Maison', 'key' => 'NVRK-TEST-TEST-KEY1', 'kbps' => 500]);
    expect(DB::table('audit_log')->where('action', 'offsite_enabled')->exists())->toBeTrue();
    // 2e enregistrement : la clé n'est PAS régénérée (sinon les anciennes copies deviendraient illisibles) ni renvoyée
    $this->core->calls = [];
    $r2 = $this->postJson('/admin/sauvegarde/enregistrer', ['password' => ''] + $this->body)->assertOk();
    expect($r2->json('new_key'))->toBeNull()->and(collect($this->core->calls)->contains(fn ($c) => $c[1] === '/offsite/newkey'))->toBeFalse()->and(Settings::get('offsite_key'))->toBe('NVRK-TEST-TEST-KEY1');
    // l'état n'expose aucun secret
    $st = $this->getJson('/admin/sauvegarde/etat')->assertOk()->getContent();
    expect($st)->not->toContain('Un-Mot-De-Passe')->not->toContain('NVRK-TEST')->and($this->get('/admin/sauvegarde')->getContent())->not->toContain('Un-Mot-De-Passe')->not->toContain('NVRK-TEST');
});

it('clé : affichée à la demande (journalisée), désactivation, actions', function () {
    ($this->as)($this->super);
    $this->postJson('/admin/sauvegarde/cle')->assertNotFound();
    ($this->enable)();
    $this->postJson('/admin/sauvegarde/cle')->assertOk()->assertJsonPath('key', 'NVRK-AAAA-BBBB');
    expect(DB::table('audit_log')->where('action', 'offsite_key_shown')->exists())->toBeTrue();
    $this->postJson('/admin/sauvegarde/action/verify')->assertOk();
    expect(end($this->core->calls)[1])->toBe('/offsite/verify');
    $this->postJson('/admin/sauvegarde/action/format-disque')->assertNotFound();
    $this->postJson('/admin/sauvegarde/desactiver')->assertOk();
    expect(Offsite::enabled())->toBeFalse();
    $this->postJson('/admin/sauvegarde/action/verify')->assertStatus(409);
});

it('verrouillage : événement, vignette, clip et segments de relecture sont mis en file ; rien si inactif ; chemins invalides ignorés', function () {
    $ev = fn ($o = []) => DB::table('events')->insertGetId($o + ['camera_id' => $this->cam->id, 'started_at' => '2026-12-24 10:00:00.000', 'ended_at' => '2026-12-24 10:00:10.000', 'type' => 'person', 'source' => 'motion',
        'image_path' => 'ev/cam1/20261224T100000Z_1.jpg', 'thumb_path' => 'ev/cam1/20261224T100000Z_1_t.jpg', 'clip_path' => 'ev/cam1/20261224T100000Z_1.mp4']);
    $seg = fn ($start, $path) => DB::table('segments')->insert(['camera_id' => $this->cam->id, 'start_at' => $start, 'end_at' => date('Y-m-d H:i:s', strtotime($start.' UTC') + 60), 'size' => 1, 'path' => $path]);
    $seg('2026-12-24 10:00:00', 'rec/cam1/20261224T100000Z.mp4'); $seg('2026-12-24 09:59:00', 'rec/cam1/20261224T095900Z.mp4'); $seg('2026-12-24 15:00:00', 'rec/cam1/20261224T150000Z.mp4');
    $seg('2026-12-24 10:00:30', '../../etc/passwd');
    ($this->as)($this->super);
    $e1 = $ev();
    $this->postJson("/evenements/{$e1}/verrou", ['locked' => true])->assertOk();
    expect(DB::table('offsite_files')->count())->toBe(0);                                                          // copie inactive : rien
    ($this->enable)();
    $this->postJson("/evenements/{$e1}/verrou", ['locked' => false])->assertOk();
    $this->postJson("/evenements/{$e1}/verrou", ['locked' => true])->assertOk();
    $paths = DB::table('offsite_files')->orderBy('path')->pluck('path')->all();
    expect($paths)->toBe(['ev/cam1/20261224T100000Z_1.jpg', 'ev/cam1/20261224T100000Z_1.mp4', 'ev/cam1/20261224T100000Z_1_t.jpg', 'rec/cam1/20261224T095900Z.mp4', 'rec/cam1/20261224T100000Z.mp4'])
        ->and(DB::table('offsite_files')->where('state', 'pending')->count())->toBe(5)->and(DB::table('offsite_files')->where('root', 'vol')->count())->toBe(5);
    $this->postJson("/evenements/{$e1}/verrou", ['locked' => true])->assertOk();                                  // doublon : une seule ligne par fichier
    expect(DB::table('offsite_files')->count())->toBe(5);
    $bad = $ev(['image_path' => 'ev/cam1/../../etc/shadow.jpg', 'thumb_path' => '/etc/passwd', 'clip_path' => null]);
    $this->postJson("/evenements/{$bad}/verrou", ['locked' => true])->assertOk();
    expect(DB::table('offsite_files')->count())->toBe(5);
});

it('verrouillage d\'une plage depuis la timeline : segments en file', function () {
    ($this->enable)();
    DB::table('camera_user')->insert(['camera_id' => $this->cam->id, 'user_id' => $this->super->id, 'can_view' => true, 'can_ptz' => false, 'can_export' => true]);
    DB::table('segments')->insert(['camera_id' => $this->cam->id, 'start_at' => '2026-12-24 10:00:00.000', 'end_at' => '2026-12-24 10:01:00.000', 'size' => 1, 'path' => 'rec/cam1/20261224T100000Z.mp4']);
    ($this->as)($this->super);
    $this->postJson("/rec/{$this->cam->id}/verrou", ['from' => '2026-12-24T09:59:00Z', 'to' => '2026-12-24T10:02:00Z', 'locked' => true])->assertOk();
    expect(DB::table('offsite_files')->pluck('path')->all())->toBe(['rec/cam1/20261224T100000Z.mp4']);
});

it('alertes : celles de nvr-core, plus la disparition du service ; la commande notifie les administrateurs', function () {
    expect(Offsite::alerts())->toBe([]);                                                                            // inactif
    ($this->enable)();
    expect(Offsite::alerts())->toHaveCount(1)->and(Offsite::alerts()[0])->toContain('ne répond plus');
    DB::table('offsite_state')->insert(['k' => 'status', 'v' => json_encode(['at' => now('UTC')->subMinutes(20)->format('Y-m-d\TH:i:s\Z'), 'alerts' => []]), 'updated_at' => now()]);
    expect(Offsite::alerts()[0])->toContain('ne répond plus');                                                      // état périmé
    DB::table('offsite_state')->where('k', 'status')->update(['v' => json_encode(['at' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'alerts' => ['2 fichier(s) en échec d\'envoi', 'INTÉGRITÉ : chaîne rompue']])]);
    expect(Offsite::alerts())->toBe(['2 fichier(s) en échec d\'envoi', 'INTÉGRITÉ : chaîne rompue']);
    $this->artisan('nvr:offsite-watch')->expectsOutputToContain('INTÉGRITÉ')->assertSuccessful();
    DB::table('offsite_state')->where('k', 'status')->update(['v' => json_encode(['at' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'alerts' => []])]);
    $this->artisan('nvr:offsite-watch')->expectsOutputToContain('tout va bien')->assertSuccessful();
});

it('état : lecture seule de ce que nvr-core a écrit', function () {
    ($this->as)($this->super);
    DB::table('offsite_state')->insert([['k' => 'status', 'v' => json_encode(['at' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'counts' => ['done' => 4, 'pending' => 1], 'alerts' => []]), 'updated_at' => now()],
        ['k' => 'verify', 'v' => json_encode(['ok' => true, 'checked' => 4, 'sample' => 4]), 'updated_at' => now()]]);
    $j = $this->getJson('/admin/sauvegarde/etat')->assertOk()->json();
    expect($j['status']['counts']['done'])->toBe(4)->and($j['verify']['ok'])->toBeTrue()->and($j['restore'])->toBe([])->and($j['cfg']['has_key'])->toBeFalse();
});
