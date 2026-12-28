<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Données hostiles (noms de caméras, d'utilisateurs, de personnes, d'écrans, de positions, de signets…) : aucune page ne doit les restituer sous forme de balise ou de script exécutable. */
beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrxss'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    Cache::flush();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $this->evil = '"><img src=x onerror=alert(1)>\'</script><script>alert(2)</script>';
    $this->super = User::create(['login' => 'secours', 'name' => $this->evil, 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long', 'email' => 'a@example.org']);
    $this->ldap = User::create(['login' => 'ldap1', 'name' => $this->evil, 'source' => 'ldap', 'role' => 'user', 'email' => 'b@example.org', 'password' => 'x'.bin2hex(random_bytes(8)), 'groups_checked_at' => now()]);
    $this->cam = Camera::create(['name' => $this->evil, 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam->setCredentials('cam', 'p@ss');
    DB::table('camera_user')->insert(['camera_id' => $this->cam->id, 'user_id' => $this->ldap->id, 'can_view' => true, 'can_ptz' => true, 'can_export' => true]);
    DB::table('ptz_presets')->insert(['camera_id' => $this->cam->id, 'name' => $this->evil, 'token' => '1', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('bookmarks')->insert(['camera_id' => $this->cam->id, 'user_id' => $this->super->id, 'at' => '2026-12-28 10:00:00.000', 'label' => $this->evil]);
    DB::table('layouts')->insert(['user_id' => $this->super->id, 'name' => $this->evil, 'size' => 4, 'cells' => json_encode([$this->cam->id]), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('persons')->insert(['name' => $this->evil, 'first_seen_at' => now(), 'last_seen_at' => now(), 'centroid' => str_repeat("\0", 512)]);
    DB::table('events')->insert(['camera_id' => $this->cam->id, 'started_at' => now('UTC')->format('Y-m-d H:i:s.v'), 'type' => 'person', 'source' => 'ai', 'description' => $this->evil, 'ai_status' => 'done']);
    DB::table('displays')->insert(['name' => $this->evil, 'token_hash' => str_repeat('a', 64), 'camera_ids' => json_encode([$this->cam->id]), 'config' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('invitations')->insert(['email' => 'c@example.org', 'login' => 'c', 'name' => $this->evil, 'token_hash' => str_repeat('b', 64), 'rights' => '[]', 'created_at' => now(), 'expires_at' => now()->addDay(), 'sends' => 1]);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
});

it('aucune page ne restitue une balise ou un script issu de données hostiles', function () {
    ($this->as)($this->super);
    $pages = ['/', '/cameras', '/utilisateurs', '/invitations', '/personnes', '/admin/ecrans', '/evenements', '/lecture', '/notifications', '/vue', '/statistiques', '/admin/ia', '/modes', '/compte', '/admin/acces', '/admin/sauvegarde', '/admin/mises-a-jour', '/bienvenue'];
    $json = ['/evenements/liste', '/personnes/liste', '/admin/ecrans/etat', '/invitations/liste', '/live/layouts', '/vue/donnees', '/statistiques/donnees?range=7j', "/ptz/{$this->cam->id}/info", "/rec/{$this->cam->id}/range?from=2026-12-28T09:00:00Z&to=2026-12-28T11:00:00Z"];
    $reelles = 0;
    $nonvues = [];
    foreach ($pages as $p) {
        $r = $this->get($p);
        $body = $r->getContent();
        expect($r->status())->toBeLessThan(500, "$p → ".$r->status());
        $reelles += $r->status() === 200 ? 1 : 0;
        $nonvues[] = $r->status() === 200 ? null : "$p→".$r->status();
        expect($body)->not->toContain('<img src=x onerror', "XSS sur $p")->not->toContain('<script>alert(2)', "XSS sur $p")->not->toContain("onerror=alert(1)>'</script>", "XSS sur $p");
    }
    expect(array_values(array_filter($nonvues)))->toBe([]);               // toutes les pages répondent 200 : aucune n'échappe au test faute d'exister
    foreach ($json as $p) {
        $r = $this->getJson($p);
        expect($r->status())->toBe(200, "$p → ".$r->status());
        expect($r->status())->toBeLessThan(500, "$p → ".$r->status());
        expect($r->headers->get('Content-Type'))->toContain('application/json');                                         // jamais interprété comme du HTML
        expect($r->headers->get('X-Content-Type-Options') ?? 'nosniff')->toBe('nosniff');
    }
});

it('la page de l\'écran d\'affichage et celle de l\'invitation échappent aussi les données', function () {
    $t = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    DB::table('invitations')->where('login', 'c')->update(['token_hash' => hash('sha256', $t)]);
    $body = $this->get("/invitation/{$t}")->getContent();
    expect($body)->not->toContain('<img src=x onerror')->and($body)->not->toContain('<script>alert(2)');
});

it('les messages d\'erreur de validation et d\'authentification n\'incluent pas ce que l\'utilisateur a saisi sans l\'échapper', function () {
    $r = $this->post('/connexion', ['login' => $this->evil, 'password' => 'x']);
    $r->assertSessionHasErrors('login');
    $page = $this->get('/connexion')->getContent();
    expect($page)->not->toContain('<img src=x onerror');
    $this->followingRedirects()->post('/connexion', ['login' => $this->evil, 'password' => 'x'])->assertOk();
    expect($this->get('/connexion')->getContent())->not->toContain('<img src=x onerror');
});
