<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\CameraAccess;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Sous-requête auth_request de Nginx : 204 = autorisé ; 401/403 = refusé. Jamais de redirection.
 * Nginx n'appelle cette route que depuis la location `internal` /_auth/stream.
 */
class StreamAuthController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            // Écran d'affichage appairé (sans compte) : flux des seules caméras choisies, secondaire sauf autorisation explicite du principal.
            $display = \App\Support\Display::fromRequest($request);

            return $display ? $this->forDisplay($request, $display) : response('', 401);
        }
        if (now()->timestamp - (int) $request->session()->get('auth.at', 0) > 43200) {
            return response('', 401);
        }
        if (! \App\Support\Auth\UserGuard::valid($user)) {          // accès retiré dans l'annuaire : plus de flux
            return response('', 401);
        }
        if (! preg_match('/^cam(\d{1,6})_(main|sub)$/', (string) $request->header('X-Stream-Src'), $m)) {
            return response('', 403);
        }
        // Anti-détournement de WebSocket inter-sites : si une origine est annoncée, elle doit être le domaine du panel.
        $origin = (string) $request->header('Origin');
        if ($origin !== '' && ! $this->originAllowed($origin, (string) $request->header('Host'))) {
            Audit::record('stream_denied', $user->id, $user->login, 'origine '.substr($origin, 0, 100));

            return response('', 403);
        }
        if (! CameraAccess::can($user, (int) $m[1], 'view')) {
            Audit::record('stream_denied', $user->id, $user->login, 'caméra '.$m[1]);

            return response('', 403);
        }

        return response('', 204);
    }

    private function forDisplay(Request $request, object $d)
    {
        if (! preg_match('/^cam(\d{1,6})_(main|sub)$/', (string) $request->header('X-Stream-Src'), $m)) {
            return response('', 403);
        }
        $origin = (string) $request->header('Origin');
        $allowedMain = (bool) (\App\Support\Display::config(json_decode((string) $d->config, true))['allow_main']);
        if (($origin !== '' && ! $this->originAllowed($origin, (string) $request->header('Host'))) || ! in_array((int) $m[1], \App\Support\Display::cameraIds($d), true) || ($m[2] === 'main' && ! $allowedMain)) {
            Audit::record('stream_denied', null, 'écran:'.mb_substr($d->name, 0, 40), 'caméra '.$m[1].' '.$m[2]);

            return response('', 403);
        }

        return response('', 204);
    }

    /** L'origine doit être le site lui-même : l'hôte réellement demandé (en-tête Host) ou le domaine configuré. */
    private function originAllowed(string $origin, string $requestHost): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }
        $requested = parse_url('//'.$requestHost, PHP_URL_HOST);
        $domain = Settings::get('domain');

        return (is_string($requested) && strcasecmp($host, $requested) === 0) || ($domain !== null && strcasecmp($host, $domain) === 0);
    }
}
