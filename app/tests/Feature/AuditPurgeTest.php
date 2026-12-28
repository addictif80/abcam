<?php

use App\Console\Commands\AuditPurge;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $base = sys_get_temp_dir().'/nvraud'.bin2hex(random_bytes(4));
    mkdir($base);
    config(['nvr.key_dir' => $base.'/keys']);
    \App\Support\Crypto::fromConfig()->ensureKey();
    DB::table('audit_log')->delete();
});

it('supprime ce qui dépasse la durée, garde le reste, et ne descend jamais sous 30 jours', function () {
    $row = fn ($d) => ['action' => 'x', 'created_at' => now()->subDays($d)->utc()->format('Y-m-d H:i:s')];
    DB::table('audit_log')->insert([$row(400), $row(366), $row(364), $row(1)]);
    expect(AuditPurge::purge())->toBe(2)->and(DB::table('audit_log')->count())->toBe(2);
    Settings::set('audit_retention_days', '5');                                    // trop court : ramené à 30
    expect(AuditPurge::days())->toBe(30);
    DB::table('audit_log')->insert([$row(40), $row(20)]);
    expect(AuditPurge::purge())->toBe(2)->and(DB::table('audit_log')->count())->toBe(2);          // les lignes de 364 et 40 jours dépassent 30 jours
    Settings::set('audit_retention_days', '999999');
    expect(AuditPurge::days())->toBe(3650);
});

it('la tâche est planifiée', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('nvr:audit-purge')->assertSuccessful();
});
