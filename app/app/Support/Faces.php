<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reconnaissance de visages LOCALE (voir docs/VISAGES.md). Désactivée par défaut : interrupteur général + activation par caméra avec accusé de lecture de l'avertissement (RGPD).
 * Seuls les NOMS que vous avez donnés sont affichés ou envoyés ; un visage non nommé reste « inconnu ».
 */
final class Faces
{
    public static function enabled(): bool
    {
        return Settings::get('faces_enabled', '0') === '1';
    }

    public static function unnamedDays(): int
    {
        return max(1, min(30, (int) Settings::get('faces_unnamed_days', '7')));
    }

    /** @return array{enabled:bool,ack_at:?string,ack_by:?string} */
    public static function camera(mixed $raw): array
    {
        $r = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);

        return ['enabled' => (bool) ($r['enabled'] ?? false), 'ack_at' => $r['ack_at'] ?? null, 'ack_by' => $r['ack_by'] ?? null];
    }

    /** Active sur cette caméra : interrupteur général + caméra + avertissement accepté. */
    public static function cameraActive(object $camera): bool
    {
        $c = self::camera($camera->faces ?? null);

        return self::enabled() && $c['enabled'] && $c['ack_at'] !== null;
    }

    /** @return array{enabled:bool,unnamed_days:int} */
    public static function forCore(): array
    {
        return ['enabled' => self::enabled(), 'unnamed_days' => self::unnamedDays()];
    }

    /** Début et fin (UTC, format base) du jour LOCAL qui contient $at. @return array{0:string,1:string} */
    public static function dayBounds(CarbonImmutable $at): array
    {
        $start = $at->setTimezone((string) config('nvr.timezone'))->startOfDay();

        return [$start->utc()->format('Y-m-d H:i:s.v'), $start->addDay()->utc()->format('Y-m-d H:i:s.v')];
    }

    /**
     * Personnes vues sur un événement : les NOMMÉES avec leur numéro de passage du jour, et le nombre de visages inconnus.
     * @return array{named:list<array{id:int,name:string,today:int,total:int}>,unknown:int}
     */
    public static function forEvent(object $event): array
    {
        $out = ['named' => [], 'unknown' => 0];
        $rows = DB::table('face_sightings as s')->join('persons as p', 'p.id', '=', 's.person_id')->where('s.event_id', $event->id)->orderBy('s.id')->get(['s.id as sid', 's.person_id', 's.seen_at', 'p.name']);
        [$a, $b] = self::dayBounds(CarbonImmutable::parse($event->started_at, 'UTC'));
        foreach ($rows as $r) {
            if ($r->name === null || $r->name === '') {
                $out['unknown']++;

                continue;
            }
            // Rang CHRONOLOGIQUE de ce passage (à égalité d'instant, l'ordre d'enregistrement) : « 3e passage aujourd'hui », « 4e au total ».
            $upTo = fn ($q) => $q->where(fn ($w) => $w->where('seen_at', '<', $r->seen_at)->orWhere(fn ($x) => $x->where('seen_at', $r->seen_at)->where('id', '<=', $r->sid)));
            $today = $upTo(DB::table('face_sightings')->where('person_id', $r->person_id)->where('seen_at', '>=', $a)->where('seen_at', '<', $b))->count();
            $total = $upTo(DB::table('face_sightings')->where('person_id', $r->person_id))->count();
            $out['named'][] = ['id' => (int) $r->person_id, 'name' => (string) $r->name, 'today' => $today, 'total' => $total];
        }

        return $out;
    }

    /** Rang en français : 1er, 2e, 3e… */
    public static function rank(int $n): string
    {
        return $n === 1 ? '1er' : $n.'e';
    }

    /** Ligne de notification : « Marie — 3e passage aujourd'hui · 1 visage inconnu » (ou « Une personne connue » si l'utilisateur masque les noms). */
    public static function line(array $info, bool $hideNames): ?string
    {
        $parts = [];
        foreach ($info['named'] as $p) {
            $parts[] = ($hideNames ? 'Une personne connue' : $p['name']).' — '.self::rank($p['today']).' passage aujourd\'hui';
        }
        if ($info['unknown'] > 0) {
            $parts[] = $info['unknown'] === 1 ? '1 visage inconnu' : $info['unknown'].' visages inconnus';
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /** Noms (ou « inconnu ») pour une liste d'événements : [id d'événement => ['names'=>[…], 'unknown'=>n]]. Seuls les noms des personnes NOMMÉES sortent. */
    public static function peopleFor(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $out = [];
        $rows = DB::table('face_sightings as s')->join('persons as p', 'p.id', '=', 's.person_id')->whereIn('s.event_id', $eventIds)->orderBy('s.id')->get(['s.event_id', 'p.name']);
        foreach ($rows as $r) {
            $o = &$out[(int) $r->event_id];
            $o ??= ['names' => [], 'unknown' => 0];
            if ($r->name !== null && $r->name !== '') {
                $o['names'][] = (string) $r->name;
            } else {
                $o['unknown']++;
            }
            unset($o);
        }

        return $out;
    }
}
