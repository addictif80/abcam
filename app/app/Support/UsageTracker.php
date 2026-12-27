<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Minutes de visionnage par personne, caméra et usage. Une minute compte une fois, quel que soit le nombre de requêtes (cache de 90 s). */
final class UsageTracker
{
    public static function hit(int $userId, int $cameraId, string $kind): void
    {
        if (! in_array($kind, ['live', 'playback'], true)) {
            return;
        }
        $minute = intdiv(now()->timestamp, 60);
        if (! Cache::add("usage:$kind:$userId:$cameraId:$minute", 1, 90)) {
            return;
        }
        $day = now((string) config('nvr.timezone'))->format('Y-m-d');
        $w = ['day' => $day, 'user_id' => $userId, 'camera_id' => $cameraId, 'kind' => $kind];
        if (! DB::table('usage_daily')->where($w)->increment('minutes')) {
            try {
                DB::table('usage_daily')->insert($w + ['minutes' => 1]);
            } catch (\Throwable) {
                DB::table('usage_daily')->where($w)->increment('minutes');          // course avec une autre requête de la même minute
            }
        }
    }
}
