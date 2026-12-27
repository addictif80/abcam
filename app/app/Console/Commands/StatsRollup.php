<?php

namespace App\Console\Commands;

use App\Support\StatsRollup as Rollup;
use Illuminate\Console\Command;

class StatsRollup extends Command
{
    protected $signature = 'nvr:stats-rollup {--backfill : première exécution : part du plus ancien événement}';

    protected $description = 'Agrège les événements en cumuls quotidiens (conservés au-delà de la rétention)';

    public function handle(): int
    {
        $r = Rollup::run((bool) $this->option('backfill'));
        $this->info("jours recalculés : {$r['days']} ; lignes : {$r['rows']}");

        return self::SUCCESS;
    }
}
