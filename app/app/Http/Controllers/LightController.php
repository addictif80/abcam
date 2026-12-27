<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraAccess;
use App\Support\CoreClient;
use App\Support\CoreUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lumière (projecteur / lumière blanche) et sirène des caméras Tapo, via nvr-core. Droit « ptz » (piloter) sur CETTE caméra, vérifié côté serveur :
 * un « viewer » ne pilote jamais. Tout s'éteint tout seul (durées plafonnées côté service). Chaque commande est inscrite au journal d'audit.
 */
class LightController extends Controller
{
    public const ERRORS = [
        'unsupported' => 'Cette caméra ne propose pas cette fonction.',
        'auth' => 'Identifiants de la caméra refusés pour le pilotage Tapo (compte caméra).',
        'network' => 'Caméra injoignable pour le pilotage Tapo.',
        'timeout' => 'La caméra n\'a pas répondu à temps.',
        'failed' => 'La caméra a refusé la commande.',
        'locked' => 'La caméra a suspendu temporairement l\'accès local après des identifiants refusés : patientez une demi-heure sans réessayer.',
        'disabled' => 'Le pilotage de la lumière n\'est pas activé pour cette caméra (écran Caméras).',
    ];

    public function __construct(private readonly CoreClient $core)
    {
    }

    public function info(Request $request, Camera $camera): JsonResponse
    {
        abort_unless(CameraAccess::can($request->user(), $camera->id, 'ptz'), 403);
        try {
            [$code, $d] = $this->core->get("/light/{$camera->id}/info", 30);
        } catch (CoreUnavailable) {
            return response()->json(['available' => false, 'light' => null, 'siren' => false, 'on' => null, 'error' => 'network']);
        }
        if ($code !== 200) {
            return response()->json(['available' => false, 'light' => null, 'siren' => false, 'on' => null, 'error' => 'failed']);
        }

        return response()->json(['available' => (bool) ($d['available'] ?? false), 'light' => $d['light'] ?? null, 'siren' => (bool) ($d['siren'] ?? false), 'on' => $d['on'] ?? null, 'error' => $d['error'] ?? null])
            ->header('Cache-Control', 'private, no-store');
    }

    public function light(Request $request, Camera $camera): JsonResponse
    {
        return $this->command($request, $camera, 'light', 5, 900);
    }

    public function siren(Request $request, Camera $camera): JsonResponse
    {
        return $this->command($request, $camera, 'siren', 3, 60);
    }

    private function command(Request $request, Camera $camera, string $what, int $min, int $max): JsonResponse
    {
        abort_unless(CameraAccess::can($request->user(), $camera->id, 'ptz'), 403);
        $d = $request->validate(['on' => ['required', 'boolean'], 'seconds' => ['nullable', 'integer', "between:$min,$max"]]);
        try {
            [$code, $r] = $this->core->post("/light/{$camera->id}/$what", ['on' => (bool) $d['on'], 'seconds' => $d['seconds'] ?? null], 40);
        } catch (CoreUnavailable) {
            return response()->json(['ok' => false, 'message' => 'Le service de caméras est injoignable.'], 503);
        }
        $me = $request->user();
        if ($code !== 200 || ! ($r['ok'] ?? false)) {
            $c = (string) ($r['code'] ?? 'failed');
            Audit::record("{$what}_failed", $me->id, $me->login, "caméra {$camera->id} : $c");

            return response()->json(['ok' => false, 'code' => $c, 'message' => self::ERRORS[$c] ?? self::ERRORS['failed']], 502);
        }
        Audit::record($what.($d['on'] ? '_on' : '_off'), $me->id, $me->login, "caméra {$camera->id}".($d['on'] ? ' pour '.(int) ($r['off_in'] ?? 0).' s' : ''));

        return response()->json(['ok' => true, 'on' => (bool) $d['on'], 'off_in' => (int) ($r['off_in'] ?? 0)]);
    }

    /** Activation par caméra (administrateurs) : tant qu'elle est coupée, le panneau n'adresse AUCUNE requête Tapo à la caméra. */
    public function setup(Request $request, Camera $camera): JsonResponse
    {
        $d = $request->validate(['enabled' => ['required', 'boolean']]);
        $camera->forceFill(['light' => ['enabled' => (bool) $d['enabled']]])->save();
        Audit::record('light_setting', $request->user()->id, $request->user()->login, "caméra {$camera->id} : ".($d['enabled'] ? 'activé' : 'désactivé'));
        $sync = \App\Support\CameraSync::push($this->core);

        return response()->json(['ok' => true, 'sync' => $sync['ok']]);
    }
}
