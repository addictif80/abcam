<?php

namespace App\Support;

use App\Models\Camera;
use Carbon\CarbonImmutable;

/**
 * Mode Maison / Absent : un réglage global qui change, caméra par caméra, l'enregistrement, la détection, la patrouille et les notifications.
 * Il se choisit à la main, ou suit un planning hebdomadaire (plages « Absent » ; en dehors : Maison).
 * Profil d'une caméra pour un mode : {record, detect, patrol, notify}, chaque valeur null = « comme d'habitude » (réglage propre de la caméra).
 */
final class HouseMode
{
    public const HOME = 'home';

    public const AWAY = 'away';

    public const RECORD = ['off', 'continuous', 'event'];

    public static function current(): string
    {
        return Settings::get('house_mode', self::HOME) === self::AWAY ? self::AWAY : self::HOME;
    }

    public static function auto(): bool
    {
        return Settings::get('house_mode_auto', '0') === '1';
    }

    /** @return list<array{days:list<int>,from:string,to:string}> plages « Absent » */
    public static function windows(): array
    {
        $w = json_decode((string) Settings::get('house_mode_schedule', '[]'), true);

        return is_array($w) ? array_values(array_filter($w, fn ($x) => is_array($x) && isset($x['days'], $x['from'], $x['to']))) : [];
    }

    private static function minutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h * 60 + $m;
    }

    /** Mode que donne le planning à cet instant (heure locale du serveur). */
    public static function scheduled(?CarbonImmutable $at = null): string
    {
        $local = ($at ?? CarbonImmutable::now('UTC'))->setTimezone((string) config('nvr.timezone'));
        $minute = $local->hour * 60 + $local->minute;
        $day = (int) $local->format('N');
        $prev = $day === 1 ? 7 : $day - 1;
        foreach (self::windows() as $w) {
            $s = self::minutes($w['from']);
            $e = self::minutes($w['to']);
            $days = array_map('intval', $w['days']);
            $hit = $s < $e ? (in_array($day, $days, true) && $minute >= $s && $minute < $e)
                : ((in_array($day, $days, true) && $minute >= $s) || (in_array($prev, $days, true) && $minute < $e));        // traverse minuit
            if ($hit) {
                return self::AWAY;
            }
        }

        return self::HOME;
    }

    /** Applique un mode ; renvoie vrai s'il a changé (les caméras doivent alors être resynchronisées). */
    public static function set(string $mode, ?bool $auto = null): bool
    {
        $mode = $mode === self::AWAY ? self::AWAY : self::HOME;
        $changed = self::current() !== $mode;
        Settings::set('house_mode', $mode);
        if ($auto !== null) {
            Settings::set('house_mode_auto', $auto ? '1' : '0');
        }

        return $changed;
    }

    /** À appeler régulièrement : en mode automatique, suit le planning. Renvoie vrai si le mode a changé. */
    public static function tick(): bool
    {
        if (! self::auto()) {
            return false;
        }
        $want = self::scheduled();
        if ($want === self::current()) {
            return false;
        }
        self::set($want);
        Audit::record('house_mode_auto', null, null, $want === self::AWAY ? 'Absent (planning)' : 'Maison (planning)');

        return true;
    }

    /** @return array{record:?string,detect:?bool,patrol:?bool,notify:?bool} */
    public static function profile(Camera|array|null $camera, ?string $mode = null): array
    {
        $raw = $camera instanceof Camera ? $camera->mode_profiles : ($camera['mode_profiles'] ?? null);
        $p = is_array($raw) ? ($raw[$mode ?? self::current()] ?? []) : [];

        return [
            'record' => in_array($p['record'] ?? null, self::RECORD, true) ? $p['record'] : null,
            'detect' => is_bool($p['detect'] ?? null) ? $p['detect'] : null,
            'patrol' => is_bool($p['patrol'] ?? null) ? $p['patrol'] : null,
            'notify' => is_bool($p['notify'] ?? null) ? $p['notify'] : null,
        ];
    }

    /** Réglages réellement appliqués à une caméra, mode courant compris. @return array{record_mode:string,detect:array,patrol:bool,notify:bool} */
    public static function effective(Camera $c): array
    {
        $p = self::profile($c);
        $detect = is_array($c->detect) ? $c->detect : [];
        $detect['enabled'] = $p['detect'] ?? (bool) ($detect['enabled'] ?? false);
        $record = $p['record'] ?? $c->record_mode;
        if ($record === 'event' || ($record === 'schedule' && collect($c->record_schedule['windows'] ?? [])->contains(fn ($w) => ($w['mode'] ?? '') === 'event'))) {
            $detect['enabled'] = true;                       // l'enregistrement sur événement a besoin de la détection
        }

        return ['record_mode' => (string) $record, 'detect' => $detect, 'patrol' => $p['patrol'] ?? true, 'notify' => $p['notify'] ?? true];
    }
}
