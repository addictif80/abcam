<?php

namespace App\Support\Directory;

/** Ce que l'annuaire dit d'une personne : jamais de mot de passe ni de hachage. */
final class Identity
{
    /** @param list<string> $groups groupes nvr_* reconnus */
    public function __construct(
        public readonly string $login,
        public readonly string $dn,
        public readonly ?string $email,
        public readonly string $name,
        public readonly string $role,
        public readonly array $groups,
    ) {
    }
}
