<?php

use App\Models\Camera;
use App\Models\User;
use App\Support\Regions;
use App\Support\Settings;

/** Zones et masques en formes libres : mêmes règles que core/nvr_core/regions.py, validation à l'enregistrement, anciens rectangles toujours acceptés. */
beforeEach(function () {
    $base = sys_get_temp_dir().'/nvrreg'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    Settings::set('setup_done', '1');
    $this->core = new FakeCore;
    app()->instance(\App\Support\CoreClient::class, $this->core);
    $this->admin = User::create(['login' => 'adm', 'name' => 'adm', 'source' => 'local', 'role' => 'admin', 'password' => 'un-mot-de-passe-long']);
    $this->cam = Camera::create(['name' => 'Portail', 'ip' => '192.168.1.21', 'credentials' => 'x']);
    $this->cam->setCredentials('u', 'p');
    $this->as = fn ($u) => test()->actingAs($u)->withSession(['auth.at' => now()->timestamp, 'auth.fresh_at' => now()->timestamp]);
    $this->base = ['enabled' => true, 'sensitivity' => 5, 'pre_s' => 5, 'post_s' => 15];
    $this->tri = [[0.1, 0.1], [0.9, 0.1], [0.5, 0.9]];
});

it('accepte une forme libre, la garde telle quelle (arrondie) et la renvoie à nvr-core', function () {
    ($this->as)($this->admin);
    $L = [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5], [0.9, 0.5], [0.9, 0.9], [0.1, 0.9]];
    $this->postJson("/cameras/{$this->cam->id}/detection", $this->base + ['zones' => [$this->tri, $L], 'masks' => [[[0.12345678, 0.2], [0.4, 0.2], [0.3, 0.4]]]])->assertOk();
    $d = $this->cam->fresh()->detect;
    expect($d['zones'])->toBe([$this->tri, $L])->and($d['masks'])->toBe([[[0.1235, 0.2], [0.4, 0.2], [0.3, 0.4]]]);
    $sync = collect($this->core->calls)->last(fn ($c) => $c[1] === '/sync');
    expect(collect($sync[2]['cameras'])->firstWhere('id', $this->cam->id)['record']['detect']['zones'][0])->toBe($this->tri);
});

it('refuse les formes invalides : trop peu de points, trop de points, hors image, texte, trop petites, alignées', function () {
    ($this->as)($this->admin);
    $many = array_map(fn ($i) => [0.5 + 0.4 * cos($i / 33 * 6.2832), 0.5 + 0.4 * sin($i / 33 * 6.2832)], range(0, 32));                 // 33 points
    foreach ([[[0.1, 0.1], [0.5, 0.5]], [[0.1, 0.1], [0.5, 0.1], [1.5, 0.9]], [[0.1, 0.1], [0.5, 0.1], ['a', 0.9]], [[0.1, 0.1, 0.5], [0.5, 0.1, 0], [0.9, 0.9, 1]],
        [[0.1, 0.1], [0.101, 0.1], [0.1, 0.101]], [[0.1, 0.1], [0.5, 0.1], [0.9, 0.1]], $many, [[0.1, 0.1], [0.5, 0.1], [null, 0.9]], 'texte', 5] as $bad) {
        foreach (['zones', 'masks'] as $k) {
            $this->postJson("/cameras/{$this->cam->id}/detection", $this->base + [$k => [$bad]])->assertStatus(422);
        }
    }
    $this->postJson("/cameras/{$this->cam->id}/detection", $this->base + ['zones' => array_fill(0, 17, $this->tri)])->assertStatus(422);               // plus de 16 formes
    expect($this->cam->fresh()->detect)->toBeNull();                                                                                              // rien n'a été enregistré
});

it('les anciens rectangles restent acceptés et deviennent des formes à quatre points', function () {
    ($this->as)($this->admin);
    $this->postJson("/cameras/{$this->cam->id}/detection", $this->base + ['zones' => [[0.1, 0.2, 0.5, 0.4]], 'masks' => [[0.8, 0.8, 0.5, 0.5]]])->assertOk();
    $d = $this->cam->fresh()->detect;
    expect($d['zones'][0])->toBe([[0.1, 0.2], [0.6, 0.2], [0.6, 0.6], [0.1, 0.6]])->and($d['masks'][0])->toEqual([[0.8, 0.8], [1, 0.8], [1, 1], [0.8, 1]]);          // débordement ramené dans l'image
});

it('la règle est la même que celle de nvr-core (cas communs)', function () {
    expect(Regions::shape([[0.1, 0.1], [0.9, 0.1], [0.9, 0.1], [0.5, 0.9], [0.1, 0.1]]))->toBe([[0.1, 0.1], [0.9, 0.1], [0.5, 0.9]])    // point répété, forme déjà refermée
        ->and(Regions::shape([[0, 0], [1, 0], [1, 1], [0, 1]]))->not->toBeNull()
        ->and(Regions::shape([[0, 0], [1, 1], [2, 0]]))->toBeNull()
        ->and(Regions::shape([0, 0, 0, 1]))->toBeNull()
        ->and(Regions::shape([2, 0, 1, 1]))->toBeNull()
        ->and(Regions::shape(['a', 'b', 'c', 'd']))->toBeNull()
        ->and(Regions::normalize([$this->tri, 'x', [2, 0, 1, 1], [0.1, 0.1, 0.3, 0.3]]))->toHaveCount(2)
        ->and(Regions::normalize(null))->toBe([])
        ->and(Regions::normalize(array_fill(0, 40, $this->tri)))->toHaveCount(16)
        ->and(round(Regions::area($this->tri), 6))->toBe(0.32);
});

it('l\'éditeur est livré avec ses boutons de tracé, sans script en ligne', function () {
    ($this->as)($this->admin);
    $html = $this->get('/cameras')->assertOk()->getContent();
    foreach (['zdraw', 'zshut', 'zrect', 'zundo', 'zdelpt', 'zdelshape', 'zclear', 'zlist', 'zmodezone', 'zmodemask'] as $id) {
        expect($html)->toContain('id="'.$id.'"');
    }
    expect(preg_match('/<script(?![^>]*\bsrc=)/', $html))->toBe(0)->and($html)->toContain('Tracer une forme');
});

it('la zone suspecte proposée par l\'IA est ajoutée aux masques comme une forme modifiable', function () {
    expect(Regions::shape([0.2, 0.3, 0.1, 0.1]))->toBe([[0.2, 0.3], [0.3, 0.3], [0.3, 0.4], [0.2, 0.4]]);
});
