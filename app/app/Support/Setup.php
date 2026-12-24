<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/** État de l'assistant d'installation et jeton à usage unique (fichier écrit par install.sh). */
final class Setup
{
    public static function isDone(): bool
    {
        return Schema::hasTable('settings') && Settings::get('setup_done') === '1';
    }

    public static function checkToken(string $given): bool
    {
        $file = (string) config('nvr.setup_token_file');
        $expected = is_file($file) ? trim((string) file_get_contents($file)) : '';

        // Un jeton « brûlé » (zéros) ou trop court n'est jamais valide.
        return strlen($expected) >= 16 && trim($expected, '0') !== '' && strlen($given) >= 16 && hash_equals($expected, trim($given));
    }

    public static function burnToken(): void
    {
        $file = (string) config('nvr.setup_token_file');
        if (is_file($file)) {
            // Écrasé puis supprimé : le jeton ne doit pas survivre à l'installation.
            // Même si la suppression échoue (droits du dossier), le jeton est déjà inutilisable : jamais d'erreur 500 pour ça.
            @file_put_contents($file, str_repeat('0', 64));
            @unlink($file);
        }
    }
}
