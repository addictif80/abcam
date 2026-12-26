<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Plan de patrouille d'une caméra, tel qu'envoyé à nvr-core : seules les patrouilles actives, complètes et valides. */
final class PtzPlan
{
    public static function for(int $cameraId, bool $patrolsEnabled = true): array
    {
        $cam = DB::table('cameras')->where('id', $cameraId)->first(['ptz_resume_s', 'ptz_rest_after_s']);
        $rest = DB::table('ptz_presets')->where('camera_id', $cameraId)->where('is_rest', true)->value('token');
        $patrols = [];
        foreach ($patrolsEnabled ? DB::table('patrols')->where('camera_id', $cameraId)->where('enabled', true)->orderBy('id')->get() : [] as $p) {      // mode Maison/Absent : patrouille coupée
            $steps = DB::table('patrol_steps')->join('ptz_presets', 'ptz_presets.id', '=', 'patrol_steps.preset_id')
                ->where('patrol_steps.patrol_id', $p->id)->orderBy('patrol_steps.position')->get(['ptz_presets.token', 'patrol_steps.dwell_s']);
            $windows = DB::table('patrol_windows')->where('patrol_id', $p->id)->get();
            if ($steps->isEmpty() || $windows->isEmpty()) {
                continue;
            }
            $patrols[] = [
                'id' => $p->id, 'name' => $p->name, 'speed' => $p->speed !== null ? (float) $p->speed : null,
                'steps' => $steps->map(fn ($s) => ['token' => $s->token, 'dwell' => (int) $s->dwell_s])->all(),
                'windows' => $windows->map(fn ($w) => ['days' => array_map('intval', explode(',', $w->days)), 'start' => $w->start_time, 'end' => $w->end_time])->all(),
            ];
        }

        return ['tz' => (string) config('nvr.timezone'), 'rest_token' => $rest, 'resume_s' => (int) ($cam->ptz_resume_s ?? 60),
            'rest_after_s' => (int) ($cam->ptz_rest_after_s ?? 0), 'patrols' => $patrols];
    }
}
