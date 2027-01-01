<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraAccess;
use App\Support\CoreClient;
use App\Support\CoreUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Outils de relecture : image à un instant (survol de la chronologie), instantané, signets, verrouillage d'une plage, export d'extrait.
 * Lecture = droit « voir » ; tout ce qui crée, conserve ou sort du contenu = droit « export » (jamais pour un « viewer »).
 */
class RecordingToolsController extends Controller
{
    private const MAX_EXPORT_S = 1800;

    private const MAX_LOCK_S = 6 * 3600;

    private const EXPORT_TTL_H = 24;

    public function __construct(private readonly CoreClient $core)
    {
    }

    private function view(Request $r, Camera $c): void
    {
        abort_unless(CameraAccess::can($r->user(), $c->id, 'view'), 403);
    }

    private function export(Request $r, Camera $c): void
    {
        abort_unless(CameraAccess::can($r->user(), $c->id, 'export'), 403);
    }

    private function time(string $v): CarbonImmutable
    {
        return CarbonImmutable::parse($v)->utc();
    }

    /** Image d'un enregistrement à un instant (vignette de survol 160/320/640 px). L'instant est arrondi pour borner le cache. */
    public function frame(Request $request, Camera $camera)
    {
        $this->view($request, $camera);
        $d = $request->validate(['t' => ['required', 'date'], 'w' => ['nullable', 'integer', 'in:160,320,640']]);
        $at = $this->time($d['t']);
        $at = $at->setTimestamp(intdiv($at->getTimestamp(), 5) * 5)->setMicroseconds(0);           // tranche de 5 s

        return $this->serve($camera->id, $at, (int) ($d['w'] ?? 320), null);
    }

    /** Instantané pleine résolution d'un instant précis (téléchargement). */
    public function snapshot(Request $request, Camera $camera)
    {
        $this->export($request, $camera);
        $d = $request->validate(['t' => ['required', 'date']]);
        $at = $this->time($d['t']);
        $resp = $this->serve($camera->id, $at, 0, 'instantane-'.$camera->id.'-'.$at->format('Ymd\THis\Z').'.jpg');
        if ($resp->getStatusCode() === 200) {
            Audit::record('snapshot', $request->user()->id, $request->user()->login, 'caméra '.$camera->id.' à '.$at->format('c'));
        }

        return $resp;
    }

    private function serve(int $cameraId, CarbonImmutable $at, int $width, ?string $download)
    {
        try {
            [$code, $r] = $this->core->post('/frame', ['camera' => $cameraId, 'at' => $at->format('Y-m-d\TH:i:s.v\Z'), 'width' => $width], 25);
        } catch (CoreUnavailable) {
            return response()->json(['error' => 'Service de caméras injoignable.'], 503);
        }
        if ($code !== 200 || ! isset($r['path'])) {
            return response()->json(['error' => 'Aucun enregistrement à cet instant.'], 404);
        }
        // Chemin renvoyé par nvr-core, revalidé strictement avant de construire un en-tête.
        abort_unless(preg_match('#^ev/tl/(cam'.$cameraId.'/\d{10,14}_(?:0|160|320|640)\.jpg)$#', $r['path'], $m) === 1, 502);
        $h = ['X-Accel-Redirect' => '/_e/tl/'.$m[1], 'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($download) {
            $h['Content-Disposition'] = 'attachment; filename="'.$download.'"';
        }

        return response('', 200, $h);
    }

    // ---- signets ------------------------------------------------------------------------------------------------------
    public function addBookmark(Request $request, Camera $camera): JsonResponse
    {
        $this->export($request, $camera);
        $d = $request->validate(['at' => ['required', 'date'], 'label' => ['required', 'string', 'min:1', 'max:80']]);
        abort_if(DB::table('bookmarks')->where('camera_id', $camera->id)->count() >= 2000, 422, 'Trop de signets sur cette caméra.');
        $id = DB::table('bookmarks')->insertGetId(['camera_id' => $camera->id, 'user_id' => $request->user()->id, 'at' => $this->time($d['at'])->format('Y-m-d H:i:s.v'), 'label' => trim($d['label'])]);
        Audit::record('bookmark_added', $request->user()->id, $request->user()->login, "caméra {$camera->id}");

        return response()->json(['id' => $id], 201);
    }

    public function deleteBookmark(Request $request, int $bookmark): JsonResponse
    {
        $b = DB::table('bookmarks')->where('id', $bookmark)->first();
        abort_unless($b, 404);
        abort_unless(CameraAccess::can($request->user(), $b->camera_id, 'export'), 403);
        abort_unless($b->user_id === $request->user()->id || $request->user()->isAdmin(), 403);     // on ne supprime que ses propres signets
        DB::table('bookmarks')->where('id', $bookmark)->delete();

        return response()->json(['ok' => true]);
    }

