<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraAccess;
use App\Support\CameraSync;
use App\Support\CoreClient;
use App\Support\CoreUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Patrouilles PTZ : exécutées par nvr-core ; ici, configuration et contrôle des droits (droit « ptz » sur la caméra). */
class PatrolController extends Controller
{
    public const MAX_PATROLS = 8;

    public function __construct(private readonly CoreClient $core)
    {
    }

    public function index(Request $request, Camera $camera): JsonResponse
    {
        $this->authorizePtz($request, $camera->id);
        $patrols = DB::table('patrols')->where('camera_id', $camera->id)->orderBy('name')->get()->map(fn ($p) => $this->present($p))->all();
        try {
            [$code, $status] = $this->core->get("/ptz/{$camera->id}/status");
        } catch (CoreUnavailable) {
            [$code, $status] = [503, ['mode' => 'unknown']];
        }

        return response()->json([
            'patrols' => $patrols, 'status' => $code === 200 ? $status : ['mode' => 'unknown'],
            'settings' => ['resume_s' => (int) $camera->ptz_resume_s, 'rest_after_s' => (int) $camera->ptz_rest_after_s],
        ]);
    }

    public function save(Request $request, Camera $camera): JsonResponse
    {
        $this->authorizePtz($request, $camera->id);
        $v = Validator::make($request->all(), [
            'id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'min:1', 'max:40', 'not_regex:/[<>\x00-\x1f]/'],
            'speed' => ['nullable', 'numeric', 'between:0.1,1'],
            'enabled' => ['boolean'],
            'steps' => ['required', 'array', 'min:1', 'max:16'],
            'steps.*.preset_id' => ['required', 'integer'],
            'steps.*.dwell_s' => ['required', 'integer', 'between:3,3600'],
            'windows' => ['required', 'array', 'min:1', 'max:7'],
            'windows.*.days' => ['required', 'array', 'min:1', 'max:7'],
            'windows.*.days.*' => ['integer', 'between:1,7', 'distinct'],
            'windows.*.start' => ['required', 'date_format:H:i'],
            'windows.*.end' => ['required', 'date_format:H:i', 'different:windows.*.start'],
        ]);
        $d = $v->validate();
        $own = DB::table('ptz_presets')->where('camera_id', $camera->id)->pluck('id')->all();
        foreach ($d['steps'] as $s) {
            abort_unless(in_array((int) $s['preset_id'], $own, true), 422, 'Une position choisie n\'appartient pas à cette caméra.');
        }
        $existing = ! empty($d['id']) ? DB::table('patrols')->where('id', $d['id'])->where('camera_id', $camera->id)->first() : null;
        abort_if(! empty($d['id']) && ! $existing, 404);
        abort_if(DB::table('patrols')->where('camera_id', $camera->id)->where('name', trim($d['name']))->where('id', '!=', $existing->id ?? 0)->exists(), 422, 'Une patrouille porte déjà ce nom.');
        abort_if(! $existing && DB::table('patrols')->where('camera_id', $camera->id)->count() >= self::MAX_PATROLS, 422, 'Nombre maximal de patrouilles atteint ('.self::MAX_PATROLS.').');

        $id = DB::transaction(function () use ($camera, $d, $existing) {
            $row = ['camera_id' => $camera->id, 'name' => trim($d['name']), 'speed' => $d['speed'] ?? null, 'enabled' => $d['enabled'] ?? true, 'updated_at' => now()];
            if ($existing) {
                DB::table('patrols')->where('id', $existing->id)->update($row);
                DB::table('patrol_steps')->where('patrol_id', $existing->id)->delete();
                DB::table('patrol_windows')->where('patrol_id', $existing->id)->delete();
                $id = $existing->id;
            } else {
                $id = DB::table('patrols')->insertGetId($row + ['created_at' => now()]);
            }
            foreach (array_values($d['steps']) as $i => $s) {
                DB::table('patrol_steps')->insert(['patrol_id' => $id, 'preset_id' => (int) $s['preset_id'], 'position' => $i, 'dwell_s' => (int) $s['dwell_s']]);
            }
            foreach ($d['windows'] as $w) {
                $days = collect($w['days'])->map(fn ($x) => (int) $x)->unique()->sort()->values()->implode(',');
                DB::table('patrol_windows')->insert(['patrol_id' => $id, 'days' => $days, 'start_time' => $w['start'], 'end_time' => $w['end']]);
            }

            return $id;
        });
        Audit::record('patrol_saved', $request->user()->id, $request->user()->login, "caméra {$camera->id} : ".trim($d['name']));
        CameraSync::push($this->core);

        return response()->json(['id' => $id], $existing ? 200 : 201);
    }

    public function toggle(Request $request, int $patrol): JsonResponse
    {
        $p = DB::table('patrols')->where('id', $patrol)->first() ?? abort(404);
        $this->authorizePtz($request, $p->camera_id);
        $d = $request->validate(['enabled' => ['required', 'boolean']]);
        DB::table('patrols')->where('id', $p->id)->update(['enabled' => $d['enabled'], 'updated_at' => now()]);
        Audit::record('patrol_toggled', $request->user()->id, $request->user()->login, "{$p->name} : ".($d['enabled'] ? 'activée' : 'désactivée'));
        CameraSync::push($this->core);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, int $patrol): JsonResponse
    {
        $p = DB::table('patrols')->where('id', $patrol)->first() ?? abort(404);
        $this->authorizePtz($request, $p->camera_id);
        DB::table('patrols')->where('id', $p->id)->delete();
        Audit::record('patrol_deleted', $request->user()->id, $request->user()->login, "caméra {$p->camera_id} : {$p->name}");
        CameraSync::push($this->core);

        return response()->json(['ok' => true]);
    }

    public function settings(Request $request, Camera $camera): JsonResponse
    {
        $this->authorizePtz($request, $camera->id);
        $d = $request->validate(['resume_s' => ['required', 'integer', 'between:10,3600'], 'rest_after_s' => ['required', 'integer', 'between:0,86400']]);
        $camera->forceFill(['ptz_resume_s' => $d['resume_s'], 'ptz_rest_after_s' => $d['rest_after_s']])->save();
        CameraSync::push($this->core);

        return response()->json(['ok' => true]);
    }

    private function authorizePtz(Request $request, int $cameraId): void
    {
        abort_unless(CameraAccess::can($request->user(), $cameraId, 'ptz'), 403);
    }

    private function present(object $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'speed' => $p->speed !== null ? (float) $p->speed : null, 'enabled' => (bool) $p->enabled,
            'steps' => DB::table('patrol_steps')->where('patrol_id', $p->id)->orderBy('position')->get(['preset_id', 'dwell_s'])->map(fn ($s) => ['preset_id' => (int) $s->preset_id, 'dwell_s' => (int) $s->dwell_s])->all(),
            'windows' => DB::table('patrol_windows')->where('patrol_id', $p->id)->get()->map(fn ($w) => ['days' => array_map('intval', explode(',', $w->days)), 'start' => $w->start_time, 'end' => $w->end_time])->all(),
        ];
    }
}
