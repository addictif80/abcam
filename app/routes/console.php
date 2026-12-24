<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('nvr:sync-cameras')->everyMinute()->withoutOverlapping(5);
// Pas de ->runInBackground() : le planificateur tourne dans un service systemd « oneshot » dont tous les processus restants sont tués
// à la fin du service, ce qui interrompait la synchronisation avant qu'elle n'aboutisse.
