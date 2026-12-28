<?php

namespace App\Console\Commands;

use App\Support\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditPurge extends Command
{
    protected $signature = 'nvr:audit-purge';

    protected $description = 'Supprime les lignes du journal d\'audit plus anciennes que la durée de conservation (365 jours par défaut, réglage audit_retention_days, minimum 30)';

    public const DEFAULT_DAYS = 365;

    public const MIN_DAYS = 30;

    public function handle(): int
    {
        $this->info(self::purge().' ligne(s) du journal d\'audit supprimée(s)');

        return self::SUCCESS;
    }

    public static function days(): int
    {
        $d = (int) (Settings::get('audit_retention_days') ?: self::DEFAULT_DAYS);

        return max(self::MIN_DAYS, min(3650, $d));          // jamais moins de 30 jours : le journal sert à comprendre un incident
    }

    public static function purge(): int
    {
        $n = 0;
        $cut = now()->subDays(self::days())->utc()->format('Y-m-d H:i:s');
        do {                                                    // par lots : pas de verrou long sur une grosse table
            $k = DB::table('audit_log')->where('created_at', '<', $cut)->limit(5000)->delete();
            $n += $k;
        } while ($k === 5000);

        return $n;
    }
}
