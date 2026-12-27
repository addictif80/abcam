<?php

namespace App\Console\Commands;

use App\Support\Audit;
use App\Support\BackupStatus;
use App\Support\Push\Notifier;
use Illuminate\Console\Command;

class BackupWatch extends Command
{
    protected $signature = 'nvr:backup-watch';

    protected $description = 'Alerte les administrateurs si la sauvegarde ou l\'intégrité des enregistrements pose problème';

    public function handle(): int
    {
        $alerts = BackupStatus::alerts(BackupStatus::read());
        foreach ($alerts as $a) {
            $integrity = str_starts_with($a, 'INTÉGRITÉ');
            $sent = (new Notifier)->alertAdmins($integrity ? 'Intégrité des enregistrements' : 'Sauvegarde hors site', ucfirst($a), '/admin/sauvegarde', $a, $integrity ? 6 : 24);
            if ($sent > 0) {
                Audit::record('backup_alert', null, 'système', $a);
            }
        }
        $this->info($alerts ? implode("\n", $alerts) : 'tout va bien');

        return self::SUCCESS;
    }
}
