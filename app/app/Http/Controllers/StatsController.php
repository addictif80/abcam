<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Models\User;
use App\Support\Ai;
use App\Support\CameraAccess;
use App\Support\StatsRollup;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Statistiques. Détections : cumuls `stats_daily` (survivent à la rétention), limités aux caméras que la personne a le droit de voir.
 * Utilisation (connexions, visionnage, sécurité) : administrateurs seulement ; consommation de l'IA : super-administrateur seulement.
 */
class StatsController extends Controller
{
    private const TYPES = ['person', 'vehicle', 'animal', 'package', 'motion'];

    private const RANGES = ['24h' => 1, '7j' => 7, '30j' => 30, '90j' => 90];

    public function page(Request $request)
    {
        return view('stats', ['admin' => $request->user()->isAdmin(), 'super' => $request->user()->isSuperAdmin(), 'tz' => config('nvr.timezone')]);
    }

    public function data(Request $request): JsonResponse
    {
        $d = $request->validate(['range' => ['required', 'in:24h,7j,30j,90j']]);
        $user = $request->user();
        $tz = (string) config('nvr.timezone');
        if (Cache::add('stats:rollup', 1, 60)) {
            StatsRollup::run();                                               // les cumuls du jour sont à jour à la minute près
        }
        $ids = CameraAccess::visibleIds($user);
        $names = Camera::whereIn('id', $ids)->pluck('name', 'id')->all();
        $now = CarbonImmutable::now($tz)->locale('fr');
        $days = self::RANGES[$d['range']];
        $hourly = $d['range'] === '24h';
        $start = $hourly ? $now->subHours(23)->startOfHour() : $now->subDays($days - 1)->startOfDay();
        $prevStart = $hourly ? $start->subHours(24) : $start->subDays($days);

        $rows = DB::table('stats_daily')->whereIn('camera_id', $ids)->where('day', '>=', $prevStart->format('Y-m-d'))->get();
        $inRange = fn ($r) => CarbonImmutable::parse($r->day, $tz)->setTime((int) $r->hour, 0)->greaterThanOrEqualTo($start);
        $cur = $rows->filter($inRange);
        $prev = $rows->reject($inRange)->filter(fn ($r) => CarbonImmutable::parse($r->day, $tz)->setTime((int) $r->hour, 0)->greaterThanOrEqualTo($prevStart));

        $sum = fn ($c) => ['events' => (int) $c->sum('events'), 'duration_s' => (int) $c->sum('duration_s'), 'conf' => $c->sum('events') ? round($c->sum('conf_sum') / $c->sum('events')) : null,
            'ai_done' => (int) $c->sum('ai_done'), 'ai_none' => (int) $c->sum('ai_none'), 'ai_failed' => (int) $c->sum('ai_failed')];
        $totals = $sum($cur);
        $totals['prev_events'] = (int) $prev->sum('events');
        $totals['by_type'] = collect(self::TYPES)->mapWithKeys(fn ($t) => [$t => (int) $cur->where('type', $t)->sum('events')])->all();
        $judged = $totals['ai_done'] + $totals['ai_none'];
        $totals['false_rate'] = $judged > 0 ? round(100 * $totals['ai_none'] / $judged) : null;

        // Série : par heure (24 h) ou par jour.
        $series = [];
        if ($hourly) {
            for ($i = 0; $i < 24; $i++) {
                $t = $start->addHours($i);
                $series[$t->format('Y-m-d H')] = ['t' => $t->format('Y-m-d\TH:00'), 'label' => $t->format('H\h'), 'events' => 0, 'by_type' => array_fill_keys(self::TYPES, 0)];
            }
        } else {
            for ($i = 0; $i < $days; $i++) {
                $t = $start->addDays($i);
                $series[$t->format('Y-m-d')] = ['t' => $t->format('Y-m-d'), 'label' => $t->isoFormat('dd D'), 'events' => 0, 'by_type' => array_fill_keys(self::TYPES, 0)];
            }
        }
        foreach ($cur as $r) {
            $k = $hourly ? $r->day.' '.str_pad((string) $r->hour, 2, '0', STR_PAD_LEFT) : $r->day;
            if (isset($series[$k])) {
                $series[$k]['events'] += $r->events;
                $series[$k]['by_type'][$r->type] = ($series[$k]['by_type'][$r->type] ?? 0) + $r->events;
            }
        }
        // Chaleur : jour de la semaine (lundi = 0) × heure ; par caméra.
        $heat = array_fill(0, 7, array_fill(0, 24, 0));
        foreach ($cur as $r) {
            $heat[CarbonImmutable::parse($r->day, $tz)->dayOfWeekIso - 1][(int) $r->hour] += $r->events;
        }
        $byHour = array_fill(0, 24, 0);
        foreach ($cur as $r) {
            $byHour[(int) $r->hour] += $r->events;
        }
        $byCam = $cur->groupBy('camera_id')->map(fn ($g, $cid) => ['id' => (int) $cid, 'name' => $names[$cid] ?? 'Caméra', 'events' => (int) $g->sum('events'),
            'by_type' => collect(self::TYPES)->mapWithKeys(fn ($t) => [$t => (int) $g->where('type', $t)->sum('events')])->all()])->sortByDesc('events')->values()->all();
        $peakHour = array_keys($byHour, max($byHour))[0] ?? null;
        $busy = collect($series)->sortByDesc('events')->first();

        $out = ['range' => $d['range'], 'tz' => $tz, 'from' => $start->format('c'), 'hourly' => $hourly, 'totals' => $totals, 'series' => array_values($series), 'heat' => $heat, 'by_hour' => $byHour,
            'by_camera' => $byCam, 'peak_hour' => $totals['events'] > 0 ? $peakHour : null, 'busiest' => $busy && $busy['events'] > 0 ? ['label' => $busy['label'], 'events' => $busy['events']] : null,
            'retention_days' => max(1, (int) \App\Support\Settings::get('retention_days', '7')), 'since' => DB::table('stats_daily')->min('day')];

        if ($user->isAdmin()) {
            $out['users'] = $this->users($start, $prevStart, $now, $tz, $hourly, $days);
        }
        if ($user->isSuperAdmin()) {
            $out['ai'] = $this->ai($start, $tz, $days);
        }

        return response()->json($out)->header('Cache-Control', 'private, no-store');
    }

