<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraSync;
use App\Support\CoreClient;
use App\Support\CoreUnavailable;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Réglages d'enregistrement (administrateurs). Les modes « event » et « schedule » arrivent avec la détection de mouvement. */
class RecordingAdminController extends Controller
{
    public function __construct(private readonly CoreClient $core)
    {
    }

    public function camera(Request $request, Camera $camera): JsonResponse
    {
        $d = $request->validate(['mode' => ['required', 'in:off,continuous'], 'audio' => ['required', 'boolean']]);
        $camera->forceFill(['record_mode' => $d['mode'], 'record_audio' => $d['audio']])->save();
        Audit::record('record_mode', $request->user()->id, $request->user()->login, "caméra {$camera->id} : {$d['mode']}".($d['audio'] ? ' + audio' : ''));
        $sync = CameraSync::push($this->core);

        return response()->json(['ok' => true, 'sync' => $sync['ok']]);
    }

    /** Détection de mouvement : activation, sensibilité, avant/après d'un événement, zones actives et masques de confidentialité (rectangles normalisés). */
    public function detection(Request $request, Camera $camera): JsonResponse
    {
        $rect = ['array', 'size:4'];
        $d = $request->validate([
            'enabled' => ['required', 'boolean'], 'sensitivity' => ['required', 'integer', 'between:1,10'], 'pre_s' => ['required', 'integer', 'between:0,30'], 'post_s' => ['required', 'integer', 'between:0,120'],
            'zones' => ['nullable', 'array', 'max:16'], 'zones.*' => $rect, 'zones.*.*' => ['numeric', 'between:0,1'],
            'masks' => ['nullable', 'array', 'max:16'], 'masks.*' => $rect, 'masks.*.*' => ['numeric', 'between:0,1'],
        ]);
        $camera->forceFill(['detect' => ['enabled' => $d['enabled'], 'sensitivity' => $d['sensitivity'], 'zones' => $d['zones'] ?? [], 'masks' => $d['masks'] ?? []],
            'pre_roll_s' => $d['pre_s'], 'post_roll_s' => $d['post_s']])->save();
        Audit::record('detection_changed', $request->user()->id, $request->user()->login, "caméra {$camera->id} : ".($d['enabled'] ? 'active, sensibilité '.$d['sensitivity'] : 'désactivée'));
        $sync = CameraSync::push($this->core);

        return response()->json(['ok' => true, 'sync' => $sync['ok']]);
    }

    /** Image actuelle d'une caméra (flux secondaire), pour dessiner zones et masques. Administrateurs seulement. */
    public function preview(Camera $camera)
    {
        try {
            [$code, $r] = $this->core->get("/camera/{$camera->id}/frame", 30);
        } catch (CoreUnavailable) {
            return response()->json(['error' => 'Service de caméras injoignable.'], 503);
        }
        $jpg = $code === 200 ? base64_decode((string) ($r['jpeg_b64'] ?? ''), true) : false;
        if (! $jpg || ! str_starts_with($jpg, "\xff\xd8")) {
            return response()->json(['error' => 'Aucune image reçue de la caméra.'], 502);
        }

        return response($jpg, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function retention(Request $request): JsonResponse
    {
        $d = $request->validate(['retention_days' => ['required', 'integer', 'between:1,365']]);
        Settings::set('retention_days', (string) $d['retention_days']);
        Audit::record('retention_changed', $request->user()->id, $request->user()->login, $d['retention_days'].' jours');

        return response()->json(['ok' => true]);
    }

    public function status(): JsonResponse
    {
        try {
            [$code, $d] = $this->core->get('/rec/status');
        } catch (CoreUnavailable) {
            return response()->json(['error' => 'nvr-core injoignable'], 503);
        }

        return response()->json($d, $code);
    }
}
