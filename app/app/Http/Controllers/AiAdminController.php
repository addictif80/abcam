<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Ai;
use App\Support\Audit;
use App\Support\CameraSync;
use App\Support\CoreClient;
use App\Support\CoreUnavailable;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Analyse par IA : RÉSERVÉ au super-administrateur (envoi d'images à un tiers, clé facturée) et à une connexion récente (RequireSuperAdmin). */
class AiAdminController extends Controller
{
    public function __construct(private readonly CoreClient $core)
    {
    }

    public function page()
    {
        $today = now((string) config('nvr.timezone'))->format('Y-m-d');
        $usage = DB::table('ai_usage')->where('day', '>=', now((string) config('nvr.timezone'))->subDays(6)->format('Y-m-d'))->get();
        $cams = Camera::orderBy('id')->get();
        $names = $cams->pluck('name', 'id');
        $live = null;
        try {
            [$c, $r] = $this->core->get('/ai/status', 5);
            $live = $c === 200 ? $r : null;
        } catch (CoreUnavailable) {
            $live = null;
        }
        $log = DB::table('ai_log')->orderByDesc('id')->limit(40)->get()->map(fn ($l) => ['at' => $l->created_at, 'camera' => $names[$l->camera_id] ?? ('#'.$l->camera_id), 'event' => $l->event_id,
            'images' => $l->images, 'kb' => (int) round($l->bytes / 1024), 'ms' => $l->latency_ms, 'outcome' => $l->outcome, 'model' => $l->model])->all();

        return view('admin.ai', [
            'settings' => ['enabled' => Settings::get('ai_enabled', '0') === '1', 'model' => Ai::model(), 'quota' => Ai::quota(), 'key_set' => Settings::has('ai_api_key')],
            'state' => Ai::state(), 'live' => $live, 'tz' => config('nvr.timezone'), 'codes' => Ai::CODES,
            'today' => ['requests' => (int) $usage->where('day', $today)->sum('requests'), 'images' => (int) $usage->where('day', $today)->sum('images'), 'ok' => (int) $usage->where('day', $today)->sum('ok'),
                'none' => (int) $usage->where('day', $today)->sum('none'), 'failed' => (int) $usage->where('day', $today)->sum('failed'), 'skipped' => (int) $usage->where('day', $today)->sum('skipped')],
            'days' => $usage->groupBy('day')->map(fn ($g, $d) => ['day' => $d, 'requests' => (int) $g->sum('requests'), 'images' => (int) $g->sum('images'), 'ok' => (int) $g->sum('ok') + (int) $g->sum('none'), 'failed' => (int) $g->sum('failed')])->sortKeysDesc()->values()->all(),
            'cameras' => $cams->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'ai' => Ai::camera($c->ai), 'masks' => count($c->detect['masks'] ?? []), 'zones' => count($c->detect['zones'] ?? [])])->values()->all(),
            'log' => $log,
        ]);
    }

    private function modelRule(): array
    {
        return ['required', 'string', 'regex:/^[A-Za-z0-9._:\/-]{1,60}$/'];
    }

    public function save(Request $request): JsonResponse
    {
        $d = $request->validate(['enabled' => ['required', 'boolean'], 'model' => $this->modelRule(), 'daily_quota' => ['required', 'integer', 'between:0,100000'], 'api_key' => ['nullable', 'string', 'max:300', 'regex:/^[\x21-\x7e]+$/']]);
        $key = trim((string) ($d['api_key'] ?? ''));
        if ($d['enabled'] && $key === '' && ! Settings::has('ai_api_key')) {
            return response()->json(['message' => 'Saisissez la clé API 1min.ai avant d\'activer l\'analyse.'], 422);
        }
        Settings::set('ai_enabled', $d['enabled'] ? '1' : '0');
        Settings::set('ai_model', $d['model']);
        Settings::set('ai_daily_quota', (string) $d['daily_quota']);
        if ($key !== '') {
            Settings::set('ai_api_key', $key, true);
        }
        Audit::record('ai_settings_changed', $request->user()->id, $request->user()->login, ($d['enabled'] ? 'activée' : 'désactivée').', modèle '.$d['model'].', quota '.$d['daily_quota'].'/jour'.($key !== '' ? ', clé remplacée' : ''));
        $sync = CameraSync::push($this->core);

        return response()->json(['ok' => true, 'sync' => $sync['ok']]);
    }

    /** Test de connexion : une requête TEXTE minimale (aucune image) avec la clé saisie ou enregistrée. */
    public function test(Request $request): JsonResponse
    {
        $d = $request->validate(['model' => $this->modelRule(), 'api_key' => ['nullable', 'string', 'max:300', 'regex:/^[\x21-\x7e]+$/']]);
        $key = trim((string) ($d['api_key'] ?? '')) ?: (string) Settings::get('ai_api_key', '');
        if ($key === '') {
            return response()->json(['ok' => false, 'message' => Ai::CODES['config']]);
        }
        try {
            [$code, $r] = $this->core->post('/ai/test', ['api_key' => $key, 'model' => $d['model']], 70);
        } catch (CoreUnavailable) {
            return response()->json(['ok' => false, 'message' => 'Le service nvr-core est injoignable.']);
        }
        Audit::record('ai_test', $request->user()->id, $request->user()->login, ($r['ok'] ?? false) ? 'ok' : (string) ($r['code'] ?? 'erreur'));
        if ($code === 200 && ($r['ok'] ?? false)) {
            return response()->json(['ok' => true, 'latency_ms' => $r['latency_ms'] ?? null, 'model' => $r['model'] ?? null, 'credit_used' => $r['credit_used'] ?? null, 'credit_limit' => $r['credit_limit'] ?? null]);
        }

        return response()->json(['ok' => false, 'message' => Ai::CODES[$r['code'] ?? 'config'] ?? Ai::CODES['config'], 'code' => $r['code'] ?? null]);
    }

    /** Activation par caméra : exige la reconnaissance explicite de l'envoi d'images à un tiers (date et auteur conservés). */
    public function camera(Request $request, Camera $camera): JsonResponse
    {
        $d = $request->validate(['enabled' => ['required', 'boolean'], 'images' => ['required', 'integer', 'between:1,3'], 'min_interval_s' => ['required', 'integer', 'between:5,3600'],
            'suppress_none' => ['required', 'boolean'], 'acknowledge' => ['nullable', 'boolean']]);
        $cur = Ai::camera($camera->ai);
        if ($d['enabled'] && ! $cur['enabled'] && ! ($d['acknowledge'] ?? false)) {
            return response()->json(['message' => 'Cochez la case de reconnaissance : des images de cette caméra seront envoyées à un service tiers.'], 422);
        }
        $new = ['enabled' => $d['enabled'], 'images' => $d['images'], 'min_interval_s' => $d['min_interval_s'], 'suppress_none' => $d['suppress_none'],
            'ack_at' => ($d['enabled'] && ! $cur['enabled']) ? now('UTC')->format('Y-m-d\TH:i:s\Z') : $cur['ack_at'], 'ack_by' => ($d['enabled'] && ! $cur['enabled']) ? $request->user()->login : $cur['ack_by']];
        $camera->forceFill(['ai' => $new])->save();
        Audit::record($d['enabled'] ? 'ai_camera_enabled' : 'ai_camera_disabled', $request->user()->id, $request->user()->login, "caméra {$camera->id} : {$d['images']} image(s), délai {$d['min_interval_s']} s");
        $sync = CameraSync::push($this->core);

        return response()->json(['ok' => true, 'sync' => $sync['ok'], 'ack_at' => $new['ack_at']]);
    }
}
