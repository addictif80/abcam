<?php

namespace App\Support;

use App\Models\Camera;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Source unique de vérité des droits par caméra : refus par défaut. */
final class CameraAccess
{
    public static function can(?User $user, int $cameraId, string $ability = 'view'): bool
    {
        if (! $user || $user->isDisabled() || ! in_array($ability, ['view', 'ptz', 'export'], true)) {
            return false;
        }
        $cam = Camera::find($cameraId);
        if (! $cam || ! $cam->enabled) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        if (! in_array($user->role, ['user', 'viewer'], true)) {
            return false;
        }
        // Un « viewer » ne pilote ni n'exporte jamais, quoi que contienne la table.
        if ($user->role === 'viewer' && $ability !== 'view') {
            return false;
        }

        return DB::table('camera_user')->where('camera_id', $cameraId)->where('user_id', $user->id)
            ->where('can_'.$ability, true)->exists();
    }

    /** @return list<int> identifiants des caméras visibles par l'utilisateur */
    public static function visibleIds(User $user): array
    {
        $q = Camera::query()->where('enabled', true);
        if (! $user->isAdmin()) {
            $q->whereIn('id', DB::table('camera_user')->where('user_id', $user->id)->where('can_view', true)->select('camera_id'));
        }

        return $q->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }
}
