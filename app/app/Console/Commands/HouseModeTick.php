<?php

namespace App\Console\Commands;

use App\Support\CameraSync;
use App\Support\HouseMode;
use Illuminate\Console\Command;

class HouseModeTick extends Command
{
    protected $signature = 'nvr:house-mode';

    protected $description = 'Applique le planning Maison / Absent (mode automatique)';

    public function handle(): int
    {
        if (HouseMode::tick()) {
            CameraSync::push();
            $this->info('mode : '.HouseMode::current());
        }

        return self::SUCCESS;
    }
}
