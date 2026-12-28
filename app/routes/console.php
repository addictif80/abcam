<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('nvr:sync-cameras')->everyMinute()->withoutOverlapping(5);
// Pas de ->runInBackground() : le planificateur tourne dans un service systemd « oneshot » dont tous les processus restants sont tués
// à la fin du service, ce qui interrompait la synchronisation avant qu'elle n'aboutisse.
Schedule::command('nvr:house-mode')->everyMinute()->withoutOverlapping(5);               // filet de sécurité : le service nvr-notifier suit aussi le planning
Schedule::command('nvr:push-cleanup')->dailyAt('04:10');
Schedule::command('nvr:stats-rollup')->everyTenMinutes()->withoutOverlapping(5);          // avant la purge de rétention : les cumuls survivent aux événements
Schedule::command('nvr:ai-tune')->hourly()->withoutOverlapping(10);                   // règle la sensibilité d'après les verdicts de l'IA (caméras où c'est activé)
Schedule::command('nvr:audit-purge')->dailyAt('04:20');                                      // journal d'audit au-delà de la durée de conservation (365 jours par défaut)
Schedule::command('nvr:invitations-purge')->dailyAt('04:15');                                // invitations terminées depuis plus de 90 jours : adresses et noms supprimés
Schedule::command('nvr:update-watch')->hourlyAt(40)->withoutOverlapping(5);                     // nouvelle version disponible, mise à jour annulée ou en échec
Schedule::command('nvr:offsite-watch')->hourlyAt(25)->withoutOverlapping(5);              // alerte les administrateurs : copie hors site absente, en retard ou en échec, intégrité compromise
