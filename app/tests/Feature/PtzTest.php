<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\CoreClient;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrptz'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Storage::fake('local');
    Cache::flush();
    Settings::set('setup_done', '1');
    $this->core = new FakeCore;
    app()->instance(CoreClient::class, $this->core);
    $mk = fn ($l, $r) => User::create(['login' => $l, 'name' => $l, 'role' => $r, 'password' => 'un-mot-de-passe-long']);
    $this->admin = $mk('admin', 'admin');
    $this->user = $mk('user', 'user');
    $this->viewer = $mk('viewer', 'viewer');
    $this->cam = Camera::create(['name' => 'Entrée', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam2 = Camera::create(['name' => 'Jardin', 'ip' => '192.168.1.22', 'credentials' => 'x']);
    DB::table('camera_user')->insert([
        ['camera_id' => $this->cam->id, 'user_id' => $this->user->id, 'can_view' => true, 'can_ptz' => true, 'can_export' => false],
        ['camera_id' => $this->cam->id, 'user_id' => $this->viewer->id, 'can_view' => true, 'can_ptz' => true, 'can_export' => false],
    ]);
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp]);
    $this->core->replies['GET /ptz/'.$this->cam->id.'/caps'] = [200, ['pan_tilt' => true, 'zoom' => true, 'presets' => true, 'max_presets' => 16, 'home' => false]];
});

it('refuse tout pilotage sans le droit PTZ (viewer, autre caméra, anonyme)', function () {
    $id = $this->cam->id;
    $this->postJson("/ptz/$id/move", ['pan' => 1])->assertStatus(401);
    ($this->as)($this->viewer);                       // droit en base mais rôle « viewer » : refus
    $this->postJson("/ptz/$id/move", ['pan' => 1])->assertForbidden();
    $this->postJson("/ptz/$id/stop")->assertForbidden();
    $this->postJson("/ptz/$id/presets", ['name' => 'x'])->assertForbidden();
    ($this->as)($this->user);
    $this->postJson("/ptz/{$this->cam2->id}/move", ['pan' => 1])->assertForbidden();   // pas de droit sur cette caméra
    expect($this->core->calls)->toBeEmpty();
});

it('info : masque les commandes sans droit PTZ et renvoie les capacités lues', function () {
    ($this->as)($this->viewer);
    $r = $this->getJson("/ptz/{$this->cam->id}/info")->assertOk()->json();
    expect($r['can_ptz'])->toBeFalse()->and($r['caps']['pan_tilt'])->toBeFalse();
    expect($this->core->calls)->toBeEmpty();
    ($this->as)($this->user);
    $r = $this->getJson("/ptz/{$this->cam->id}/info")->assertOk()->json();
    expect($r['can_ptz'])->toBeTrue()->and($r['caps'])->toBe(['pan_tilt' => true, 'zoom' => true, 'presets' => true, 'max_presets' => 16, 'home' => false]);
    expect($this->cam->fresh()->capabilities['zoom'])->toBeTrue();
    ($this->as)($this->user);
    $this->getJson("/ptz/{$this->cam2->id}/info")->assertForbidden();   // pas même « voir »
});

it('transmet un mouvement borné et refuse les valeurs hors limites', function () {
    ($this->as)($this->user);
    $id = $this->cam->id;
    $this->postJson("/ptz/$id/move", ['pan' => 0.5, 'tilt' => -0.25, 'zoom' => 0])->assertOk();
    expect($this->core->calls[0])->toBe(['POST', "/ptz/$id/move", ['pan' => 0.5, 'tilt' => -0.25, 'zoom' => 0.0, 'seconds' => 1.0]]);
    $this->postJson("/ptz/$id/move", ['pan' => 2])->assertStatus(422);
    $this->postJson("/ptz/$id/move", ['pan' => 'x'])->assertStatus(422);
    expect(count($this->core->calls))->toBe(1);
});

it('enregistre une position (nom unique, vignette, journal) et la rejoue', function () {
    ($this->as)($this->user);
    $id = $this->cam->id;
    $this->core->replies['POST /ptz/'.$id.'/preset'] = [200, ['token' => 'p7']];
    $this->core->replies['GET /camera/'.$id.'/frame'] = [200, ['jpeg_b64' => base64_encode("\xff\xd8\xff\xe0JFIF")]];
    $pid = $this->postJson("/ptz/$id/presets", ['name' => 'Portail'])->assertCreated()->json('id');
    expect(DB::table('ptz_presets')->where('id', $pid)->first())->toMatchObject(['token' => 'p7', 'name' => 'Portail', 'has_thumb' => 1]);
    Storage::disk('local')->assertExists("ptz/$id/$pid.jpg");
    $this->postJson("/ptz/$id/presets", ['name' => 'Portail'])->assertStatus(422);                 // nom déjà pris
    $this->postJson("/ptz/$id/presets", ['name' => '<b>x</b>'])->assertStatus(422);                // caractères interdits
    $this->postJson("/ptz/presets/$pid/goto")->assertOk();
    expect(end($this->core->calls))->toBe(['POST', "/ptz/$id/goto", ['token' => 'p7']]);
    expect(DB::table('audit_log')->where('action', 'ptz_preset_saved')->count())->toBe(1);
});

