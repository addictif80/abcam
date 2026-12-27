<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\CameraAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Relecture : liste des segments (droit « voir » requis) et service des fichiers par X-Accel-Redirect (hors webroot). */
class PlaybackController extends Controller
{
    private const MAX_RANGE_HOURS = 48;

    public function page(Request $request)
    {
        $ids = CameraAccess::visibleIds($request->user());
        $cams = Camera::whereIn('id', $ids)->orderBy('id')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values();

        return view('playback', ['cameras' => $cams, 'tz' => config('nvr.timezone')]);
    }

    /** Jours (locaux) ayant des enregistrements, pour le calendrier. */
    public function days(Request $request, Camera $camera): JsonResponse
    {
        abort_unless(CameraAccess::can($request->user(), $camera->id, 'view'), 403);
        $d = $request->validate(['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $tz = config('nvr.timezone');
        $first = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $d['month'].'-01 00:00:00', $tz);
        $days = [];
        for ($day = $first; $day->month === $first->month; $day = $day->addDay()) {
            $from = $day->utc()->format('Y-m-d H:i:s');
            $to = $day->addDay()->utc()->format('Y-m-d H:i:s');
            if (DB::table('segments')->where('camera_id', $camera->id)->where('start_at', '<', $to)->where('end_at', '>', $from)->exists()) {
                $days[] = $day->format('Y-m-d');
            }
        }

        return response()->json(['days' => $days]);
    }

    public function range(Request $request, Camera $camera): JsonResponse
    {
        abort_unless(CameraAccess::can($request->user(), $camera->id, 'view'), 403);
        $d = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after:from']]);
        $from = CarbonImmutable::parse($d['from'])->utc();
        $to = CarbonImmutable::parse($d['to'])->utc();
        abort_if($from->diffInHours($to) > self::MAX_RANGE_HOURS, 422, 'Plage trop étendue (48 h maximum).');
        $rows = DB::table('segments')->where('camera_id', $camera->id)
            ->where('start_at', '<', $to->format('Y-m-d H:i:s'))->where('end_at', '>', $from->format('Y-m-d H:i:s'))
            ->orderBy('start_at')->limit(4000)->get(['id', 'start_at', 'end_at', 'locked', 'has_audio']);
        $f = $from->format('Y-m-d H:i:s.v');
        $t = $to->format('Y-m-d H:i:s.v');
        $events = DB::table('events')->where('camera_id', $camera->id)->where('started_at', '<', $t)->whereRaw('COALESCE(ended_at, started_at) > ?', [$f])
            ->orderBy('started_at')->limit(2000)->get(['id', 'started_at', 'ended_at', 'type', 'confidence', 'locked', 'thumb_path', 'bbox']);
        $marks = DB::table('bookmarks')->where('camera_id', $camera->id)->where('at', '>=', $f)->where('at', '<', $t)->orderBy('at')->limit(500)->get(['id', 'at', 'label', 'user_id']);
        $me = $request->user();

        return response()->json([
            'segments' => $rows->map(fn ($r) => [
                'id' => $r->id, 'start' => $this->iso($r->start_at), 'end' => $this->iso($r->end_at), 'locked' => (bool) $r->locked, 'audio' => (bool) $r->has_audio,
            ])->all(),
            'events' => $events->map(fn ($e) => [
                'id' => $e->id, 'start' => $this->iso($e->started_at), 'end' => $this->iso($e->ended_at ?? $e->started_at), 'type' => $e->type, 'confidence' => $e->confidence,
                'locked' => (bool) $e->locked, 'has_thumb' => $e->thumb_path !== null, 'bbox' => $e->bbox ? json_decode($e->bbox, true) : null,
            ])->all(),
            'bookmarks' => $marks->map(fn ($m) => ['id' => $m->id, 'at' => $this->iso($m->at), 'label' => $m->label, 'mine' => $m->user_id === $me->id || $me->isAdmin()])->all(),
            'can_export' => CameraAccess::can($me, $camera->id, 'export'),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** Fichier d'un segment : le droit est vérifié ICI, puis Nginx sert le fichier (X-Accel-Redirect, plages d'octets comprises). */
    public function file(Request $request, int $segment)
    {
        $s = DB::table('segments')->where('id', $segment)->first(['camera_id', 'path']);
        abort_unless($s && CameraAccess::can($request->user(), $s->camera_id, 'view'), $s ? 403 : 404);
        // Chemin relatif attendu, strictement : jamais d'en-tête construit depuis une valeur douteuse.
        abort_unless(preg_match('#^rec/(cam\d{1,6}/\d{8}T\d{6}Z\.mp4)$#', $s->path, $m) === 1, 404);
        \App\Support\UsageTracker::hit((int) $request->user()->id, (int) $s->camera_id, 'playback');

        return response('', 200, [
            'X-Accel-Redirect' => '/_v/'.$m[1], 'Content-Type' => 'video/mp4', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function iso(string $dt): string
    {
        return CarbonImmutable::parse($dt, 'UTC')->utc()->format('Y-m-d\TH:i:s.v\Z');
    }
}
