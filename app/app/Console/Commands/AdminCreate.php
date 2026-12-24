<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Audit;
use App\Support\Totp;
use Illuminate\Console\Command;

class AdminCreate extends Command
{
    protected $signature = 'nvr:admin-create {login : identifiant (a-z, 0-9, . _ -)}';

    protected $description = 'Crée l\'administrateur local de secours (mot de passe Argon2id + TOTP obligatoire)';

    public function handle(): int
    {
        $login = mb_strtolower((string) $this->argument('login'));
        if (! preg_match('/^[a-z0-9._-]{3,64}$/', $login)) {
            $this->error('Identifiant invalide (3 à 64 caractères : a-z, 0-9, point, tiret, souligné).');

            return self::FAILURE;
        }
        if (User::where('login', $login)->exists()) {
            $this->error('Cet identifiant existe déjà.');

            return self::FAILURE;
        }
        $password = (string) $this->secret('Mot de passe (12 caractères minimum)');
        if (mb_strlen($password) < 12) {
            $this->error('Mot de passe trop court (12 caractères minimum).');

            return self::FAILURE;
        }
        if ($password !== (string) $this->secret('Confirmez le mot de passe')) {
            $this->error('Les mots de passe ne correspondent pas.');

            return self::FAILURE;
        }

        $user = User::create(['login' => $login, 'name' => $login, 'source' => 'local', 'role' => 'admin', 'password' => $password]);
        $secret = Totp::generateSecret();
        $user->setTotpSecret($secret);
        Audit::record('admin_created', $user->id, $login, 'ligne de commande');

        $this->info("Administrateur « $login » créé.");
        $this->line(\App\Support\QrText::render(Totp::uri($secret, $login)));
        $this->line('Ajoutez ce compte dans votre application d\'authentification (saisie manuelle ou lien) :');
        $this->line('  Clé    : '.$secret);
        $this->line('  Lien   : '.Totp::uri($secret, $login));
        $this->warn('Ces informations ne seront plus affichées.');

        return self::SUCCESS;
    }
}
