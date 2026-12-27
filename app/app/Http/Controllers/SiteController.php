<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraAccess;
use Carbon\CarbonImmutable;
use App\Support\CoreClient;
use App\Support\CoreUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Vue d'ensemble 3D : les caméras posées sur un plan du site, avec leur activité. Le placement est réservé aux administrateurs. */
class SiteController extends Controller
{
    public function page(Request $request)
    {
        return view('site', ['admin' => $request->user()->isAdmin(), 'tz' => config('nvr.timezone')]);
    }

    public function data(Request $request): JsonResponse
    {
        $ids = CameraAccess::visibleIds($request->user());
        $cams = Camera::whereIn('id', $ids)->orderBy('id')->get();
        $since = now('UTC')->subDay()->format('Y-m-d H:i:s');
        $last = DB::table('events')->whereIn('camera_id', $ids)->where('started_at', '>=', $since)->orderByDesc('id')->get(['id', 'camera_id', 'type', 'started_at', 'description', 'thumb_path'])->groupBy('camera_id');
        $counts = DB::table('events')->whereIn('camera_id', $ids)->where('started_at', '>=', $since)->selectRaw('camera_id, count(*) as n')->groupBy('camera_id')->pluck('n', 'camera_id');
        $rec = DB::table('segments')->whereIn('camera_id', $ids)->selectRaw('camera_id, max(end_at) as at')->groupBy('camera_id')->pluck('at', 'camera_id');
        $n = max(1, $cams->count());
        $out = $cams->values()->map(function (Camera $c, int $i) use ($last, $counts, $rec, $n) {
            $site = is_array($c->site) ? $c->site : null;
            $a = ($i / $n) * M_PI * 2 + 0.6;                                                   // disposition par défaut : en cercle, tournées vers le centre
            $e = $last[$c->id][0] ?? null;
            $r = $rec[$c->id] ?? null;

            return ['id' => $c->id, 'name' => $c->name, 'placed' => $site !== null, 'ptz' => $this->panTilt($c), 'pan0' => isset($site['pan0']) ? (float) $site['pan0'] : null, 'range' => (int) ($site['range'] ?? 360), 'rev' => (bool) ($site['rev'] ?? false),
                'x' => round((float) ($site['x'] ?? cos($a) * 0.8), 3), 'z' => round((float) ($site['z'] ?? sin($a) * 0.8), 3), 'rot' => (int) ($site['rot'] ?? (((int) round(rad2deg(atan2(-cos($a), sin($a)))) % 360) + 360) % 360),
                'events_24h' => (int) ($counts[$c->id] ?? 0),
                'recording' => $r !== null && CarbonImmutable::parse($r, 'UTC')->greaterThan(now('UTC')->subMinutes(3)),
                'last' => $e ? ['id' => $e->id, 'type' => $e->type, 'at' => CarbonImmutable::parse($e->started_at, 'UTC')->format('Y-m-d\TH:i:s\Z'), 'description' => $e->description, 'thumb' => (bool) $e->thumb_path] : null];
        })->all();

        return response()->json(['cameras' => $out])->header('Cache-Control', 'private, no-store');
    }

    public function place(Request $request, Camera $camera): JsonResponse
    {
        $d = $request->validate(['x' => ['required', 'numeric', 'between:-1,1'], 'z' => ['required', 'numeric', 'between:-1,1'], 'rot' => ['required', 'integer', 'between:0,359'],
            // pan0 : position PTZ (pan normalisé) correspondant à l'orientation `rot` ; range : amplitude totale du pan en degrés (pan −1 → +1). Servent à faire SUIVRE le PTZ au marqueur.
            'pan0' => ['nullable', 'numeric', 'between:-1,1'], 'range' => ['nullable', 'integer', 'between:90,720'], 'rev' => ['nullable', 'boolean']]);
        $old = is_array($camera->site) ? $camera->site : [];
        $site = ['x' => round((float) $d['x'], 3), 'z' => round((float) $d['z'], 3), 'rot' => (int) $d['rot']];
        $pan0 = array_key_exists('pan0', $d) && $d['pan0'] !== null ? round((float) $d['pan0'], 4) : ($old['pan0'] ?? null);
        if ($pan0 !== null) {
            $site['pan0'] = $pan0;
        }
        $site['range'] = (int) ($d['range'] ?? $old['range'] ?? 360);
        $site['rev'] = (bool) ($d['rev'] ?? $old['rev'] ?? false);
        $camera->forceFill(['site' => $site])->save();
        Audit::record('camera_placed', $request->user()->id, $request->user()->login, "caméra {$camera->id}");

        return response()->json(['ok' => true]);
    }

    /** La caméra sait-elle pivoter (pan/tilt) ? Lu une fois auprès de la caméra puis mémorisé ; un échec n'est mémorisé que brièvement. */
    private function panTilt(Camera $c): bool
    {
        $known = is_array($c->capabilities) ? ($c->capabilities['pan_tilt'] ?? null) : null;
        if ($known !== null) {
            return (bool) $known;
        }

        return (bool) Cache::remember('site.pt.'.$c->id, 600, function () use ($c) {
            try {
                [$code, $d] = app(CoreClient::class)->get("/ptz/{$c->id}/caps", 8);
            } catch (CoreUnavailable) {
                return false;
            }

            return $code === 200 && ($d['pan_tilt'] ?? false);
        });
    }

    /** Position PTZ actuelle (pan, tilt normalisés) des caméras visibles qui pivotent : lecture seule, droit « voir ». Mise en cache 1 s (plusieurs écrans = une seule lecture). */
    public function orientation(Request $request): JsonResponse
    {
        $out = [];
        foreach (Camera::whereIn('id', CameraAccess::visibleIds($request->user()))->orderBy('id')->get() as $c) {
            if (! $this->panTilt($c)) {
                continue;
            }
            $key = 'site.pos.'.$c->id;
            $pos = Cache::get($key);
            if ($pos === null) {
                try {
                    [$code, $d] = app(CoreClient::class)->get("/ptz/{$c->id}/position", 6);
                    $pos = $code === 200 && isset($d['pan']) ? ['pan' => round((float) $d['pan'], 4), 'tilt' => round((float) ($d['tilt'] ?? 0), 4), 'moving' => (bool) ($d['moving'] ?? false)] : false;
                } catch (CoreUnavailable) {
                    $pos = false;
                }
                Cache::put($key, $pos, $pos === false ? 15 : 1);            // une caméra qui ne répond pas est laissée tranquille 15 s
            }
            if ($pos !== false) {
                $out[$c->id] = $pos;
            }
        }

        return response()->json(['positions' => (object) $out])->header('Cache-Control', 'private, no-store');
    }
}
