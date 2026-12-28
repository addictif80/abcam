<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Updates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Mises à jour : RÉSERVÉ au super-administrateur et à une connexion récente. Le panneau dépose une demande ; le service root nvr-update l'exécute (voir docs/MISES_A_JOUR.md). */
class UpdateAdminController extends Controller
{
    public function page()
    {
        return view('admin.updates', ['tz' => config('nvr.timezone')]);
    }

    public function state(): JsonResponse
    {
        $st = Updates::status();
        $log = (string) config('nvr.update_state_dir');
        $logFile = rtrim($log, '/').'/log-tail.txt';

        return response()->json(['status' => $st, 'pending' => Updates::pending(), 'stale' => Updates::stale($st), 'log' => is_readable($logFile) ? mb_substr((string) @file_get_contents($logFile), -4000) : ''])->header('Cache-Control', 'private, no-store');
    }

    public function check(Request $request): JsonResponse
    {
        if (Updates::running()) {
            return response()->json(['message' => 'Une opération de mise à jour est déjà en cours.'], 409);
        }
        if (! Updates::request('check', null, $request->user()->login)) {
            return response()->json(['message' => 'Impossible de déposer la demande (service de mise à jour indisponible ?).'], 503);
        }
        Audit::record('update_check', $request->user()->id, $request->user()->login);

        return response()->json(['ok' => true]);
    }

    public function apply(Request $request): JsonResponse
    {
        $d = $request->validate(['version' => ['required', 'string', 'max:20', 'regex:'.Updates::VERSION_RE], 'confirm' => ['required', 'accepted']]);
        $st = Updates::status();
        if (Updates::running($st)) {
            return response()->json(['message' => 'Une opération de mise à jour est déjà en cours.'], 409);
        }
        // Seule la version PROPOSÉE par le service (vérifiée dans le dépôt) peut être demandée : jamais une valeur libre.
        if (($st['available']['version'] ?? null) !== $d['version']) {
            return response()->json(['message' => 'Cette version n\'est pas proposée : relancez la vérification.'], 422);
        }
        if (! empty($st['current']['dirty'])) {
            return response()->json(['message' => 'Le dépôt installé contient des modifications locales : mise à jour refusée.'], 422);
        }
        if (! Updates::request('apply', $d['version'], $request->user()->login)) {
            return response()->json(['message' => 'Impossible de déposer la demande (service de mise à jour indisponible ?).'], 503);
        }
        Audit::record('update_requested', $request->user()->id, $request->user()->login, $d['version']);

        return response()->json(['ok' => true]);
    }
}
