<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Verrouillage d'un ÉVÉNEMENT : l'événement, son image, sa vignette, son clip ET les segments de sa relecture ne sont plus jamais purgés (et partent hors site dès le verrouillage).
 * Une seule définition pour les deux chemins : le bouton « Verrouiller » d'un événement et la conservation d'une plage dans la relecture (qui verrouille les événements qu'elle contient).
 * À appeler dans une transaction.
 */
final class EventLock
{
    /** Marge autour de l'événement : la caméra garde `pre_roll_s` avant et `post_roll_s` après, et un segment dure jusqu'à une minute. */
    private const MARGIN_S = 65;

    /** @param object $e ligne de `events` (camera_id, started_at, ended_at, chemins des fichiers) */
    public static function set(object $e, bool $locked): void
    {
        $cam = DB::table('cameras')->where('id', $e->camera_id)->first(['pre_roll_s', 'post_roll_s']);
        $from = CarbonImmutable::parse($e->started_at, 'UTC')->subSeconds((int) ($cam->pre_roll_s ?? 5) + self::MARGIN_S)->format('Y-m-d H:i:s.v');
        $to = CarbonImmutable::parse($e->ended_at ?? $e->started_at, 'UTC')->addSeconds((int) ($cam->post_roll_s ?? 15) + self::MARGIN_S)->format('Y-m-d H:i:s.v');
        DB::table('events')->where('id', $e->id)->update(['locked' => $locked]);
        if ($locked) {
            DB::table('segments')->where('camera_id', $e->camera_id)->where('start_at', '<', $to)->where('end_at', '>', $from)->update(['locked' => true]);
            Offsite::enqueueEvent($e);                                                      // copie hors site : l'événement et sa relecture partent dès le verrouillage
            Offsite::enqueueSegments($e->camera_id, $from, $to);

            return;
        }
        // On ne déverrouille que les segments qu'aucun AUTRE événement verrouillé ne couvre.
        $keep = DB::table('events')->where('camera_id', $e->camera_id)->where('locked', true)->where('id', '!=', $e->id)->get(['started_at', 'ended_at']);
        $ids = DB::table('segments')->where('camera_id', $e->camera_id)->where('start_at', '<', $to)->where('end_at', '>', $from)->where('locked', true)->get(['id', 'start_at', 'end_at']);
        foreach ($ids as $s) {
            $covered = $keep->contains(fn ($o) => $s->start_at < CarbonImmutable::parse($o->ended_at ?? $o->started_at, 'UTC')->addSeconds(90)->format('Y-m-d H:i:s.v')
                && $s->end_at > CarbonImmutable::parse($o->started_at, 'UTC')->subSeconds(70)->format('Y-m-d H:i:s.v'));
            if (! $covered) {
                DB::table('segments')->where('id', $s->id)->update(['locked' => false]);
            }
        }
    }
}
