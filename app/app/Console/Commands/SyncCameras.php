<?php

namespace App\Console\Commands;

use App\Support\CameraSync;
use Illuminate\Console\Command;

class SyncCameras extends Command
{
    protected $signature = 'nvr:sync-cameras';

    protected $description = 'Réconcilie les flux go2rtc avec les caméras en base (exécuté chaque minute : survit aux redémarrages)';

    public function handle(): int
    {
        $r = CameraSync::push();
        if (! $r['ok']) {
            $this->warn('Synchronisation impossible : '.$r['detail']);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
