<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Événements : liste filtrée (caméras autorisées seulement), détail avec précédent/suivant, fichiers via X-Accel, verrouillage. */
class EventController extends Controller
{
    public const TYPES = ['motion', 'person', 'vehicle', 'animal', 'package'];

    public function page(Request $request)
    {
        $ids = CameraAccess::visibleIds($request->user());
        $cams = Camera::whereIn('id', $ids)->orderBy('id')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values();

        return view('events', ['cameras' => $cams, 'tz' => config('nvr.timezone'), 'canLock' => $request->user()->isAdmin() || $request->user()->role === 'user']);
    }

    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'camera' => ['nullable', 'integer'], 'type' => ['nullable', 'in:'.implode(',', self::TYPES)], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'before_id' => ['nullable', 'integer'], 'locked' => ['nullable', 'boolean'],
        ]);
        $q = $this->scoped($request)->orderByDesc('e.started_at')->orderByDesc('e.id')->limit(61);
        $this->filter($q, $d);
        if (! empty($d['before_id'])) {
            $ref = DB::table('events')->where('id', $d['before_id'])->value('started_at');
            if ($ref) {
                $q->where(fn ($w) => $w->where('e.started_at', '<', $ref)->orWhere(fn ($x) => $x->where('e.started_at', $ref)->where('e.id', '<', $d['before_id'])));
            }
        }
        $rows = $q->get();
        $more = $rows->count() > 60;

        $page = $rows->take(60);
        $people = \App\Support\Faces::peopleFor($page->pluck('id')->all());

        return response()->json(['events' => $page->map(fn ($r) => $this->present($r, $people[$r->id] ?? null))->values(), 'more' => $more])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $event): JsonResponse
    {
        $e = $this->find($request, $event);
        $d = $request->validate(['camera' => ['nullable', 'integer'], 'type' => ['nullable', 'in:'.implode(',', self::TYPES)]]);
        $nav = function (string $dir) use ($request, $e, $d) {
            $q = $this->scoped($request);
            $this->filter($q, $d);
            if ($dir === 'prev') {   // plus ancien
                $q->where(fn ($w) => $w->where('e.started_at', '<', $e->started_at)->orWhere(fn ($x) => $x->where('e.started_at', $e->started_at)->where('e.id', '<', $e->id)))->orderByDesc('e.started_at')->orderByDesc('e.id');
            } else {
                $q->where(fn ($w) => $w->where('e.started_at', '>', $e->started_at)->orWhere(fn ($x) => $x->where('e.started_at', $e->started_at)->where('e.id', '>', $e->id)))->orderBy('e.started_at')->orderBy('e.id');
            }

            return $q->value('e.id');
        };

        return response()->json($this->present($e, \App\Support\Faces::peopleFor([$e->id])[$e->id] ?? null) + ['prev_id' => $nav('prev'), 'next_id' => $nav('next'), 'can_lock' => $this->canLock($request->user(), $e->camera_id)]);
    }

    /** Fichier d'un événement : droit « voir » vérifié ici, puis Nginx sert le fichier (hors webroot). */
    public function file(Request $request, int $event, string $kind)
    {
        $e = $this->find($request, $event);
        $path = ['image' => $e->image_path, 'vignette' => $e->thumb_path, 'clip' => $e->clip_path, 'annotee' => $e->bbox_image_path][$kind] ?? null;
        abort_unless($path && preg_match('#^ev/(cam\d{1,6}/\d{8}T\d{6}Z_\d{1,12}(?:_t|_b)?\.(?:jpg|mp4))$#', $path, $m) === 1, 404);
        $type = str_ends_with($path, '.mp4') ? 'video/mp4' : 'image/jpeg';

        return response('', 200, ['X-Accel-Redirect' => '/_e/'.$m[1], 'Content-Type' => $type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Verrouillage : l'événement, son image, son clip ET les segments de la relecture ne sont plus jamais purgés. */
    public function lock(Request $request, int $event): JsonResponse
    {
        $e = $this->find($request, $event);
        abort_unless($this->canLock($request->user(), $e->camera_id), 403);
        $d = $request->validate(['locked' => ['required', 'boolean']]);
        $cam = DB::table('cameras')->where('id', $e->camera_id)->first(['pre_roll_s', 'post_roll_s']);
        $from = CarbonImmutable::parse($e->started_at, 'UTC')->subSeconds((int) $cam->pre_roll_s + 65)->format('Y-m-d H:i:s.v');
        $to = CarbonImmutable::parse($e->ended_at ?? $e->started_at, 'UTC')->addSeconds((int) $cam->post_roll_s + 65)->format('Y-m-d H:i:s.v');
        DB::transaction(function () use ($e, $d, $from, $to) {
            DB::table('events')->where('id', $e->id)->update(['locked' => $d['locked']]);
            if ($d['locked']) {
                DB::table('segments')->where('camera_id', $e->camera_id)->where('start_at', '<', $to)->where('end_at', '>', $from)->update(['locked' => true]);
                \App\Support\Offsite::enqueueEvent($e);                                 // copie hors site : l'événement et sa relecture partent dès le verrouillage
                \App\Support\Offsite::enqueueSegments($e->camera_id, $from, $to);
            } else {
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
        });
        Audit::record($d['locked'] ? 'event_locked' : 'event_unlocked', $request->user()->id, $request->user()->login, "événement {$e->id}");

        return response()->json(['ok' => true, 'locked' => (bool) $d['locked']]);
    }

    /** Nouveaux événements depuis un identifiant (mise en évidence dans le direct). */
    public function recent(Request $request): JsonResponse
    {
        $d = $request->validate(['since_id' => ['nullable', 'integer', 'min:0']]);
        $q = $this->scoped($request)->orderBy('e.id')->limit(50);
        if (isset($d['since_id'])) {
            $q->where('e.id', '>', $d['since_id']);
        } else {
            return response()->json(['last_id' => (int) $this->scoped($request)->max('e.id'), 'events' => []]);
        }
        $rows = $q->get(['e.id', 'e.camera_id', 'e.type']);

        return response()->json(['last_id' => (int) ($rows->max('id') ?? $d['since_id']), 'events' => $rows->map(fn ($r) => ['id' => $r->id, 'camera_id' => $r->camera_id, 'type' => $r->type])->values()])->header('Cache-Control', 'private, no-store');
    }

    // --- aides ----------------------------------------------------------------------------------------------------
    private function scoped(Request $request)
    {
        return DB::table('events as e')->join('cameras as c', 'c.id', '=', 'e.camera_id')->whereIn('e.camera_id', CameraAccess::visibleIds($request->user()))
            ->select('e.*', 'c.name as camera_name');
    }

    private function filter($q, array $d): void
    {
        foreach (['camera' => 'e.camera_id', 'type' => 'e.type'] as $k => $col) {
            if (! empty($d[$k])) {
                $q->where($col, $d[$k]);
            }
        }
        if (! empty($d['from'])) {
            $q->where('e.started_at', '>=', CarbonImmutable::parse($d['from'])->utc()->format('Y-m-d H:i:s'));
        }
        if (! empty($d['to'])) {
            $q->where('e.started_at', '<', CarbonImmutable::parse($d['to'])->utc()->format('Y-m-d H:i:s'));
        }
        if (isset($d['locked']) && $d['locked']) {
            $q->where('e.locked', true);
        }
    }

    private function find(Request $request, int $id): object
    {
        $e = DB::table('events as e')->join('cameras as c', 'c.id', '=', 'e.camera_id')->where('e.id', $id)->select('e.*', 'c.name as camera_name')->first();
        abort_unless($e && CameraAccess::can($request->user(), $e->camera_id, 'view'), $e ? 403 : 404);

        return $e;
    }

    private function canLock($user, int $cameraId): bool
    {
        return $user->isAdmin() || CameraAccess::can($user, $cameraId, 'export');
    }

    /** @param array{names:list<string>,unknown:int}|null $people personnes NOMMÉES vues sur l'événement (jamais d'empreinte ni de vignette ici) */
    private function present(object $r, ?array $people = null): array
    {
        $iso = fn ($v) => $v ? CarbonImmutable::parse($v, 'UTC')->utc()->format('Y-m-d\TH:i:s.v\Z') : null;

        return [
            'id' => $r->id, 'camera_id' => $r->camera_id, 'camera' => $r->camera_name, 'type' => $r->type, 'confidence' => $r->confidence, 'source' => $r->source,
            'start' => $iso($r->started_at), 'end' => $iso($r->ended_at), 'has_image' => (bool) $r->image_path, 'has_thumb' => (bool) $r->thumb_path, 'has_clip' => (bool) $r->clip_path, 'has_boxed' => (bool) ($r->bbox_image_path ?? null),
            'locked' => (bool) $r->locked, 'bbox' => $r->bbox ? json_decode($r->bbox, true) : null,
            'people' => $people['names'] ?? [], 'unknown_faces' => $people['unknown'] ?? 0,
            'description' => $r->description, 'labels' => $r->labels ? json_decode($r->labels, true) : null, 'ai' => $r->ai_status, 'ai_model' => $r->ai_model,
        ];
    }
}
