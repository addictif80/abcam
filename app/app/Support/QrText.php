<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/** QR code affichable dans un terminal (demi-blocs Unicode, fond blanc forcé pour le contraste). */
final class QrText
{
    /** @return list<list<bool>> matrice (true = module sombre) avec marge blanche de 4 modules */
    public static function matrix(string $content): array
    {
        $m = Encoder::encode($content, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $n = $m->getWidth();
        $q = 4;
        $grid = array_fill(0, $n + 2 * $q, array_fill(0, $n + 2 * $q, false));
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $grid[$y + $q][$x + $q] = $m->get($x, $y) === 1;
            }
        }

        return $grid;
    }

    public static function render(string $content): string
    {
        $g = self::matrix($content);
        $h = count($g);
        $lines = [];
        for ($y = 0; $y < $h; $y += 2) {
            $line = '';
            foreach ($g[$y] as $x => $top) {
                $bottom = $g[$y + 1][$x] ?? false;
                $line .= match (true) {
                    $top && $bottom => '█',
                    $top => '▀',
                    $bottom => '▄',
                    default => ' ',
                };
            }
            $lines[] = "\e[30;47m".$line."\e[0m";
        }

        return implode("\n", $lines);
    }
}
