<?php

namespace App\Console\Commands;

use App\Support\Invitations;
use Illuminate\Console\Command;

class InvitationsPurge extends Command
{
    protected $signature = 'nvr:invitations-purge';

    protected $description = 'Supprime les invitations terminées depuis plus de 90 jours';

    public function handle(): int
    {
        $this->info(Invitations::purge().' invitation(s) supprimée(s)');

        return self::SUCCESS;
    }
}