it('ne crée pas de position si la caméra refuse, et garde la position sans vignette', function () {
    ($this->as)($this->user);
    $id = $this->cam->id;
    $this->core->replies['POST /ptz/'.$id.'/preset'] = [502, ['error' => 'too many presets']];
    $this->postJson("/ptz/$id/presets", ['name' => 'A'])->assertStatus(502)->assertJsonFragment(['error' => 'too many presets']);
    expect(DB::table('ptz_presets')->count())->toBe(0);
    $this->core->replies['POST /ptz/'.$id.'/preset'] = [200, ['token' => 'p1']];
    $this->core->replies['GET /camera/'.$id.'/frame'] = [502, ['error' => 'aucune image']];
    $pid = $this->postJson("/ptz/$id/presets", ['name' => 'B'])->assertCreated()->json('id');
    expect(DB::table('ptz_presets')->where('id', $pid)->value('has_thumb'))->toBe(0);
    $this->getJson("/ptz/presets/$pid/thumb")->assertNotFound();
});

it('limite à 16 positions par caméra', function () {
    ($this->as)($this->user);
    $id = $this->cam->id;
    for ($i = 0; $i < 16; $i++) {
        DB::table('ptz_presets')->insert(['camera_id' => $id, 'name' => "P$i", 'token' => "t$i", 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->postJson("/ptz/$id/presets", ['name' => 'Une de trop'])->assertStatus(422);
});

it('une seule position de repos par caméra, réversible', function () {
    ($this->as)($this->user);
    $id = $this->cam->id;
    $a = DB::table('ptz_presets')->insertGetId(['camera_id' => $id, 'name' => 'A', 'token' => 'a', 'created_at' => now(), 'updated_at' => now()]);
    $b = DB::table('ptz_presets')->insertGetId(['camera_id' => $id, 'name' => 'B', 'token' => 'b', 'created_at' => now(), 'updated_at' => now()]);
    $this->postJson("/ptz/presets/$a/repos")->assertOk();
    $this->postJson("/ptz/presets/$b/repos")->assertOk();
    expect(DB::table('ptz_presets')->where('is_rest', true)->pluck('id')->all())->toBe([$b]);
    $this->postJson("/ptz/presets/$b/repos")->assertOk();
    expect(DB::table('ptz_presets')->where('is_rest', true)->count())->toBe(0);
});

it('la vignette n\'est servie qu\'avec le droit de voir, sans cache', function () {
    $id = $this->cam->id;
    $pid = DB::table('ptz_presets')->insertGetId(['camera_id' => $id, 'name' => 'A', 'token' => 'a', 'has_thumb' => true, 'created_at' => now(), 'updated_at' => now()]);
    Storage::disk('local')->put("ptz/$id/$pid.jpg", "\xff\xd8\xff");
    ($this->as)($this->user);
    $r = $this->get("/ptz/presets/$pid/thumb")->assertOk();
    expect($r->headers->get('Content-Type'))->toBe('image/jpeg')->and($r->headers->get('Cache-Control'))->toContain('no-store');
    $other = User::create(['login' => 'x', 'name' => 'x', 'role' => 'user', 'password' => 'un-mot-de-passe-long']);
    ($this->as)($other);
    $this->get("/ptz/presets/$pid/thumb")->assertForbidden();
    $this->postJson("/ptz/presets/$pid/goto")->assertForbidden();
    $this->postJson("/ptz/presets/$pid/supprimer")->assertForbidden();
    expect(DB::table('ptz_presets')->count())->toBe(1);
});

it('supprime une position et sa vignette', function () {
    ($this->as)($this->user);
    $id = $this->cam->id;
    $pid = DB::table('ptz_presets')->insertGetId(['camera_id' => $id, 'name' => 'A', 'token' => 'a', 'has_thumb' => true, 'created_at' => now(), 'updated_at' => now()]);
    Storage::disk('local')->put("ptz/$id/$pid.jpg", "\xff\xd8\xff");
    $this->postJson("/ptz/presets/$pid/supprimer")->assertOk();
    expect(DB::table('ptz_presets')->count())->toBe(0);
    Storage::disk('local')->assertMissing("ptz/$id/$pid.jpg");
});

it('nvr-core injoignable : erreur claire, rien de créé', function () {
    ($this->as)($this->user);
    $this->core->down = true;
    $this->postJson("/ptz/{$this->cam->id}/move", ['pan' => 1])->assertStatus(503);
    $this->postJson("/ptz/{$this->cam->id}/presets", ['name' => 'A'])->assertStatus(503);
    expect(DB::table('ptz_presets')->count())->toBe(0);
});


it('info : une lecture des capacités qui échoue est signalée et jamais mise en cache', function () {
    ($this->as)($this->user);
    $id = $this->cam->id;
    $this->core->replies['GET /ptz/'.$id.'/caps'] = [502, ['error' => 'caméra injoignable ou réponse invalide']];
    $r = $this->getJson("/ptz/$id/info")->assertOk()->json();
    expect($r['error'])->toBe('caméra injoignable ou réponse invalide')->and($r['caps']['pan_tilt'])->toBeFalse();
    // la caméra revient : la lecture suivante réussit (rien n'a été mémorisé)
    $this->core->replies['GET /ptz/'.$id.'/caps'] = [200, ['pan_tilt' => true, 'zoom' => false, 'presets' => true, 'max_presets' => 8, 'home' => false]];
    $r = $this->getJson("/ptz/$id/info")->assertOk()->json();
    expect($r['error'])->toBeNull()->and($r['caps']['pan_tilt'])->toBeTrue();
});


it('respecte la limite de positions annoncée par la caméra (8)', function () {
    ($this->as)($this->user);
    $id = $this->cam->id;
    $this->cam->update(['capabilities' => ['pan_tilt' => true, 'zoom' => false, 'presets' => true, 'max_presets' => 8, 'home' => false]]);
    for ($i = 0; $i < 8; $i++) {
        DB::table('ptz_presets')->insert(['camera_id' => $id, 'name' => "P$i", 'token' => "t$i", 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->postJson("/ptz/$id/presets", ['name' => 'Neuvième'])->assertStatus(422)->assertJsonFragment(['message' => 'Nombre maximal de positions atteint (8 pour cette caméra).']);
    expect($this->core->calls)->toBeEmpty();
});


it('renvoie les caméras à nvr-core et réessaie quand il ne les connaît plus (redémarrage)', function () {
    ($this->as)($this->user);
    $id = $this->cam->id;
    $this->cam->setCredentials('cam', 'secret');
    $unknown = [404, ['error' => 'caméra inconnue du service (synchronisation en attente ?)']];
    $this->core->sequence['POST /ptz/'.$id.'/move'] = [$unknown, [200, ['ok' => true]]];
    $this->postJson("/ptz/$id/move", ['pan' => 0.5])->assertOk();
    $paths = array_map(fn ($c) => $c[0].' '.$c[1], $this->core->calls);
    expect($paths)->toBe(['POST /ptz/'.$id.'/move', 'POST /sync', 'POST /ptz/'.$id.'/move']);
    // ... mais une seule fois : jamais de boucle
    $this->core->calls = [];
    $this->core->sequence['POST /ptz/'.$id.'/stop'] = [$unknown, $unknown, $unknown];
    $this->postJson("/ptz/$id/stop")->assertStatus(404);
    expect(count($this->core->calls))->toBe(3);
});

it('la synchronisation des caméras n\'est pas lancée en arrière-plan (service oneshot)', function () {
    $ev = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'nvr:sync-cameras'));
    expect($ev)->not->toBeNull()->and($ev->runInBackground)->toBeFalse()->and($ev->expression)->toBe('* * * * *');
});

it('les limites de débit des routes sont indépendantes (le joystick ne bloque pas la mémorisation d\'une position)', function () {
    ($this->as)($this->user);
    $id = $this->cam->id;
    $this->core->replies['POST /ptz/'.$id.'/preset'] = [200, ['token' => 'p1']];
    $this->core->replies['GET /camera/'.$id.'/frame'] = [502, ['error' => 'x']];
    for ($i = 0; $i < 40; $i++) {                                    // bien plus que la limite des positions (20 par minute)
        $this->postJson("/ptz/$id/move", ['pan' => 0.1])->assertOk();
    }
    $this->postJson("/ptz/$id/presets", ['name' => 'Toujours possible'])->assertCreated();
});

it('chaque route a son propre compteur de limite (aucun préfixe partagé)', function () {
    $prefixes = [];
    foreach (app('router')->getRoutes() as $r) {
        foreach ($r->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'throttle:')) {
                $parts = explode(',', substr($m, 9));
                expect(count($parts))->toBeGreaterThanOrEqual(3, "route {$r->uri()} : la limite doit avoir un préfixe propre");
                $prefixes[] = $parts[2];
            }
        }
    }
    expect($prefixes)->not->toBeEmpty()->and(count($prefixes))->toBe(count(array_unique($prefixes)));
});