    private function users(CarbonImmutable $start, CarbonImmutable $prevStart, CarbonImmutable $now, string $tz, bool $hourly, int $days): array
    {
        $from = $start->utc()->format('Y-m-d H:i:s');
        $audit = DB::table('audit_log')->where('created_at', '>=', $prevStart->utc()->format('Y-m-d H:i:s'))
            ->whereIn('action', ['login_ok', 'login_persistent', 'login_failed', 'login_blocked', 'totp_failed', 'login_code_failed', 'stream_denied', 'export_started', 'snapshot', 'bookmark_added', 'login_recovery_code'])
            ->get(['created_at', 'user_id', 'action']);
        $cur = $audit->filter(fn ($a) => $a->created_at >= $from);
        $ok = fn ($a) => in_array($a->action, ['login_ok', 'login_persistent'], true);
        $fail = fn ($a) => in_array($a->action, ['login_failed', 'login_blocked', 'totp_failed', 'login_code_failed'], true);
        $byDay = [];
        foreach ($cur as $a) {
            $k = CarbonImmutable::parse($a->created_at, 'UTC')->setTimezone($tz)->format($hourly ? 'Y-m-d H' : 'Y-m-d');
            $byDay[$k] ??= ['ok' => 0, 'fail' => 0];
            $ok($a) ? $byDay[$k]['ok']++ : ($fail($a) ? $byDay[$k]['fail']++ : null);
        }
        $series = [];
        for ($i = 0; $i < ($hourly ? 24 : $days); $i++) {
            $t = $hourly ? $start->addHours($i) : $start->addDays($i);
            $k = $t->format($hourly ? 'Y-m-d H' : 'Y-m-d');
            $series[] = ['label' => $hourly ? $t->format('H\h') : $t->isoFormat('dd D'), 'ok' => $byDay[$k]['ok'] ?? 0, 'fail' => $byDay[$k]['fail'] ?? 0];
        }
        $usage = DB::table('usage_daily')->where('day', '>=', $start->format('Y-m-d'))->get();
        $last = DB::table('audit_log')->whereIn('action', ['login_ok', 'login_persistent'])->groupBy('user_id')->selectRaw('user_id, max(created_at) as at')->pluck('at', 'user_id');
        $devices = DB::table('user_devices')->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');
        $names = Camera::pluck('name', 'id')->all();
        $list = User::orderBy('login')->get()->map(function (User $u) use ($cur, $ok, $usage, $last, $devices, $names, $tz) {
            $mine = $cur->where('user_id', $u->id);
            $uu = $usage->where('user_id', $u->id);
            $top = $uu->where('kind', 'live')->groupBy('camera_id')->map(fn ($g) => $g->sum('minutes'))->sortDesc();
            $l = $last[$u->id] ?? null;

            return ['id' => $u->id, 'login' => $u->login, 'role' => $u->role, 'source' => $u->source, 'disabled' => $u->isDisabled(), 'devices' => (int) ($devices[$u->id] ?? 0),
                'last_login' => $l ? CarbonImmutable::parse($l, 'UTC')->setTimezone($tz)->format('c') : null, 'logins' => $mine->filter($ok)->count(),
                'live_min' => (int) $uu->where('kind', 'live')->sum('minutes'), 'play_min' => (int) $uu->where('kind', 'playback')->sum('minutes'),
                'actions' => $mine->whereIn('action', ['export_started', 'snapshot', 'bookmark_added'])->count(), 'top_camera' => $top->isNotEmpty() ? ($names[$top->keys()->first()] ?? null) : null];
        })->sortByDesc(fn ($u) => $u['live_min'] + $u['play_min'] + $u['logins'])->values()->all();
        $camMin = $usage->groupBy('camera_id')->map(fn ($g, $cid) => ['name' => $names[$cid] ?? 'Caméra', 'live' => (int) $g->where('kind', 'live')->sum('minutes'), 'playback' => (int) $g->where('kind', 'playback')->sum('minutes')])->sortByDesc(fn ($c) => $c['live'] + $c['playback'])->values()->all();
        $prevOk = $audit->filter(fn ($a) => $a->created_at < $from && $ok($a))->count();

        return ['series' => $series, 'list' => $list, 'cameras' => $camMin,
            'kpi' => ['logins' => $cur->filter($ok)->count(), 'prev_logins' => $prevOk, 'active_users' => $cur->filter($ok)->pluck('user_id')->unique()->count(), 'accounts' => User::count(),
                'failed' => $cur->filter($fail)->count(), 'denied' => $cur->where('action', 'stream_denied')->count(), 'recovery' => $cur->where('action', 'login_recovery_code')->count(),
                'live_min' => (int) $usage->where('kind', 'live')->sum('minutes'), 'play_min' => (int) $usage->where('kind', 'playback')->sum('minutes'), 'devices' => (int) DB::table('user_devices')->count()]];
    }

    private function ai(CarbonImmutable $start, string $tz, int $days): array
    {
        $u = DB::table('ai_usage')->where('day', '>=', $start->format('Y-m-d'))->get();
        $judged = (int) $u->sum('ok') + (int) $u->sum('none');
        $state = Ai::state();

        return ['enabled' => Ai::enabled(), 'requests' => (int) $u->sum('requests'), 'images' => (int) $u->sum('images'), 'ok' => (int) $u->sum('ok'), 'none' => (int) $u->sum('none'), 'failed' => (int) $u->sum('failed'),
            'skipped' => (int) $u->sum('skipped'), 'avg_ms' => $judged ? (int) round($u->sum('latency_ms') / $judged) : null, 'quota' => Ai::quota(), 'credit_used' => $state['credit_used'] ?? null, 'credit_limit' => $state['credit_limit'] ?? null];
    }
}
