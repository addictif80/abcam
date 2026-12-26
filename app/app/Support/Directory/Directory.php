<?php

namespace App\Support\Directory;

interface Directory
{
    public function enabled(): bool;

    /** @throws DirectoryRefused|DirectoryUnavailable */
    public function authenticate(string $login, string $password): Identity;

    /** Relit l'identité et les groupes SANS mot de passe (revalidation d'une session). null = n'existe plus ou n'a plus aucun groupe autorisé.
     * @throws DirectoryUnavailable */
    public function lookup(string $login): ?Identity;
}
