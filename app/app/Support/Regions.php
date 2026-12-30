<?php

namespace App\Support;

/**
 * Zones surveillées et masques de confidentialité : FORMES LIBRES (polygones).
 * Une forme = 3 à 32 points [x, y] normalisés (0 à 1) reliés dans l'ordre. Les anciens rectangles [x, y, largeur, hauteur] restent acceptés et deviennent des formes à quatre points.
 * Même règle que core/nvr_core/regions.py (qui revalide tout : une valeur abîmée ne casse jamais la détection).
 */
final class Regions
{
    public const MAX_SHAPES = 16;

    public const MIN_POINTS = 3;

    public const MAX_POINTS = 32;

    public const MIN_AREA = 0.0004;

    private static function num(mixed $v): ?float
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v) ? (float) $v : null;
    }

    /** @return list<array{0:float,1:float}>|null une forme valide arrondie à 4 décimales, ou null */
    public static function shape(mixed $item): ?array
    {
        if (! is_array($item) || ! array_is_list($item)) {
            return null;
        }
        $nums = array_map(fn ($v) => self::num($v), $item);
        if (count($item) === 4 && ! in_array(null, $nums, true)) {                                  // ancien rectangle
            [$x, $y, $w, $h] = $nums;
            if (! ($x >= 0 && $x < 1 && $y >= 0 && $y < 1 && $w > 0 && $w <= 1 && $h > 0 && $h <= 1)) {
                return null;
            }
            $w = min($w, 1 - $x);
            $h = min($h, 1 - $y);
            $pts = [[$x, $y], [$x + $w, $y], [$x + $w, $y + $h], [$x, $y + $h]];
        } else {
            if (count($item) < self::MIN_POINTS || count($item) > self::MAX_POINTS) {
                return null;
            }
            $pts = [];
            foreach ($item as $p) {
                if (! is_array($p) || ! array_is_list($p) || count($p) !== 2 || ($a = self::num($p[0])) === null || ($b = self::num($p[1])) === null || $a < 0 || $a > 1 || $b < 0 || $b > 1) {
                    return null;
                }
                if ($pts === [] || [$a, $b] !== end($pts)) {
                    $pts[] = [$a, $b];
                }
            }
            if (count($pts) > 1 && $pts[0] === end($pts)) {
                array_pop($pts);                                                                       // déjà refermée
            }
            if (count($pts) < self::MIN_POINTS) {
                return null;
            }
        }
        $pts = array_map(fn ($p) => [round($p[0], 4), round($p[1], 4)], $pts);

        return self::area($pts) >= self::MIN_AREA ? $pts : null;
    }

    /** Aire (formule des lacets), en fraction de l'image. */
    public static function area(array $pts): float
    {
        $s = 0.0;
        $n = count($pts);
        for ($i = 0; $i < $n; $i++) {
            $j = ($i + 1) % $n;
            $s += $pts[$i][0] * $pts[$j][1] - $pts[$j][0] * $pts[$i][1];
        }

        return abs($s) / 2;
    }

    public static function valid(mixed $item): bool
    {
        return self::shape($item) !== null;
    }

    /** Formes valides seulement, converties en polygones (les anciens rectangles aussi), au plus MAX_SHAPES. @return list<list<array{0:float,1:float}>> */
    public static function normalize(mixed $items): array
    {
        $out = [];
        foreach (array_slice(is_array($items) ? array_values($items) : [], 0, self::MAX_SHAPES) as $it) {
            if (($p = self::shape($it)) !== null) {
                $out[] = $p;
            }
        }

        return $out;
    }

    /** Vérifie une liste reçue du navigateur : l'erreur dit laquelle. Utilisé par les règles de validation. */
    public static function rule(string $what): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($what): void {
            if (! self::valid($value)) {
                $fail("$what : forme invalide (3 à ".self::MAX_POINTS.' points entre 0 et 1, ou ancien rectangle [x, y, largeur, hauteur]).');
            }
        };
    }
}
