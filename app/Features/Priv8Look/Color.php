<?php

namespace App\Features\Priv8Look;

/** priv8: 見た目の色の計算（manager-look）。色は #rrggbb だけ */
final class Color
{
    public static function valid(string $hex): bool
    {
        return preg_match('/\A#[0-9a-fA-F]{6}\z/', $hex) === 1;
    }

    /** $a に $b を $part（0〜1）だけ混ぜる */
    public static function mix(string $a, string $b, float $part): string
    {
        [$x, $y] = [self::rgb($a), self::rgb($b)];

        return sprintf('#%02x%02x%02x', ...array_map(fn (int $i): int => (int) round($x[$i] * (1 - $part) + $y[$i] * $part), [0, 1, 2]));
    }

    /** 透けた色 */
    public static function alpha(string $hex, float $alpha): string
    {
        return 'rgb('.implode(' ', self::rgb($hex))." / {$alpha})";
    }

    public static function dark(string $hex): bool
    {
        return self::contrast($hex, '#ffffff') > self::contrast($hex, '#000000');
    }

    /** 明るさの比（WCAG。1〜21） */
    public static function contrast(string $a, string $b): float
    {
        [$x, $y] = [self::luminance($a), self::luminance($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    /**
     * どの地の上でも読める所まで、白か黒に寄せる
     *
     * @param  list<string>  $on
     */
    public static function readable(string $color, array $on, float $ratio): string
    {
        $towards = self::dark($on[0]) ? '#ffffff' : '#000000';
        for ($part = 0.0; $part < 1; $part += 0.05) {
            $try = self::mix($color, $towards, $part);
            if (min(array_map(fn (string $ground): float => self::contrast($try, $ground), $on)) >= $ratio) {
                return $try;
            }
        }

        return $towards;
    }

    /** @return array{int, int, int} */
    private static function rgb(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(function (int $v): float {
            $c = $v / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
