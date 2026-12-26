<?php

namespace App\Console\Commands;

use App\Support\CameraSync;
use App\Support\HouseMode;
use App\Support\Push\Notifier;
use Illuminate\Console\Command;

/** Service `nvr-notifier` : transforme les nouveaux événements en notifications (envoi via la file), clôt les fenêtres anti-rafale et suit le planning Maison / Absent. */
class NotifierRun extends Command
{
    protected $signature = 'nvr:notifier {--once : un seul passage} {--max-time=3600 : durée maximale en secondes (systemd relance le service)}';

    protected $description = 'Notifications push des événements détectés';

    public function handle(Notifier $notifier): int
    {
        $end = time() + (int) $this->option('max-time');
        $lastTick = 0;
        do {
            $notifier->flushSummaries();                                      // d'abord les résumés échus, puis les nouveaux événements
            $notifier->pump();
            if (time() - $lastTick >= 20) {                                   // planning Maison / Absent
                $lastTick = time();
                if (HouseMode::tick()) {
                    CameraSync::push();
                }
            }
            if ($this->option('once')) {
                break;
            }
            sleep(2);
        } while (time() < $end);

        return self::SUCCESS;
    }
}
