<?php

namespace App\Console\Commands;

use App\Support\Audit;
use App\Support\Push\Notifier;
use App\Support\Updates;
use Illuminate\Console\Command;

class UpdateWatch extends Command
{
    protected $signature = 'nvr:update-watch';

    protected $description = 'Alerte les administrateurs : nouvelle version disponible, mise à jour annulée ou en échec';

    public function handle(): int
    {
        foreach (Updates::alerts() as $key => $msg) {
            $isAvail = str_starts_with($key, 'avail-');
            if ((new Notifier)->alertAdmins($isAvail ? 'Nouvelle version' : 'Mise à jour', $msg, '/admin/mises-a-jour', 'update:'.$key, $isAvail ? 24 * 7 : 24 * 30) > 0) {
                Audit::record('update_alert', null, 'système', mb_substr($key, 0, 60));
            }
        }

        return self::SUCCESS;
    }
}