    // ---- verrouillage d'une plage -----------------------------------------------------------------------------------
    public function lockRange(Request $request, Camera $camera): JsonResponse
    {
        $this->export($request, $camera);
        $d = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after:from'], 'locked' => ['required', 'boolean']]);
        $from = $this->time($d['from']);
        $to = $this->time($d['to']);
        abort_if($to->getTimestamp() - $from->getTimestamp() > self::MAX_LOCK_S, 422, 'Plage trop longue (6 h maximum).');
        $f = $from->format('Y-m-d H:i:s.v');
        $t = $to->format('Y-m-d H:i:s.v');
        $nEvents = 0;
        DB::transaction(function () use ($camera, $d, $f, $t, &$nEvents) {
            $q = DB::table('segments')->where('camera_id', $camera->id)->where('start_at', '<', $t)->where('end_at', '>', $f);
            if ($d['locked']) {
                $q->update(['locked' => true]);
                \App\Support\Offsite::enqueueSegments($camera->id, $f, $t);            // copie hors site dès le verrouillage
                // Les ÉVÉNEMENTS de la plage sont conservés avec elle (image, clip, relecture, copie hors site) : sinon la vidéo serait gardée mais plus ses images ni sa liste « verrouillés ».
                $events = DB::table('events')->where('camera_id', $camera->id)->where('started_at', '<', $t)->whereRaw('COALESCE(ended_at, started_at) > ?', [$f])->get();
                foreach ($events as $e) {
                    \App\Support\EventLock::set($e, true);
                }
                $nEvents = $events->count();

                return;
            }
            // Ne déverrouille jamais un segment qu'un événement verrouillé protège encore.
            $keep = DB::table('events')->where('camera_id', $camera->id)->where('locked', true)->get(['started_at', 'ended_at']);
            foreach ((clone $q)->where('locked', true)->get(['id', 'start_at', 'end_at']) as $s) {
                $covered = $keep->contains(fn ($o) => $s->start_at < CarbonImmutable::parse($o->ended_at ?? $o->started_at, 'UTC')->addSeconds(90)->format('Y-m-d H:i:s.v')
                    && $s->end_at > CarbonImmutable::parse($o->started_at, 'UTC')->subSeconds(70)->format('Y-m-d H:i:s.v'));
                if (! $covered) {
                    DB::table('segments')->where('id', $s->id)->update(['locked' => false]);
                }
            }
        });
        Audit::record($d['locked'] ? 'range_locked' : 'range_unlocked', $request->user()->id, $request->user()->login, "caméra {$camera->id}".($d['locked'] ? ", {$nEvents} événement(s)" : ''));

        return response()->json(['ok' => true, 'events' => $nEvents]);
    }

    // ---- export d'extrait -----------------------------------------------------------------------------------------------
    public function startExport(Request $request, Camera $camera): JsonResponse
    {
        $this->export($request, $camera);
        $d = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after:from']]);
        $from = $this->time($d['from']);
        $to = $this->time($d['to']);
        abort_if($to->getTimestamp() - $from->getTimestamp() > self::MAX_EXPORT_S, 422, 'Extrait trop long (30 minutes maximum).');
        abort_if(DB::table('exports')->where('user_id', $request->user()->id)->whereIn('status', ['pending', 'running'])->count() >= 2, 429, 'Deux exports sont déjà en cours.');
        $id = DB::table('exports')->insertGetId([
            'camera_id' => $camera->id, 'user_id' => $request->user()->id, 'from_at' => $from->format('Y-m-d H:i:s.v'), 'to_at' => $to->format('Y-m-d H:i:s.v'),
            'status' => 'pending', 'expires_at' => now('UTC')->addHours(self::EXPORT_TTL_H)->format('Y-m-d H:i:s'),
        ]);
        try {
            [$code] = $this->core->post("/export/$id", [], 10);
        } catch (CoreUnavailable) {
            $code = 503;
        }
        if ($code >= 300) {
            DB::table('exports')->where('id', $id)->update(['status' => 'failed', 'error' => 'service de caméras injoignable']);
        }
        Audit::record('export_started', $request->user()->id, $request->user()->login, "caméra {$camera->id}, ".($to->getTimestamp() - $from->getTimestamp()).' s');

        return response()->json(['id' => $id], 202);
    }

    private function ownExport(Request $request, int $id): object
    {
        $e = DB::table('exports')->where('id', $id)->first();
        abort_unless($e, 404);
        // Son propre export, ou administrateur ; et le droit d'export sur la caméra doit exister MAINTENANT (il a pu être retiré).
        abort_unless($e->user_id === $request->user()->id || $request->user()->isAdmin(), 403);
        abort_unless(CameraAccess::can($request->user(), $e->camera_id, 'export'), 403);

        return $e;
    }

    public function exportStatus(Request $request, int $export): JsonResponse
    {
        $e = $this->ownExport($request, $export);

        return response()->json(['id' => $e->id, 'status' => $e->status, 'size' => $e->size, 'error' => $e->error])->header('Cache-Control', 'private, no-store');
    }

    public function exportFile(Request $request, int $export)
    {
        $e = $this->ownExport($request, $export);
        abort_unless($e->status === 'done' && $e->path !== null && $e->expires_at > now('UTC')->format('Y-m-d H:i:s'), 404);
        abort_unless(preg_match('#^ev/exports/(\d{1,9}\.mp4)$#', $e->path, $m) === 1, 404);
        Audit::record('export_downloaded', $request->user()->id, $request->user()->login, "export {$e->id}");
        $name = 'extrait-cam'.$e->camera_id.'-'.CarbonImmutable::parse($e->from_at, 'UTC')->format('Ymd\THis\Z').'.mp4';

        return response('', 200, ['X-Accel-Redirect' => '/_e/exports/'.$m[1], 'Content-Type' => 'video/mp4', 'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
