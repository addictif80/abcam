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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Pilotage PTZ. Chaque action vérifie le droit « ptz » de l'utilisateur sur CETTE caméra, côté serveur. */
class PtzController extends Controller
{
    public const MAX_PRESETS = 16;

    public function __construct(private readonly CoreClient $core)
    {
    }

    /** Capacités + positions : sert à n'afficher que les commandes prises en charge. Visible avec le droit « voir ». */
    public function info(Request $request, Camera $camera): JsonResponse
    {
        abort_unless(CameraAccess::can($request->user(), $camera->id, 'view'), 403);
        $can = CameraAccess::can($request->user(), $camera->id, 'ptz');
        $caps = ['pan_tilt' => false, 'zoom' => false, 'presets' => false, 'max_presets' => 0, 'home' => false];
        $error = null;
        if ($can) {
            $caps = Cache::remember('ptz.caps.'.$camera->id, 600, function () use ($camera, &$error) {
                [$code, $d] = $this->call(fn () => $this->core->get("/ptz/{$camera->id}/caps"));
                if ($code !== 200) {
                    $error = (string) ($d['error'] ?? 'erreur '.$code);   // un échec n'est JAMAIS mis en cache

                    return null;
                }

                return $d;
            }) ?? $caps;
            if ($error === null && $caps !== $camera->capabilities) {
                $camera->forceFill(['capabilities' => $caps])->save();
            }
        }
        $presets = DB::table('ptz_presets')->where('camera_id', $camera->id)->orderBy('name')->get(['id', 'name', 'is_rest', 'has_thumb']);

        return response()->json(['can_ptz' => $can, 'caps' => $caps, 'presets' => $presets, 'error' => $error]);
    }

    public function move(Request $request, Camera $camera): JsonResponse
    {
        $this->authorizePtz($request, $camera);
        $d = $request->validate(['pan' => ['nullable', 'numeric', 'between:-1,1'], 'tilt' => ['nullable', 'numeric', 'between:-1,1'], 'zoom' => ['nullable', 'numeric', 'between:-1,1']]);

        return $this->relay(fn () => $this->core->post("/ptz/{$camera->id}/move", ['pan' => (float) ($d['pan'] ?? 0), 'tilt' => (float) ($d['tilt'] ?? 0), 'zoom' => (float) ($d['zoom'] ?? 0), 'seconds' => 1.0]));
    }

    public function stop(Request $request, Camera $camera): JsonResponse
    {
        $this->authorizePtz($request, $camera);

        return $this->relay(fn () => $this->core->post("/ptz/{$camera->id}/stop"));
    }

    public function storePreset(Request $request, Camera $camera): JsonResponse
    {
        $this->authorizePtz($request, $camera);
        $d = $request->validate(['name' => ['required', 'string', 'min:1', 'max:40', 'not_regex:/[<>\x00-\x1f]/']]);
        $name = trim($d['name']);
        // Limite : celle annoncée par la caméra (8 sur certains modèles) sans dépasser notre plafond.
        $limit = min(self::MAX_PRESETS, (int) (($camera->capabilities['max_presets'] ?? 0) ?: self::MAX_PRESETS));
        abort_if(DB::table('ptz_presets')->where('camera_id', $camera->id)->count() >= $limit, 422, "Nombre maximal de positions atteint ($limit pour cette caméra).");
        abort_if(DB::table('ptz_presets')->where('camera_id', $camera->id)->where('name', $name)->exists(), 422, 'Une position porte déjà ce nom.');

        [$code, $res] = $this->call(fn () => $this->core->post("/ptz/{$camera->id}/preset", ['name' => $name]));
        if ($code !== 200 || empty($res['token'])) {
            return response()->json(['error' => $res['error'] ?? 'Enregistrement refusé par la caméra.'], $code === 200 ? 502 : $code);
        }
        $id = DB::table('ptz_presets')->insertGetId(['camera_id' => $camera->id, 'name' => $name, 'token' => $res['token'], 'created_at' => now(), 'updated_at' => now()]);
        // Vignette : instantané du flux secondaire (facultatif : un échec n'annule pas la position).
        [$fc, $frame] = $this->call(fn () => $this->core->get("/camera/{$camera->id}/frame", 30));
        if ($fc === 200 && ($jpg = base64_decode((string) ($frame['jpeg_b64'] ?? ''), true)) && str_starts_with($jpg, "\xff\xd8")) {
            Storage::disk('local')->put("ptz/{$camera->id}/{$id}.jpg", $jpg);
            DB::table('ptz_presets')->where('id', $id)->update(['has_thumb' => true]);
        }
        Audit::record('ptz_preset_saved', $request->user()->id, $request->user()->login, "caméra {$camera->id} : $name");

        return response()->json(['id' => $id], 201);
    }

