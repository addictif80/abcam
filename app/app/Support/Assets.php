<?php

namespace App\Support;

/** Adresse d'un script statique AVEC la date de modification du fichier : après une mise à jour, le navigateur ne réutilise jamais un ancien script en cache. */
final class Assets
{
    public static function css(string $name): string
    {
        $f = public_path('css/'.basename($name));

        return '/css/'.basename($name).'?v='.(is_file($f) ? filemtime($f) : 0);
    }

    public static function js(string $name): string
    {
        // Sous-dossier autorisé (scenes/…), jamais de « .. » : le nom vient du code, pas de la requête, mais on ne fait confiance à rien.
        $name = preg_match('#^(?:[a-z0-9_-]+/)?[A-Za-z0-9_.-]+\.js$#', $name) === 1 && ! str_contains($name, '..') ? $name : basename($name);
        $f = public_path('js/'.$name);

        return '/js/'.$name.'?v='.(is_file($f) ? filemtime($f) : 0);
    }
}
