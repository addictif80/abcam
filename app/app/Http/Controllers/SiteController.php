<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

            return ['id' => $c->id, 'name' => $c->name, 'placed' => $site !== null,
                'x' => round((float) ($site['x'] ?? cos($a) * 0.8), 3), 'z' => round((float) ($site['z'] ?? sin($a) * 0.8), 3), 'rot' => (int) ($site['rot'] ?? (((int) round(rad2deg(atan2(-cos($a), sin($a)))) % 360) + 360) % 360),
                'events_24h' => (int) ($counts[$c->id] ?? 0),
                'recording' => $r !== null && CarbonImmutable::parse($r, 'UTC')->greaterThan(now('UTC')->subMinutes(3)),
                'last' => $e ? ['id' => $e->id, 'type' => $e->type, 'at' => CarbonImmutable::parse($e->started_at, 'UTC')->format('Y-m-d\TH:i:s\Z'), 'description' => $e->description, 'thumb' => (bool) $e->thumb_path] : null];
        })->all();

        return response()->json(['cameras' => $out])->header('Cache-Control', 'private, no-store');
    }

    public function place(Request $request, Camera $camera): JsonResponse
    {
        $d = $request->validate(['x' => ['required', 'numeric', 'between:-1,1'], 'z' => ['required', 'numeric', 'between:-1,1'], 'rot' => ['required', 'integer', 'between:0,359']]);
        $camera->forceFill(['site' => ['x' => round((float) $d['x'], 3), 'z' => round((float) $d['z'], 3), 'rot' => (int) $d['rot']]])->save();
        Audit::record('camera_placed', $request->user()->id, $request->user()->login, "caméra {$camera->id}");

        return response()->json(['ok' => true]);
    }
}
