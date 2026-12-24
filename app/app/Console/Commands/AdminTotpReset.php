<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Audit;
use App\Support\Totp;
use Illuminate\Console\Command;

class AdminTotpReset extends Command
{
    protected $signature = 'nvr:admin-totp-reset {login}';

    protected $description = 'Régénère le TOTP d\'un compte local (téléphone perdu). Réservé à la ligne de commande.';

    public function handle(): int
    {
        $user = User::where('login', mb_strtolower((string) $this->argument('login')))->where('source', 'local')->first();
        if (! $user) {
            $this->error('Compte local introuvable.');

            return self::FAILURE;
        }
        $secret = Totp::generateSecret();
        $user->setTotpSecret($secret);
        Audit::record('totp_reset', $user->id, $user->login, 'ligne de commande');
        $this->info('Nouveau TOTP pour « '.$user->login.' ».');
        $this->line(\App\Support\QrText::render(Totp::uri($secret, $user->login)));
        $this->line('  Clé  : '.$secret);
        $this->line('  Lien : '.Totp::uri($secret, $user->login));

        return self::SUCCESS;
    }
}
