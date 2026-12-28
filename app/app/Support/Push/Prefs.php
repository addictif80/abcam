<?php

namespace App\Support\Push;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Préférences de notification d'une personne (valeurs par défaut : tout, tout le temps). */
final class Prefs
{
    public const TYPES = ['motion' => 'Mouvement', 'person' => 'Personne', 'vehicle' => 'Véhicule', 'animal' => 'Animal', 'package' => 'Colis'];

    /** @return array{enabled:bool,quiet_start:?string,quiet_end:?string,paused_until:?string,with_image:bool,hide_names:bool,rules:array<int,list<string>>} */
    public static function for(User|int $u): array
    {
        $id = $u instanceof User ? $u->id : $u;
        $r = DB::table('notification_prefs')->where('user_id', $id)->first();
        $rules = $r && $r->rules ? (json_decode($r->rules, true) ?: []) : [];

        return ['enabled' => $r ? (bool) $r->enabled : true, 'quiet_start' => $r->quiet_start ?? null, 'quiet_end' => $r->quiet_end ?? null, 'paused_until' => $r->paused_until ?? null,
            'with_image' => $r ? (bool) $r->with_image : false, 'hide_names' => $r ? (bool) ($r->hide_names ?? false) : false, 'rules' => $rules];
    }

    /** Les types notifiés pour une caméra (absent = tous). @return list<string> */
    public static function typesFor(array $prefs, int $cameraId): array
    {
        $t = $prefs['rules'][$cameraId] ?? $prefs['rules'][(string) $cameraId] ?? null;

        return is_array($t) ? array_values(array_intersect($t, array_keys(self::TYPES))) : array_keys(self::TYPES);
    }

    /** Heures calmes : plage locale « 22:00 → 07:00 » (traverse minuit si le début est après la fin). */
    public static function inQuiet(?string $start, ?string $end, CarbonImmutable $localNow): bool
    {
        if (! $start || ! $end || $start === $end) {
            return false;
        }
        $m = $localNow->hour * 60 + $localNow->minute;
        $s = (int) substr($start, 0, 2) * 60 + (int) substr($start, 3, 2);
        $e = (int) substr($end, 0, 2) * 60 + (int) substr($end, 3, 2);

        return $s < $e ? ($m >= $s && $m < $e) : ($m >= $s || $m < $e);
    }
}
