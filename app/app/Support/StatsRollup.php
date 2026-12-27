<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Agrège les événements en cumuls quotidiens (`stats_daily`) AVANT que la purge de rétention ne les supprime.
 * Seuls les jours ENTIÈREMENT couverts par la rétention sont recalculés ; un jour plus ancien est figé (ses événements ont peut-être déjà été purgés :
 * le recalculer le fausserait). Idempotent : peut être relancé à volonté.
 */
final class StatsRollup
{
    public const KEEP_DAYS = 400;

    /** @return array{days:int,rows:int} */
    public static function run(bool $backfill = false): array
    {
        $tz = (string) config('nvr.timezone');
        $retention = max(1, (int) Settings::get('retention_days', '7'));
        $today = CarbonImmutable::now($tz)->startOfDay();
        // Premier jour recalculable : celui dont le début est encore couvert par la rétention.
        $first = $today->subDays($retention - 1);
        $oldest = DB::table('events')->min('started_at');
        $backfill = $backfill && ! DB::table('stats_daily')->exists();          // jamais sur un historique existant : il ne serait pas reconstructible (événements purgés, seuls restent ceux verrouillés)
        if ($backfill && $oldest) {
            // Première exécution : on part du plus ancien événement, en laissant de côté son jour s'il est incomplet (il commence avant le premier événement conservé).
            $o = CarbonImmutable::parse($oldest, 'UTC')->setTimezone($tz);
            $first = $o->startOfDay()->addDay();
        } elseif ($retention > 1 && $oldest) {
            $o = CarbonImmutable::parse($oldest, 'UTC')->setTimezone($tz)->startOfDay();
            if ($o->greaterThan($first)) {
                $first = $o;                                       // le système est récent : pas de jour avant le premier événement
            }
        }
        if ($first->greaterThan($today)) {
            return ['days' => 0, 'rows' => 0];
        }
        $from = $first->utc()->format('Y-m-d H:i:s');
        $acc = [];
        foreach (DB::table('events')->where('started_at', '>=', $from)->orderBy('id')->get(['camera_id', 'type', 'started_at', 'ended_at', 'confidence', 'ai_status']) as $e) {
            $s = CarbonImmutable::parse($e->started_at, 'UTC')->setTimezone($tz);
            $k = $s->format('Y-m-d').'|'.$e->camera_id.'|'.$e->type.'|'.$s->hour;
            $a = &$acc[$k];
            $a ??= ['events' => 0, 'duration_s' => 0, 'conf_sum' => 0, 'ai_done' => 0, 'ai_none' => 0, 'ai_failed' => 0];
            $a['events']++;
            $a['duration_s'] += $e->ended_at ? max(0, (int) CarbonImmutable::parse($e->ended_at, 'UTC')->diffInSeconds(CarbonImmutable::parse($e->started_at, 'UTC'), true)) : 0;
            $a['conf_sum'] += (int) $e->confidence;
            if ($e->ai_status === 'done') {
                $a['ai_done']++;
            } elseif ($e->ai_status === 'none') {
                $a['ai_none']++;
            } elseif ($e->ai_status === 'failed') {
                $a['ai_failed']++;
            }
            unset($a);
        }
        $rows = [];
        foreach ($acc as $k => $v) {
            [$day, $cam, $type, $hour] = explode('|', $k);
            $rows[] = ['day' => $day, 'camera_id' => (int) $cam, 'type' => $type, 'hour' => (int) $hour] + $v;
        }
        DB::transaction(function () use ($first, $tz, $rows) {
            DB::table('stats_daily')->where('day', '>=', $first->format('Y-m-d'))->delete();
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('stats_daily')->insert($chunk);
            }
            DB::table('stats_daily')->where('day', '<', CarbonImmutable::now($tz)->subDays(self::KEEP_DAYS)->format('Y-m-d'))->delete();
            DB::table('usage_daily')->where('day', '<', CarbonImmutable::now($tz)->subDays(self::KEEP_DAYS)->format('Y-m-d'))->delete();
        });

        return ['days' => (int) $first->diffInDays($today) + 1, 'rows' => count($rows)];
    }
}
