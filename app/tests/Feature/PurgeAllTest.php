<?php

use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrpurge'.bin2hex(random_bytes(4));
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
});

it('droits : super-administrateur seulement, rien n\'est transmis à nvr-core sinon', function () {
    $this->postJson('/stockage/purger', ['include_locked' => false, 'confirm' => 'PURGER'])->assertStatus(401);
    foreach ([$this->user, $this->ladmin] as $u) {
        ($this->as)($u);
        $this->postJson('/stockage/purger', ['include_locked' => false, 'confirm' => 'PURGER'])->assertForbidden();
        $this->getJson('/stockage/purge-etat')->assertForbidden();
    }
    test()->actingAs($this->super)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->subHour()->timestamp]);
    $this->postJson('/stockage/purger', ['include_locked' => false, 'confirm' => 'PURGER'])->assertForbidden();                    // connexion récente exigée
    expect(collect($this->core->calls)->contains(fn ($c) => $c[1] === '/purge/all'))->toBeFalse()->and(DB::table('audit_log')->where('action', 'purge_all')->exists())->toBeFalse();
});

it('confirmation à saisir exactement ; une autre phrase pour inclure les éléments verrouillés', function () {
    ($this->as)($this->super);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    foreach (['', 'purger', 'PURGER ', 'PURGER TOUT', 'oui', 'OK'] as $i => $bad) {
        if ($bad === 'PURGER ') {
            continue;                                                                                                          // les espaces autour sont ignorés (voir plus bas)
        }
        $this->postJson('/stockage/purger', ['include_locked' => false, 'confirm' => $bad])->assertStatus(422);
    }
    foreach (['PURGER', 'purger tout', 'PURGER  TOUT', ''] as $bad) {
        $this->postJson('/stockage/purger', ['include_locked' => true, 'confirm' => $bad])->assertStatus(422);
    }
    $this->postJson('/stockage/purger', ['confirm' => 'PURGER'])->assertStatus(422);                                         // le choix des verrouillés est obligatoire et explicite
    $this->postJson('/stockage/purger', ['include_locked' => 'peut-être', 'confirm' => 'PURGER'])->assertStatus(422);
    expect(collect($this->core->calls)->contains(fn ($c) => $c[1] === '/purge/all'))->toBeFalse();
    $this->postJson('/stockage/purger', ['include_locked' => false, 'confirm' => ' PURGER '])->assertOk();
    expect(end($this->core->calls))->toBe(['POST', '/purge/all', ['include_locked' => false]]);
    $this->postJson('/stockage/purger', ['include_locked' => true, 'confirm' => 'PURGER TOUT'])->assertOk();
    expect(end($this->core->calls))->toBe(['POST', '/purge/all', ['include_locked' => true]]);
    expect(DB::table('audit_log')->where('action', 'purge_all')->orderBy('id')->pluck('detail')->all())->toBe(['sans les éléments verrouillés', 'avec les éléments verrouillés']);
});

it('erreurs de nvr-core : service arrêté, purge déjà en cours, refus', function () {
    ($this->as)($this->super);
    $this->core->down = true;
    $this->postJson('/stockage/purger', ['include_locked' => false, 'confirm' => 'PURGER'])->assertStatus(503)->assertJsonPath('message', 'nvr-core injoignable : rien n\'a été supprimé.');
    $this->core->down = false;
    $this->core->replies['POST /purge/all'] = [409, ['error' => 'une purge est déjà en cours']];
    $this->postJson('/stockage/purger', ['include_locked' => false, 'confirm' => 'PURGER'])->assertStatus(409);
    $this->core->replies['POST /purge/all'] = [503, ['error' => 'enregistrement non configuré']];
    $this->postJson('/stockage/purger', ['include_locked' => false, 'confirm' => 'PURGER'])->assertStatus(502);
    expect(DB::table('audit_log')->where('action', 'purge_all')->count())->toBe(0);                                              // rien d'inscrit tant que la purge n'est pas partie
});

it('état de la purge relayé, et le bouton n\'apparaît que pour le super-administrateur', function () {
    ($this->as)($this->super);
    $this->core->replies['GET /purge/status'] = [200, ['state' => 'done', 'segments' => 12, 'events' => 3, 'bytes' => 1048576, 'failed' => 0]];
    $this->getJson('/stockage/purge-etat')->assertOk()->assertJsonPath('segments', 12)->assertJsonPath('state', 'done');
    $this->core->down = true;
    $this->getJson('/stockage/purge-etat')->assertStatus(503);
    expect($this->get('/cameras')->assertOk()->getContent())->toContain('Tout purger maintenant')->toContain('purge_confirm');
    ($this->as)($this->ladmin);
    expect($this->get('/cameras')->assertOk()->getContent())->not->toContain('Tout purger maintenant');
});
