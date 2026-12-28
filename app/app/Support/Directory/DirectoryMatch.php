<?php

namespace App\Support\Directory;

/** Compte retrouvé dans l'annuaire par son adresse e-mail. `authorized` : appartient à au moins un groupe NVR (sinon il ne pourrait pas se connecter). */
final class DirectoryMatch
{
    public function __construct(
        public readonly string $login,
        public readonly string $name,
        public readonly string $email,
        public readonly bool $authorized,
        public readonly ?string $role,
    ) {
    }
}
