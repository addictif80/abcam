<?php

namespace App\Console\Commands;

use App\Support\Audit;
use App\Support\Offsite;
use App\Support\Push\Notifier;
use Illuminate\Console\Command;

class OffsiteWatch extends Command
{
    protected $signature = 'nvr:offsite-watch';

    protected $description = 'Alerte les administrateurs si la copie hors site ou l\'intégrité des enregistrements pose problème';

    public function handle(): int
    {
        $alerts = Offsite::alerts();
        foreach ($alerts as $a) {
            $integrity = str_starts_with($a, 'INTÉGRITÉ');
            $sent = (new Notifier)->alertAdmins($integrity ? 'Intégrité des enregistrements' : 'Copie hors site', ucfirst($a), '/admin/sauvegarde', $a, $integrity ? 6 : 24);
            if ($sent > 0) {
                Audit::record('offsite_alert', null, 'système', $a);
            }
        }
        $this->info($alerts ? implode("\n", $alerts) : 'tout va bien');

        return self::SUCCESS;
    }
}
