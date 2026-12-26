<?php

namespace App\Support;

/** Adresse d'un script statique AVEC la date de modification du fichier : après une mise à jour, le navigateur ne réutilise jamais un ancien script en cache. */
final class Assets
{
    public static function js(string $name): string
    {
        $f = public_path('js/'.basename($name));

        return '/js/'.basename($name).'?v='.(is_file($f) ? filemtime($f) : 0);
    }
}
