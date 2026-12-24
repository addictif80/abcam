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
            return response('', 401);
        }
        if (now()->timestamp - (int) $request->session()->get('auth.at', 0) > 43200) {
            return response('', 401);
        }
        if (! preg_match('/^cam(\d{1,6})_(main|sub)$/', (string) $request->header('X-Stream-Src'), $m)) {
            return response('', 403);
        }
        // Anti-détournement de WebSocket inter-sites : si une origine est annoncée, elle doit être le domaine du panel.
        $origin = (string) $request->header('Origin');
        if ($origin !== '' && ! $this->originAllowed($origin)) {
            Audit::record('stream_denied', $user->id, $user->login, 'origine '.substr($origin, 0, 100));

            return response('', 403);
        }
        if (! CameraAccess::can($user, (int) $m[1], 'view')) {
            Audit::record('stream_denied', $user->id, $user->login, 'caméra '.$m[1]);

            return response('', 403);
        }

        return response('', 204);
    }

    private function originAllowed(string $origin): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);
        $domain = Settings::get('domain');

        return is_string($host) && $domain !== null && strcasecmp($host, $domain) === 0;
    }
}
