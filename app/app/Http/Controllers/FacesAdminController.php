<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraSync;
use App\Support\CoreClient;
use App\Support\CoreUnavailable;
use App\Support\Faces;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Personnes (reconnaissance de visages LOCALE). Consultation, noms, fusion et suppression : administrateurs. Interrupteur général, caméras concernées et « tout effacer » : super-administrateur
 * avec connexion récente. Les empreintes et vignettes sont des données biométriques : jamais d'empreinte dans une réponse, vignettes servies seulement après contrôle des droits.
 */
class FacesAdminController extends Controller
{
    public function __construct(private readonly CoreClient $core)
    {
    }

    public function page(Request $request)
    {
        $cams = Camera::orderBy('id')->get()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'faces' => Faces::camera($c->faces), 'masks' => count($c->detect['masks'] ?? [])])->values();

        return view('admin.persons', ['cameras' => $cams, 'enabled' => Faces::enabled(), 'days' => Faces::unnamedDays(), 'super' => $request->user()->isSuperAdmin()]);
    }

    /** @return array<string,mixed> */
    private function engine(): array
    {
        try {
            [$c, $r] = $this->core->get('/faces/status', 5);

            return $c === 200 ? $r : ['engine' => false];
        } catch (CoreUnavailable) {
            return ['engine' => false, 'unreachable' => true];
        }
    }

    public function list(Request $request): JsonResponse
    {
        $d = $request->validate(['filter' => ['nullable', 'in:all,named,unnamed']]);
        $f = $d['filter'] ?? 'all';
        $q = DB::table('persons')->orderByRaw('name IS NULL')->orderByDesc('last_seen_at')->limit(300);
        if ($f === 'named') {
            $q->whereNotNull('name');
        } elseif ($f === 'unnamed') {
            $q->whereNull('name');
        }
        $persons = $q->get(['id', 'name', 'first_seen_at', 'last_seen_at']);
        $ids = $persons->pluck('id')->all();
        [$a, $b] = Faces::dayBounds(CarbonImmutable::now('UTC'));
        $total = DB::table('face_sightings')->whereIn('person_id', $ids)->groupBy('person_id')->selectRaw('person_id, COUNT(*) as n')->pluck('n', 'person_id');
        $today = DB::table('face_sightings')->whereIn('person_id', $ids)->where('seen_at', '>=', $a)->where('seen_at', '<', $b)->groupBy('person_id')->selectRaw('person_id, COUNT(*) as n')->pluck('n', 'person_id');
        $samples = DB::table('face_samples')->whereIn('person_id', $ids)->orderByDesc('quality')->get(['id', 'person_id', 'event_id'])->groupBy('person_id');
        $last = DB::table('face_sightings')->whereIn('person_id', $ids)->groupBy('person_id')->selectRaw('person_id, MAX(event_id) as e')->pluck('e', 'person_id');
        $camNames = Camera::pluck('name', 'id');
        $camsOf = DB::table('face_sightings')->whereIn('person_id', $ids)->distinct()->get(['person_id', 'camera_id'])->groupBy('person_id');
        $iso = fn ($v) => $v ? CarbonImmutable::parse($v, 'UTC')->utc()->format('Y-m-d\TH:i:s.v\Z') : null;
        $lastEv = DB::table('events')->whereIn('id', $last->values()->all())->get(['id', 'camera_id', 'started_at'])->keyBy('id');

        return response()->json(['persons' => $persons->map(function ($p) use ($total, $today, $samples, $last, $camNames, $camsOf, $iso, $lastEv) {
            $ev = $lastEv[$last[$p->id] ?? 0] ?? null;

            return ['id' => (int) $p->id, 'name' => $p->name, 'first_seen' => $iso($p->first_seen_at), 'last_seen' => $iso($p->last_seen_at), 'total' => (int) ($total[$p->id] ?? 0), 'today' => (int) ($today[$p->id] ?? 0),
                'samples' => ($samples[$p->id] ?? collect())->take(12)->map(fn ($s) => ['id' => (int) $s->id])->values(), 'cameras' => ($camsOf[$p->id] ?? collect())->map(fn ($c) => $camNames[$c->camera_id] ?? null)->filter()->values(),
                'last_event' => $ev ? ['camera_id' => (int) $ev->camera_id, 'at' => $iso($ev->started_at)] : null];
        })->values(), 'engine' => $this->engine(), 'enabled' => Faces::enabled()])->header('Cache-Control', 'private, no-store');
    }

    public function rename(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['name' => ['nullable', 'string', 'max:60', 'regex:/^[^\x00-\x1f<>]*$/u']]);
        abort_unless(DB::table('persons')->where('id', $id)->exists(), 404);
        $name = trim((string) ($d['name'] ?? ''));
        if ($name !== '' && DB::table('persons')->where('id', '!=', $id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            return response()->json(['message' => 'Ce nom existe déjà : utilisez « C\'est la même personne » pour fusionner.'], 422);
        }
        DB::table('persons')->where('id', $id)->update($name === '' ? ['name' => null, 'named_by' => null, 'named_at' => null, 'updated_at' => now()->format('Y-m-d H:i:s.v')]
            : ['name' => $name, 'named_by' => $request->user()->id, 'named_at' => now('UTC'), 'updated_at' => now()->format('Y-m-d H:i:s.v')]);
        Audit::record($name === '' ? 'person_unnamed' : 'person_named', $request->user()->id, $request->user()->login, "personne {$id}");

        return response()->json(['ok' => true]);
    }

    private function viaCore(string $path, array $body): array
    {
        try {
            [$c, $r] = $this->core->post($path, $body);
        } catch (CoreUnavailable) {
            abort(503, 'Le service nvr-core est injoignable : rien n\'a été modifié.');
        }
        abort_if($c >= 300, 502, 'Refusé par le service ('.($r['error'] ?? $c).').');

        return $r;
    }

    public function merge(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['into' => ['required', 'integer', 'different:id']]);
        abort_unless(DB::table('persons')->where('id', $id)->exists() && DB::table('persons')->where('id', $d['into'])->exists(), 404);
        $src = DB::table('persons')->where('id', $id)->value('name');
        $dst = DB::table('persons')->where('id', $d['into'])->value('name');
        if ($src !== null && $dst !== null) {
            return response()->json(['message' => 'Deux personnes nommées ne peuvent pas être fusionnées : retirez d\'abord le nom de l\'une d\'elles.'], 422);
        }
        // La personne NOMMÉE est toujours conservée : on fusionne l'anonyme dans la nommée.
        [$from, $into] = ($src !== null && $dst === null) ? [(int) $d['into'], $id] : [$id, (int) $d['into']];
        $r = $this->viaCore('/faces/merge', ['from' => $from, 'into' => $into]);
        abort_unless(! empty($r['ok']), 422, 'Fusion impossible.');
        Audit::record('person_merged', $request->user()->id, $request->user()->login, "personne {$from} → {$into}");

        return response()->json(['ok' => true, 'into' => $into]);
    }

    public function split(Request $request, int $sample): JsonResponse
    {
        abort_unless(DB::table('face_samples')->where('id', $sample)->exists(), 404);
        $r = $this->viaCore('/faces/split', ['sample_id' => $sample]);
        Audit::record('person_split', $request->user()->id, $request->user()->login, "image {$sample}");

        return response()->json(['ok' => ! empty($r['ok']), 'person_id' => $r['person_id'] ?? null]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        abort_unless(DB::table('persons')->where('id', $id)->exists(), 404);
        $this->viaCore('/faces/delete', ['person_id' => $id]);
        Audit::record('person_deleted', $request->user()->id, $request->user()->login, "personne {$id}");

        return response()->json(['ok' => true]);
    }

    /** Vignette d'un visage : contrôle d'accès ici, fichier servi par Nginx (X-Accel-Redirect), jamais de chemin fourni par la requête. */
    public function thumb(int $id, int $sample)
    {
        $path = DB::table('face_samples')->where('id', $sample)->where('person_id', $id)->value('path');
        abort_unless(is_string($path) && preg_match('#^faces/(p\d{1,12}/\d{1,12}\.jpg)$#', $path, $m) === 1, 404);

        return response('', 200, ['X-Accel-Redirect' => '/_f/'.$m[1], 'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    // ---- super-administrateur ----------------------------------------------------------------------------------------------

    public function settings(Request $request): JsonResponse
    {
        $d = $request->validate(['enabled' => ['required', 'boolean'], 'unnamed_days' => ['required', 'integer', 'between:1,30'], 'erase' => ['nullable', 'boolean']]);
        if ($d['enabled'] && empty($this->engine()['engine'])) {
            return response()->json(['message' => 'Le moteur de reconnaissance n\'est pas installé sur le serveur (modèles absents) : relancez install.sh.'], 409);
        }
        Settings::set('faces_enabled', $d['enabled'] ? '1' : '0');
        Settings::set('faces_unnamed_days', (string) $d['unnamed_days']);
        Audit::record($d['enabled'] ? 'faces_enabled' : 'faces_disabled', $request->user()->id, $request->user()->login, $d['unnamed_days'].' jours pour les inconnus');
        if (! $d['enabled'] && ! empty($d['erase'])) {
            $this->viaCore('/faces/delete-all', []);
            Audit::record('faces_erased', $request->user()->id, $request->user()->login, 'à la désactivation');
        }
        CameraSync::push();

        return response()->json(['ok' => true]);
    }

    public function camera(Request $request, Camera $camera): JsonResponse
    {
        $d = $request->validate(['enabled' => ['required', 'boolean'], 'acknowledge' => ['nullable', 'boolean']]);
        $cur = Faces::camera($camera->faces);
        if ($d['enabled'] && empty($d['acknowledge']) && $cur['ack_at'] === null) {
            return response()->json(['message' => 'Cochez la case pour confirmer que vous avez lu l\'avertissement.'], 422);
        }
        $camera->faces = ['enabled' => (bool) $d['enabled'], 'ack_at' => $cur['ack_at'] ?? ($d['enabled'] ? now('UTC')->format('Y-m-d\TH:i:s\Z') : null), 'ack_by' => $cur['ack_by'] ?? ($d['enabled'] ? $request->user()->login : null)];
        $camera->save();
        Audit::record($d['enabled'] ? 'faces_camera_on' : 'faces_camera_off', $request->user()->id, $request->user()->login, "caméra {$camera->id}");
        CameraSync::push();

        return response()->json(['ok' => true]);
    }

    public function eraseAll(Request $request): JsonResponse
    {
        $request->validate(['confirm' => ['required', 'string', 'max:20']]);
        if (! hash_equals('EFFACER', trim((string) $request->input('confirm')))) {
            return response()->json(['message' => 'Confirmation incorrecte : saisissez exactement « EFFACER ».'], 422);
        }
        $r = $this->viaCore('/faces/delete-all', []);
        Audit::record('faces_erased', $request->user()->id, $request->user()->login, (int) ($r['deleted'] ?? 0).' personne(s)');

        return response()->json(['ok' => true, 'deleted' => (int) ($r['deleted'] ?? 0)]);
    }
}
