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
        $d = $request->validate([
            'mode' => ['required', 'in:off,continuous,event,schedule'], 'audio' => ['required', 'boolean'],
            'schedule' => ['nullable', 'array'], 'schedule.windows' => ['nullable', 'array', 'max:28'],
            'schedule.windows.*.days' => ['required', 'array', 'min:1', 'max:7'], 'schedule.windows.*.days.*' => ['integer', 'between:1,7'],
            'schedule.windows.*.from' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'], 'schedule.windows.*.to' => ['required', 'regex:/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/', 'different:schedule.windows.*.from'],
            'schedule.windows.*.mode' => ['required', 'in:continuous,event'],
        ]);
        $windows = array_values($d['schedule']['windows'] ?? ($camera->record_schedule['windows'] ?? []));
        if ($d['mode'] === 'schedule' && $windows === []) {
            return response()->json(['message' => 'Ajoutez au moins une plage horaire au planning.'], 422);
        }
        $needsDetection = $d['mode'] === 'event' || ($d['mode'] === 'schedule' && collect($windows)->contains(fn ($w) => $w['mode'] === 'event'));
        if ($needsDetection && ! ($camera->detect['enabled'] ?? false)) {
            return response()->json(['message' => 'L\'enregistrement sur événement a besoin de la détection de mouvement : activez-la d\'abord pour cette caméra.'], 422);
        }
        $fill = ['record_mode' => $d['mode'], 'record_audio' => $d['audio']];
        if (array_key_exists('schedule', $d) && $d['schedule'] !== null) {
            $fill['record_schedule'] = ['windows' => array_map(fn ($w) => ['days' => array_values(array_unique(array_map('intval', $w['days']))), 'from' => $w['from'], 'to' => $w['to'], 'mode' => $w['mode']], $windows)];
        }
        $camera->forceFill($fill)->save();
        Audit::record('record_mode', $request->user()->id, $request->user()->login, "caméra {$camera->id} : {$d['mode']}".($d['audio'] ? ' + audio' : ''));
        $sync = CameraSync::push($this->core);

        return response()->json(['ok' => true, 'sync' => $sync['ok']]);
    }

    /** Détection de mouvement : activation, sensibilité, avant/après d'un événement, zones actives et masques de confidentialité (formes libres : polygones normalisés ; anciens rectangles acceptés, enregistrés en polygones). */
    public function detection(Request $request, Camera $camera): JsonResponse
    {
        $d = $request->validate([
            'enabled' => ['required', 'boolean'], 'sensitivity' => ['required', 'integer', 'between:1,10'], 'pre_s' => ['required', 'integer', 'between:0,30'], 'post_s' => ['required', 'integer', 'between:0,120'],
            'zones' => ['nullable', 'array', 'max:16'], 'zones.*' => [\App\Support\Regions::rule('zones')],
            'masks' => ['nullable', 'array', 'max:16'], 'masks.*' => [\App\Support\Regions::rule('masques')],
        ]);
        $usesEvents = $camera->record_mode === 'event' || ($camera->record_mode === 'schedule' && collect($camera->record_schedule['windows'] ?? [])->contains(fn ($w) => ($w['mode'] ?? '') === 'event'));
        if (! $d['enabled'] && $usesEvents) {
            return response()->json(['message' => 'Cette caméra enregistre sur événement : changez d\'abord son mode d\'enregistrement avant de désactiver la détection.'], 422);
        }
        $fill = ['detect' => ['enabled' => $d['enabled'], 'sensitivity' => $d['sensitivity'], 'zones' => \App\Support\Regions::normalize($d['zones'] ?? []), 'masks' => \App\Support\Regions::normalize($d['masks'] ?? [])],
            'pre_roll_s' => $d['pre_s'], 'post_roll_s' => $d['post_s']];
        if ((int) ($camera->detect['sensitivity'] ?? 5) !== (int) $d['sensitivity']) {
            // Réglage manuel : c'est la nouvelle « base » du réglage automatique de l'IA, qui repart de zéro (proposition en attente annulée, délai de 24 h).
            $ai = \App\Support\Ai::camera($camera->ai);
            $ai['tune_baseline'] = (int) $d['sensitivity'];
            $ai['tune_last_at'] = now('UTC')->format('Y-m-d\TH:i:s\Z');
            $fill['ai'] = $ai;
            \Illuminate\Support\Facades\DB::table('ai_tuning')->where('camera_id', $camera->id)->where('status', 'pending')->update(['status' => 'dismissed']);
        }
        $camera->forceFill($fill)->save();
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

    /**
     * Purge TOTALE des enregistrements et événements LOCAUX (irréversible). Confirmation à saisir : « PURGER », et « PURGER TOUT » si les éléments verrouillés sont inclus.
     * Le travail est fait par nvr-core (le processus web n'a aucun droit d'écriture sur le volume). La copie hors site n'est JAMAIS touchée.
     */
    public function purgeAll(Request $request): JsonResponse
    {
        $d = $request->validate(['include_locked' => ['required', 'boolean'], 'confirm' => ['required', 'string', 'max:20']]);
        $need = $d['include_locked'] ? 'PURGER TOUT' : 'PURGER';
        if (! hash_equals($need, trim((string) $d['confirm']))) {
            return response()->json(['message' => 'Confirmation incorrecte : saisissez exactement « '.$need.' ».'], 422);
        }
        try {
            [$code, $r] = $this->core->post('/purge/all', ['include_locked' => (bool) $d['include_locked']]);
        } catch (CoreUnavailable) {
            return response()->json(['message' => 'nvr-core injoignable : rien n\'a été supprimé.'], 503);
        }
        if ($code === 409) {
            return response()->json(['message' => 'Une purge est déjà en cours.'], 409);
        }
        if ($code >= 300) {
            return response()->json(['message' => 'Purge refusée par le service ('.($r['error'] ?? $code).').'], 502);
        }
        Audit::record('purge_all', $request->user()->id, $request->user()->login, $d['include_locked'] ? 'avec les éléments verrouillés' : 'sans les éléments verrouillés');

        return response()->json(['ok' => true]);
    }

    public function purgeStatus(): JsonResponse
    {
        try {
            [$code, $r] = $this->core->get('/purge/status', 5);
        } catch (CoreUnavailable) {
            return response()->json(['state' => 'unavailable'], 503);
        }

        return response()->json($code === 200 ? $r : ['state' => 'unavailable'])->header('Cache-Control', 'private, no-store');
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
