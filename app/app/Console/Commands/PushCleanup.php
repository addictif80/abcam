<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Nettoyage quotidien : abonnements expirés ou en échec durable, journal de notifications de plus de 7 jours. */
class PushCleanup extends Command
{
    protected $signature = 'nvr:push-cleanup';

    protected $description = 'Supprime les abonnements push morts et le vieux journal de notifications';

    public function handle(): int
    {
        $now = now('UTC')->format('Y-m-d H:i:s');
        $dead = DB::table('push_subscriptions')->where(fn ($q) => $q->where('failures', '>=', 10)->orWhere('expires_at', '<', $now)
            ->orWhere(fn ($q2) => $q2->whereNotNull('last_success_at')->where('last_success_at', '<', now('UTC')->subDays(120)->format('Y-m-d H:i:s'))->where('failures', '>', 0)))->delete();
        $old = DB::table('notification_log')->where('created_at', '<', now('UTC')->subDays(7)->format('Y-m-d H:i:s'))->delete();
        $this->info("abonnements supprimés : $dead ; entrées de journal supprimées : $old");

        return self::SUCCESS;
    }
}
