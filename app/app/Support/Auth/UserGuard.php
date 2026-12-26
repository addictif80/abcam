<?php

namespace App\Support\Auth;

use App\Models\User;
use App\Support\Audit;
use App\Support\Directory\Directory;
use App\Support\Directory\DirectoryUnavailable;

/**
 * Un compte venant de l'annuaire n'est valable que tant que l'annuaire le dit : ses groupes sont relus au plus toutes les 2 minutes
 * (donc retrait d'accès effectif en moins de 5 minutes, sur la requête suivante). Rôle et e-mail suivent l'annuaire.
 * Annuaire injoignable : le dernier état connu est conservé 15 minutes au plus (jamais d'élargissement de droits), puis la session est refusée.
 */
final class UserGuard
{
    public const RECHECK = 120;
    public const GRACE = 900;

    public static function valid(User $u): bool
    {
        if ($u->isDisabled()) {
            return false;
        }
        if ($u->source !== 'ldap') {
            return true;
        }
        $last = $u->groups_checked_at ? strtotime((string) $u->groups_checked_at) : 0;
        if (now()->timestamp - $last < self::RECHECK) {
            return true;
        }
        $dir = app(Directory::class);
        if (! $dir->enabled()) {
            return false;                                     // LDAP désactivé : plus aucun compte LDAP ne passe
        }
        try {
            $id = $dir->lookup($u->login);
        } catch (DirectoryUnavailable $e) {
            Audit::record('ldap_unavailable', $u->id, $u->login, mb_substr($e->getMessage(), 0, 200));

            return now()->timestamp - $last < self::GRACE;
        }
        if ($id === null) {
            Audit::record('access_revoked', $u->id, $u->login, 'plus aucun groupe nvr_* dans l\'annuaire');
            Devices::revokeAll($u->id);

            return false;
        }
        $changed = $u->role !== $id->role;
        $u->forceFill(['role' => $id->role, 'email' => $id->email ?? $u->email, 'name' => $id->name, 'groups_checked_at' => now()])->save();
        if ($changed) {
            Audit::record('role_changed', $u->id, $u->login, "rôle : {$id->role}");
        }

        return true;
    }
}