    public function goto(Request $request, int $preset): JsonResponse
    {
        $p = $this->preset($preset);
        $this->authorizePtz($request, Camera::findOrFail($p->camera_id));

        return $this->relay(fn () => $this->core->post("/ptz/{$p->camera_id}/goto", ['token' => $p->token]));
    }

    public function deletePreset(Request $request, int $preset): JsonResponse
    {
        $p = $this->preset($preset);
        $this->authorizePtz($request, Camera::findOrFail($p->camera_id));
        [$code] = $this->call(fn () => $this->core->post("/ptz/{$p->camera_id}/preset/delete", ['token' => $p->token]));
        // Même si la caméra est injoignable, on retire la position de la liste (elle est introuvable côté caméra de toute façon).
        DB::table('ptz_presets')->where('id', $p->id)->delete();
        Storage::disk('local')->delete("ptz/{$p->camera_id}/{$p->id}.jpg");
        Audit::record('ptz_preset_deleted', $request->user()->id, $request->user()->login, "caméra {$p->camera_id} : {$p->name}");

        return response()->json(['ok' => true, 'camera_synced' => $code === 200]);
    }

    /** Position de repos : une seule par caméra (retour automatique après patrouille ou inactivité — lot suivant). */
    public function setRest(Request $request, int $preset): JsonResponse
    {
        $p = $this->preset($preset);
        $this->authorizePtz($request, Camera::findOrFail($p->camera_id));
        DB::transaction(function () use ($p, $request) {
            $on = ! $p->is_rest;
            DB::table('ptz_presets')->where('camera_id', $p->camera_id)->update(['is_rest' => false]);
            DB::table('ptz_presets')->where('id', $p->id)->update(['is_rest' => $on]);
            Audit::record('ptz_rest_set', $request->user()->id, $request->user()->login, "caméra {$p->camera_id} : ".($on ? $p->name : 'aucune'));
        });

        return response()->json(['ok' => true]);
    }

    public function thumb(Request $request, int $preset)
    {
        $p = $this->preset($preset);
        abort_unless(CameraAccess::can($request->user(), $p->camera_id, 'view'), 403);
        $path = "ptz/{$p->camera_id}/{$p->id}.jpg";
        abort_unless($p->has_thumb && Storage::disk('local')->exists($path), 404);

        return response(Storage::disk('local')->get($path), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    // --- aides ----------------------------------------------------------------------------------------------------
    private function authorizePtz(Request $request, Camera $camera): void
    {
        abort_unless(CameraAccess::can($request->user(), $camera->id, 'ptz'), 403);
    }

    private function preset(int $id): object
    {
        return DB::table('ptz_presets')->where('id', $id)->first() ?? abort(404);
    }

    /** @return array{0:int,1:array} */
    private function call(callable $fn): array
    {
        try {
            [$code, $d] = $fn();
            // nvr-core oublie ses caméras à chaque redémarrage : on les lui renvoie tout de suite (au lieu d'attendre la minute suivante) et on réessaie une fois.
            if ($code === 404 && str_contains((string) ($d['error'] ?? ''), 'inconnue du service')) {
                CameraSync::push($this->core);
                [$code, $d] = $fn();
            }

            return [$code, $d];
        } catch (CoreUnavailable) {
            return [503, ['error' => 'Le service de caméras (nvr-core) est injoignable.']];
        }
    }

    private function relay(callable $fn): JsonResponse
    {
        [$code, $d] = $this->call($fn);

        return response()->json($d, $code);
    }
}
