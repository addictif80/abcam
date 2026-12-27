<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\BackupStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Sauvegarde hors site : état et déclenchement (super-administrateur, connexion récente). La configuration du dépôt se fait en ligne de commande (root) : ses secrets ne passent jamais par le web. */
class BackupAdminController extends Controller
{
    private const LABELS = ['run' => 'Sauvegarde', 'check' => 'Contrôle du dépôt', 'restore-test' => 'Essai de restauration', 'verify' => 'Vérification d\'intégrité'];

    public function page()
    {
        $s = BackupStatus::read();

        return view('admin.backup', ['s' => $s, 'alerts' => BackupStatus::alerts($s), 'configured' => ! empty($s['configured']), 'tz' => config('nvr.timezone'), 'labels' => self::LABELS]);
    }

    public function state(): JsonResponse
    {
        $s = BackupStatus::read();

        return response()->json(['status' => $s, 'alerts' => BackupStatus::alerts($s)])->header('Cache-Control', 'private, no-store');
    }

    public function action(Request $request): JsonResponse
    {
        $d = $request->validate(['action' => ['required', 'in:'.implode(',', BackupStatus::ACTIONS)]]);
        if (empty(BackupStatus::read()['configured'])) {
            return response()->json(['message' => 'La sauvegarde n\'est pas encore configurée : lancez « python -m nvr_core.backup setup » sur la machine (voir docs/SAUVEGARDE.md).'], 409);
        }
        if (! BackupStatus::request($d['action'])) {
            return response()->json(['message' => 'Une demande identique est déjà en attente, ou le service de sauvegarde est inaccessible.'], 409);
        }
        Audit::record('backup_requested', $request->user()->id, $request->user()->login, $d['action']);

        return response()->json(['ok' => true, 'message' => self::LABELS[$d['action']].' demandé(e) : le résultat apparaîtra ici dans quelques minutes.']);
    }
}
