<?php

namespace App\Console\Commands;

use App\Support\AiTuner;
use Illuminate\Console\Command;

class AiTune extends Command
{
    protected $signature = 'nvr:ai-tune';

    protected $description = 'Règle (ou propose) la sensibilité de détection d\'après les verdicts de l\'IA';

    public function handle(): int
    {
        $r = AiTuner::run();
        $this->info($r ? implode("\n", $r) : 'aucun changement');
        if ($r) {
            \App\Support\CameraSync::push();
        }

        return self::SUCCESS;
    }
}
