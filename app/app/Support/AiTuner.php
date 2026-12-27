<?php

namespace App\Support;

use App\Models\Camera;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Règle la SENSIBILITÉ de la détection de mouvement d'après les verdicts de l'IA, sans jamais rien inventer :
 *  - l'IA ne voit que ce que la détection locale lui montre : elle sait qu'une alerte est FAUSSE, jamais qu'une détection a été MANQUÉE.
 *    On ne peut donc corriger que dans le sens « moins sensible », et on revient vers le réglage de l'utilisateur quand les fausses alertes disparaissent ;
 *  - bornes : jamais plus sensible que le réglage de l'utilisateur (la « base »), jamais plus de 3 crans en dessous, jamais sous 2 ;
 *  - un cran à la fois, au plus un changement par 24 h, et seulement avec assez d'événements jugés ;
 *  - garde-fou : si, après une baisse, les détections CONFIRMÉES par l'IA chutent de plus de 60 %, on annule et on suspend 7 jours.
 * Trois modes : off (par défaut), suggest (propose, l'administrateur décide), auto.
 */
final class AiTuner
{
    public const MIN_LOWER = 25;     // événements jugés minimum pour baisser

    public const MIN_RAISE = 40;     // … pour remonter

    public const LOWER_AT = 70;      // % de fausses alertes à partir duquel on baisse

    public const RAISE_AT = 15;      // % en dessous duquel on remonte vers la base

    public const COOLDOWN_H = 24;

    public const MAX_DRIFT = 3;

    public const FLOOR = 2;

    public static function tz(): string
    {
        return (string) config('nvr.timezone');
    }

    /** @return array{judged:int,none:int,done:int,rate:?int} sur la fenêtre donnée (événements dont l'IA a rendu un verdict) */
    public static function stats(int $cameraId, CarbonImmutable $since): array
    {
        $q = DB::table('events')->where('camera_id', $cameraId)->where('started_at', '>=', $since->utc()->format('Y-m-d H:i:s'))->whereIn('ai_status', ['done', 'none']);
        $done = (clone $q)->where('ai_status', 'done')->count();
        $none = (clone $q)->where('ai_status', 'none')->count();
        $j = $done + $none;

        return ['judged' => $j, 'none' => $none, 'done' => $done, 'rate' => $j > 0 ? (int) round(100 * $none / $j) : null];
    }

    /** @return array{action:string,from:int,to:int,rate:int,judged:int,detail:string}|null */
    public static function evaluate(Camera $c, ?CarbonImmutable $now = null): ?array
    {
        $now ??= CarbonImmutable::now('UTC');
        $cfg = Ai::camera($c->ai);
        if (! Ai::cameraActive($c) || $cfg['tune'] === 'off' || empty($c->detect['enabled'])) {
            return null;
        }
        $sens = max(1, min(10, (int) ($c->detect['sensitivity'] ?? 5)));
        $base = (int) ($cfg['tune_baseline'] ?? $sens);
        if ($cfg['tune_lock_until'] && CarbonImmutable::parse($cfg['tune_lock_until'], 'UTC')->greaterThan($now)) {
            return null;
        }
        // Garde-fou : une baisse appliquée il y a au moins 3 jours a-t-elle fait chuter les détections réellement confirmées ?
        $last = DB::table('ai_tuning')->where('camera_id', $c->id)->where('status', 'applied')->whereIn('action', ['lower', 'raise'])->orderByDesc('id')->first();
        if ($last && $last->action === 'lower' && ! $last->checked && CarbonImmutable::parse($last->created_at, 'UTC')->addDays(3)->lessThanOrEqualTo($now)) {
            $t = CarbonImmutable::parse($last->created_at, 'UTC');
            $before = self::stats($c->id, $t->subDays(3))['done'] - self::stats($c->id, $t)['done'];
            $after = self::stats($c->id, $t)['done'];
            DB::table('ai_tuning')->where('id', $last->id)->update(['checked' => true]);
            if ($before >= 15 && $after < 0.4 * $before) {
                return ['action' => 'revert', 'from' => $sens, 'to' => (int) $last->from_sens, 'rate' => 0, 'judged' => $before, 'detail' => "détections confirmées : $before → $after sur 3 jours"];
            }
        }
        if ($cfg['tune_last_at'] && CarbonImmutable::parse($cfg['tune_last_at'], 'UTC')->addHours(self::COOLDOWN_H)->greaterThan($now)) {
            return null;
        }
        $since = $cfg['tune_last_at'] ? max($now->subDays(3), CarbonImmutable::parse($cfg['tune_last_at'], 'UTC')) : $now->subDays(3);
        $s = self::stats($c->id, $since);
        if ($s['rate'] === null) {
            return null;
        }
        if ($s['judged'] >= self::MIN_LOWER && $s['rate'] >= self::LOWER_AT && $sens > max(self::FLOOR, $base - self::MAX_DRIFT)) {
            return ['action' => 'lower', 'from' => $sens, 'to' => $sens - 1, 'rate' => $s['rate'], 'judged' => $s['judged'], 'detail' => "{$s['none']} fausses alertes sur {$s['judged']} événements jugés"];
        }
        if ($s['judged'] >= self::MIN_RAISE && $s['rate'] <= self::RAISE_AT && $sens < $base) {
            return ['action' => 'raise', 'from' => $sens, 'to' => $sens + 1, 'rate' => $s['rate'], 'judged' => $s['judged'], 'detail' => "seulement {$s['none']} fausses alertes sur {$s['judged']} : retour vers votre réglage"];
        }

        return null;
    }

    /** Applique une décision (mode auto, ou confirmation de l'administrateur). */
    public static function apply(Camera $c, array $d, string $by, ?int $pendingId = null): void
    {
        $cfg = Ai::camera($c->ai);
        $detect = is_array($c->detect) ? $c->detect : [];
        $detect['sensitivity'] = $d['to'];
        $cfg['tune_last_at'] = now('UTC')->format('Y-m-d\TH:i:s\Z');
        if ($d['action'] === 'revert') {
            $cfg['tune_lock_until'] = now('UTC')->addDays(7)->format('Y-m-d\TH:i:s\Z');
        }
        $c->forceFill(['detect' => $detect, 'ai' => $cfg])->save();
        $row = ['camera_id' => $c->id, 'action' => $d['action'], 'status' => 'applied', 'by' => $by, 'from_sens' => $d['from'], 'to_sens' => $d['to'], 'false_rate' => $d['rate'], 'judged' => $d['judged'], 'detail' => substr($d['detail'], 0, 160), 'checked' => $d['action'] !== 'lower'];
        if ($pendingId) {
            DB::table('ai_tuning')->where('id', $pendingId)->update(['status' => 'applied', 'by' => $by, 'checked' => $d['action'] !== 'lower', 'created_at' => now('UTC')->format('Y-m-d H:i:s')]);
        } else {
            DB::table('ai_tuning')->insert($row);
        }
        Audit::record('ai_sensitivity_'.$d['action'], null, $by === 'auto' ? 'système' : null, "caméra {$c->id} : {$d['from']} → {$d['to']} ({$d['detail']})");
    }

    /** Passage horaire : applique (auto) ou propose (suggest) pour chaque caméra concernée. @return list<string> */
    public static function run(?CarbonImmutable $now = null): array
    {
        $out = [];
        foreach (Camera::query()->where('enabled', true)->get() as $c) {
            $cfg = Ai::camera($c->ai);
            if ($cfg['tune'] === 'off' || DB::table('ai_tuning')->where('camera_id', $c->id)->where('action', '!=', 'mask')->where('status', 'pending')->exists()) {
                continue;
            }
            $d = self::evaluate($c, $now);
            if (! $d) {
                continue;
            }
            if ($cfg['tune'] === 'auto' || $d['action'] === 'revert') {
                self::apply($c, $d, 'auto');
                $out[] = "caméra {$c->id} : {$d['action']} {$d['from']} → {$d['to']}";
            } else {
                DB::table('ai_tuning')->insert(['camera_id' => $c->id, 'action' => $d['action'], 'status' => 'pending', 'by' => 'auto', 'from_sens' => $d['from'], 'to_sens' => $d['to'], 'false_rate' => $d['rate'], 'judged' => $d['judged'], 'detail' => substr($d['detail'], 0, 160)]);
                $out[] = "caméra {$c->id} : proposition {$d['action']} {$d['from']} → {$d['to']}";
            }
        }

        return $out;
    }

    /**
     * Zone où se concentrent les fausses alertes (arbre, drapeau, projecteur) : centre des cadres des événements « rien reconnu » sur une grille 8 × 6.
     * @return array{rect:array{0:float,1:float,2:float,3:float},count:int,share:int,total:int}|null
     */
    public static function maskSuggestion(int $cameraId, ?CarbonImmutable $now = null): ?array
    {
        $now ??= CarbonImmutable::now('UTC');
        $rows = DB::table('events')->where('camera_id', $cameraId)->where('ai_status', 'none')->whereNotNull('bbox')->where('started_at', '>=', $now->subDays(7)->format('Y-m-d H:i:s'))->pluck('bbox');
        $grid = [];
        $total = 0;
        foreach ($rows as $b) {
            $r = json_decode((string) $b, true);
            if (! is_array($r) || count($r) !== 4) {
                continue;
            }
            $cx = min(0.999, max(0.0, (float) $r[0] + (float) $r[2] / 2));
            $cy = min(0.999, max(0.0, (float) $r[1] + (float) $r[3] / 2));
            $k = (int) floor($cx * 8).','.(int) floor($cy * 6);
            $grid[$k] = ($grid[$k] ?? 0) + 1;
            $total++;
        }
        if ($total < 10) {
            return null;
        }
        arsort($grid);
        $best = array_key_first($grid);
        $n = $grid[$best];
        if ($n < 8 || $n / $total < 0.4) {
            return null;
        }
        [$gx, $gy] = array_map('intval', explode(',', $best));
        $x = max(0, $gx - 1) / 8;
        $y = max(0, $gy - 1) / 6;
        $w = (min(8, $gx + 2) / 8) - $x;
        $h = (min(6, $gy + 2) / 6) - $y;

        return ['rect' => [round($x, 3), round($y, 3), round($w, 3), round($h, 3)], 'count' => $n, 'share' => (int) round(100 * $n / $total), 'total' => $total];
    }
}
