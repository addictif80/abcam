<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Ai;
use App\Support\AiTuner;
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
            'settings' => ['enabled' => Settings::get('ai_enabled', '0') === '1', 'model' => Ai::model(), 'quota' => Ai::quota(), 'key_set' => Settings::has('ai_api_key'),
                'provider' => Ai::provider(), 'local_model' => Ai::localModel(), 'local_conf' => Ai::localConf(), 'local_models' => Ai::LOCAL_MODELS],
            'state' => Ai::state(), 'live' => $live, 'tz' => config('nvr.timezone'), 'codes' => Ai::CODES,
            'today' => ['requests' => (int) $usage->where('day', $today)->sum('requests'), 'images' => (int) $usage->where('day', $today)->sum('images'), 'ok' => (int) $usage->where('day', $today)->sum('ok'),
                'none' => (int) $usage->where('day', $today)->sum('none'), 'failed' => (int) $usage->where('day', $today)->sum('failed'), 'skipped' => (int) $usage->where('day', $today)->sum('skipped')],
            'days' => $usage->groupBy('day')->map(fn ($g, $d) => ['day' => $d, 'requests' => (int) $g->sum('requests'), 'images' => (int) $g->sum('images'), 'ok' => (int) $g->sum('ok') + (int) $g->sum('none'), 'failed' => (int) $g->sum('failed')])->sortKeysDesc()->values()->all(),
            'cameras' => $cams->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'ai' => Ai::camera($c->ai), 'masks' => count($c->detect['masks'] ?? []), 'zones' => count($c->detect['zones'] ?? []), 'tune' => $this->tuning($c)])->values()->all(),
            'log' => $log,
        ]);
    }

    private function modelRule(): array
    {
        return ['required', 'string', 'regex:/^[A-Za-z0-9._:\/-]{1,60}$/'];
    }

    public function save(Request $request): JsonResponse
    {
        $provider = $request->input('provider') === 'local' ? 'local' : '1min';                       // absent ou inconnu : 1min.ai (comportement d'origine)
        $d = $request->validate(['enabled' => ['required', 'boolean'], 'provider' => ['nullable', 'in:1min,local'], 'model' => $provider === '1min' ? $this->modelRule() : ['nullable', 'string', 'regex:/^[A-Za-z0-9._:\/-]{0,60}$/'],
            'daily_quota' => ['required', 'integer', 'between:0,100000'], 'api_key' => ['nullable', 'string', 'max:300', 'regex:/^[\x21-\x7e]+$/'],
            'local_model' => ['nullable', 'in:'.implode(',', array_keys(Ai::LOCAL_MODELS))], 'local_conf' => ['nullable', 'integer', 'between:20,90']]);
        $key = trim((string) ($d['api_key'] ?? ''));
        if ($d['enabled'] && $provider === '1min' && $key === '' && ! Settings::has('ai_api_key')) {
            return response()->json(['message' => 'Saisissez la clé API 1min.ai avant d\'activer l\'analyse.'], 422);
        }
        Settings::set('ai_enabled', $d['enabled'] ? '1' : '0');
        Settings::set('ai_provider', $provider);
        if (! empty($d['model'])) {
            Settings::set('ai_model', $d['model']);
        }
        Settings::set('ai_daily_quota', (string) $d['daily_quota']);
        if ($provider === 'local') {
            Settings::set('ai_local_model', $d['local_model'] ?? 'yolox_s');
            Settings::set('ai_local_conf', (string) ($d['local_conf'] ?? 45));
        }
        if ($key !== '') {
            Settings::set('ai_api_key', $key, true);
        }
        // Passer au service tiers : les caméras activées seulement « en local » n'ont pas reconnu l'envoi d'images à un tiers. Elles n'enverront RIEN tant que ce n'est pas fait (Ai::effective).
        $needAck = $provider === '1min' && $d['enabled'] ? Camera::all()->filter(fn ($c) => Ai::camera($c->ai)['enabled'] && empty(Ai::camera($c->ai)['ack_at']))->count() : 0;
        Audit::record('ai_settings_changed', $request->user()->id, $request->user()->login, ($d['enabled'] ? 'activée' : 'désactivée').', fournisseur '.($provider === 'local' ? 'local ('.($d['local_model'] ?? 'yolox_s').', seuil '.($d['local_conf'] ?? 45).' %)' : '1min.ai, modèle '.($d['model'] ?? '')).', quota '.$d['daily_quota'].'/jour'.($key !== '' ? ', clé remplacée' : ''));
        $sync = CameraSync::push($this->core);

        return response()->json(['ok' => true, 'sync' => $sync['ok'], 'needs_ack' => $needAck]);
    }

    /** Test : service tiers = une requête TEXTE minimale (aucune image) avec la clé saisie ou enregistrée ; modèle local = fichier présent, intact, chargé, une analyse d'essai (rien ne sort). */
    public function test(Request $request): JsonResponse
    {
        if ($request->input('provider') === 'local') {
            $d = $request->validate(['local_model' => ['nullable', 'in:'.implode(',', array_keys(Ai::LOCAL_MODELS))]]);
            try {
                [$code, $r] = $this->core->post('/ai/test', ['provider' => 'local', 'local_model' => $d['local_model'] ?? 'yolox_s'], 120);
            } catch (CoreUnavailable) {
                return response()->json(['ok' => false, 'message' => 'Le service nvr-core est injoignable.']);
            }
            Audit::record('ai_test', $request->user()->id, $request->user()->login, 'local '.(($r['ok'] ?? false) ? 'ok' : (string) ($r['code'] ?? 'erreur')));
            if ($code === 200 && ($r['ok'] ?? false)) {
                return response()->json(['ok' => true, 'latency_ms' => $r['latency_ms'] ?? null, 'model' => $r['model'] ?? null, 'local' => true]);
            }

            return response()->json(['ok' => false, 'message' => Ai::CODES['model'], 'code' => $r['code'] ?? 'model']);
        }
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

    /** Données du réglage automatique pour l'écran : taux de fausses alertes, sensibilité, proposition en attente, historique, zone suspecte. */
    private function tuning(Camera $c): array
    {
        $week = AiTuner::stats($c->id, \Carbon\CarbonImmutable::now('UTC')->subDays(7));
        $cfg = Ai::camera($c->ai);
        $pending = DB::table('ai_tuning')->where('camera_id', $c->id)->where('status', 'pending')->where('action', '!=', 'mask')->orderByDesc('id')->first();
        $hist = DB::table('ai_tuning')->where('camera_id', $c->id)->where('status', 'applied')->orderByDesc('id')->limit(5)->get()
            ->map(fn ($h) => ['at' => \Carbon\CarbonImmutable::parse($h->created_at, 'UTC')->format('Y-m-d\TH:i:s\Z'), 'action' => $h->action, 'by' => $h->by, 'from' => $h->from_sens, 'to' => $h->to_sens, 'detail' => $h->detail])->all();

        return ['sensitivity' => (int) ($c->detect['sensitivity'] ?? 5), 'baseline' => $cfg['tune_baseline'], 'detect' => (bool) ($c->detect['enabled'] ?? false), 'week' => $week,
            'pending' => $pending ? ['id' => $pending->id, 'action' => $pending->action, 'from' => $pending->from_sens, 'to' => $pending->to_sens, 'rate' => $pending->false_rate, 'judged' => $pending->judged, 'detail' => $pending->detail] : null,
            'held' => (int) DB::table('notification_log')->where('camera_id', $c->id)->where('outcome', 'skipped:ai-none')->where('created_at', '>=', now('UTC')->subDays(7)->format('Y-m-d H:i:s'))->count(),
            'history' => $hist, 'mask' => AiTuner::maskSuggestion($c->id), 'locked_until' => $cfg['tune_lock_until']];
    }

    /** Activation par caméra : exige la reconnaissance explicite de l'envoi d'images à un tiers (date et auteur conservés). */
    public function camera(Request $request, Camera $camera): JsonResponse
    {
        $d = $request->validate(['enabled' => ['required', 'boolean'], 'images' => ['required', 'integer', 'between:1,3'], 'min_interval_s' => ['required', 'integer', 'between:5,3600'],
            'suppress_none' => ['required', 'boolean'], 'acknowledge' => ['nullable', 'boolean'],
            'gate' => ['nullable', 'boolean'], 'gate_wait_s' => ['nullable', 'integer', 'between:5,60'], 'tune' => ['nullable', 'in:off,suggest,auto']]);
        $cur = Ai::camera($camera->ai);
        $thirdParty = Ai::provider() === '1min';
        $needAck = $thirdParty && $d['enabled'] && (! $cur['enabled'] || empty($cur['ack_at']));         // service tiers : reconnaissance à chaque activation ; modèle local : rien ne sort, aucune case
        if ($needAck && ! ($d['acknowledge'] ?? false)) {
            return response()->json(['message' => 'Cochez la case de reconnaissance : des images de cette caméra seront envoyées à un service tiers.'], 422);
        }
        $tune = $d['tune'] ?? $cur['tune'];
        $new = ['enabled' => $d['enabled'], 'images' => $d['images'], 'min_interval_s' => $d['min_interval_s'], 'suppress_none' => $d['suppress_none'],
            'gate' => (bool) ($d['gate'] ?? $cur['gate']), 'gate_wait_s' => (int) ($d['gate_wait_s'] ?? $cur['gate_wait_s']), 'tune' => $tune,
            // La « base » du réglage automatique est la sensibilité choisie par l'administrateur au moment où on l'active : le réglage ne la dépasse jamais.
            'tune_baseline' => $tune !== 'off' ? ($cur['tune'] === 'off' || $cur['tune_baseline'] === null ? (int) ($camera->detect['sensitivity'] ?? 5) : $cur['tune_baseline']) : null,
            'tune_last_at' => $tune !== 'off' && $cur['tune'] === 'off' ? now('UTC')->format('Y-m-d\TH:i:s\Z') : $cur['tune_last_at'], 'tune_lock_until' => $cur['tune_lock_until'],
            'ack_at' => $needAck ? now('UTC')->format('Y-m-d\TH:i:s\Z') : $cur['ack_at'], 'ack_by' => $needAck ? $request->user()->login : $cur['ack_by']];
        $camera->forceFill(['ai' => $new])->save();
        Audit::record($d['enabled'] ? 'ai_camera_enabled' : 'ai_camera_disabled', $request->user()->id, $request->user()->login, "caméra {$camera->id} : {$d['images']} image(s), délai {$d['min_interval_s']} s, alerte ".(($d['gate'] ?? false) ? 'après analyse' : 'immédiate').", réglage du seuil $tune");
        $sync = CameraSync::push($this->core);

        return response()->json(['ok' => true, 'sync' => $sync['ok'], 'ack_at' => $new['ack_at']]);
    }

    /** Décision de l'administrateur sur une proposition : appliquer / ignorer le changement de sensibilité, ou ignorer la zone de fausses alertes (masque). */
    public function decide(Request $request, Camera $camera): JsonResponse
    {
        $d = $request->validate(['action' => ['required', 'in:apply,dismiss,mask']]);
        $me = $request->user();
        if ($d['action'] === 'mask') {
            $sug = AiTuner::maskSuggestion($camera->id);
            $detect = is_array($camera->detect) ? $camera->detect : [];
            $masks = $detect['masks'] ?? [];
            if (! $sug || count($masks) >= 16) {
                return response()->json(['message' => 'Aucune zone à ignorer pour le moment.'], 422);
            }
            $masks[] = \App\Support\Regions::shape($sug['rect']) ?? $sug['rect'];           // la zone suspecte devient une forme à quatre points, modifiable dans l'éditeur
            $detect['masks'] = $masks;
            $camera->forceFill(['detect' => $detect])->save();
            DB::table('ai_tuning')->insert(['camera_id' => $camera->id, 'action' => 'mask', 'status' => 'applied', 'by' => 'user', 'judged' => $sug['total'], 'false_rate' => $sug['share'], 'detail' => 'zone ignorée '.implode(', ', $sug['rect'])]);
            Audit::record('ai_mask_added', $me->id, $me->login, "caméra {$camera->id} : zone ".implode(', ', $sug['rect']));
        } else {
            $p = DB::table('ai_tuning')->where('camera_id', $camera->id)->where('status', 'pending')->where('action', '!=', 'mask')->orderByDesc('id')->first();
            if (! $p) {
                return response()->json(['message' => 'Aucune proposition en attente.'], 422);
            }
            if ($d['action'] === 'apply') {
                AiTuner::apply($camera, ['action' => $p->action, 'from' => (int) $p->from_sens, 'to' => (int) $p->to_sens, 'rate' => (int) $p->false_rate, 'judged' => (int) $p->judged, 'detail' => (string) $p->detail], 'user', (int) $p->id);
            } else {
                DB::table('ai_tuning')->where('id', $p->id)->update(['status' => 'dismissed']);
                $cfg = Ai::camera($camera->ai);
                $cfg['tune_last_at'] = now('UTC')->format('Y-m-d\TH:i:s\Z');                       // refus : on ne repropose pas avant 24 h
                $camera->forceFill(['ai' => $cfg])->save();
            }
        }
        $sync = CameraSync::push($this->core);

        return response()->json(['ok' => true, 'sync' => $sync['ok'], 'tune' => $this->tuning($camera->fresh())]);
    }
}
