<?php

namespace App\Http\Controllers;

use App\Support\Crypto;
use App\Support\Display;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Côté ÉCRAN (tablette / télévision), sans compte : page, demande de code, attente de l'appairage, configuration et alertes.
 * Ces routes n'ont ni session ni CSRF (aucun cookie de session n'est créé) : elles sont protégées par le secret de l'écran en attente, ou par le cookie d'écran appairé.
 */
class DisplayController extends Controller
{
    private const PAIRING_TTL_S = 600;

    public function page(Request $request)
    {
        $d = Display::fromRequest($request);

        return response()->view('display', ['paired' => (bool) $d, 'tz' => config('nvr.timezone')])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    /** Demande un code à afficher ; le secret renvoyé n'existe que dans cet écran. */
    public function code(Request $request): JsonResponse
    {
        $this->sameOrigin($request);
        Display::purgeExpired();
        abort_if(DB::table('display_pairings')->count() >= 60 || DB::table('display_pairings')->where('ip', $request->ip())->count() >= 3, 429, 'Trop de demandes en attente.');
        $secret = bin2hex(random_bytes(32));
        for ($i = 0; $i < 5; $i++) {
            $code = Display::newCode();
            try {
                DB::table('display_pairings')->insert(['secret_hash' => hash('sha256', $secret), 'code' => $code, 'ip' => substr((string) $request->ip(), 0, 45), 'expires_at' => now('UTC')->addSeconds(self::PAIRING_TTL_S), 'created_at' => now('UTC')]);

                return response()->json(['code' => Display::formatCode($code), 'secret' => $secret, 'expires_in' => self::PAIRING_TTL_S])->header('Cache-Control', 'no-store');
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                continue;                                                          // collision de code : on en tire un autre
            }
        }
        abort(503);
    }

    /** L'écran attend l'association. Une fois approuvée, le jeton lui est remis UNE fois (cookie) et la demande est supprimée. */
    public function state(Request $request): JsonResponse
    {
        $this->sameOrigin($request);
        $s = $request->validate(['secret' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/']])['secret'];
        $p = DB::table('display_pairings')->where('secret_hash', hash('sha256', $s))->first();
        if (! $p || $p->expires_at < now('UTC')->format('Y-m-d H:i:s')) {
            if ($p) {
                DB::table('display_pairings')->where('id', $p->id)->delete();
            }

            return response()->json(['state' => 'expired'], 410);
        }
        if (! $p->token_enc || ! $p->display_id) {
            return response()->json(['state' => 'waiting'])->header('Cache-Control', 'no-store');
        }
        $token = Crypto::fromConfig()->decrypt($p->token_enc, 'display.pairing.'.$p->id);
        DB::table('display_pairings')->where('id', $p->id)->delete();                  // livré une seule fois
        abort_if($token === null, 410);
        $cookie = Display::cookie($p->display_id.'.'.$token);                // pas d'expiration en pratique (renouvelé à chaque lecture) ; la révocation se fait côté serveur

        return response()->json(['state' => 'paired'])->withCookie($cookie)->header('Cache-Control', 'no-store');
    }

    /** Configuration de l'écran : noms et identifiants de caméras, réglages d'affichage. Jamais d'adresse, d'identifiant ni de chemin de fichier. */
    public function config(Request $request): JsonResponse
    {
        $d = Display::fromRequest($request);
        if (! $d) {
            return response()->json(['error' => 'unauthenticated'], 401)->header('Cache-Control', 'no-store');
        }
        $ids = Display::cameraIds($d);
        $cams = DB::table('cameras')->whereIn('id', $ids)->orderBy('id')->get(['id', 'name'])->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name])->values();

        return response()->json(['name' => $d->name, 'cameras' => $cams, 'config' => Display::config(json_decode((string) $d->config, true)), 'tz' => config('nvr.timezone')])
            ->withCookie(Display::cookie((string) $request->cookie(Display::COOKIE)))->header('Cache-Control', 'no-store');      // cookie renouvelé : l'échéance glisse tant que l'écran est en service
    }

    /** Nouveaux événements des caméras de l'écran (mise en évidence) : identifiants et types seulement. */
    public function alerts(Request $request): JsonResponse
    {
        $d = Display::fromRequest($request);
        if (! $d) {
            return response()->json(['error' => 'unauthenticated'], 401)->header('Cache-Control', 'no-store');
        }
        $since = max(0, (int) $request->query('since_id', 0));
        $ids = Display::cameraIds($d);
        $q = DB::table('events')->whereIn('camera_id', $ids)->orderByDesc('id')->limit(20);
        if ($since > 0) {
            $q->where('id', '>', $since);
        } else {
            $q->where('started_at', '>', now('UTC')->subMinute()->format('Y-m-d H:i:s.v'));
        }
        $rows = $q->get(['id', 'camera_id', 'type'])->map(fn ($e) => ['id' => (int) $e->id, 'camera_id' => (int) $e->camera_id, 'type' => (string) $e->type])->reverse()->values();
        $last = DB::table('events')->whereIn('camera_id', $ids)->max('id');

        return response()->json(['events' => $rows, 'last_id' => (int) ($last ?? 0)])->header('Cache-Control', 'no-store');
    }

    /** Une page d'un autre site ne doit pas pouvoir lancer un appairage depuis le navigateur d'un visiteur. */
    private function sameOrigin(Request $request): void
    {
        $o = (string) $request->headers->get('Origin', '');
        if ($o !== '') {
            $h = parse_url($o, PHP_URL_HOST);
            $req = parse_url('//'.$request->getHost(), PHP_URL_HOST);
            abort_unless(is_string($h) && is_string($req) && strcasecmp($h, $req) === 0, 403);
        }
    }
}
