<?php

namespace App\Features\Priv8Manager\Drawing;

use App\Features\Priv8Manager\ManagerRefused;

/** priv8: SVG の形（path・rect・circle など）を、折れ線の集まりに直す（manager-drawing） */
final class SvgShape
{
    /** 曲線 1 本を分ける数 */
    private const CURVE = 16;

    private const COUNTS = ['m' => 2, 'l' => 2, 'h' => 1, 'v' => 1, 'c' => 6, 's' => 4, 'q' => 4, 't' => 2, 'a' => 7, 'z' => 0];

    /**
     * @param  array<string, string>  $a
     * @return list<array{points: list<array{float, float}>, closed: bool}>
     *
     * @throws ManagerRefused
     */
    public static function lines(string $tag, array $a): array
    {
        $n = fn (string $key, float $default = 0.0): float => isset($a[$key]) ? (float) $a[$key] : $default;

        return match ($tag) {
            'rect' => self::rect($n('x'), $n('y'), $n('width'), $n('height'), $n('rx', $n('ry')), $n('ry', $n('rx'))),
            'circle' => [self::oval($n('cx'), $n('cy'), $n('r'), $n('r'))],
            'ellipse' => [self::oval($n('cx'), $n('cy'), $n('rx'), $n('ry'))],
            'line' => [['points' => [[$n('x1'), $n('y1')], [$n('x2'), $n('y2')]], 'closed' => false]],
            'polygon', 'polyline' => [['points' => array_values(array_filter(array_chunk(self::numbers($a['points'] ?? ''), 2), fn (array $p): bool => count($p) === 2)), 'closed' => $tag === 'polygon']],
            'path' => self::path($a['d'] ?? ''),
            default => throw new ManagerRefused("図に使えない要素があります: {$tag}"),
        };
    }

    /** @return list<float> */
    public static function numbers(string $text): array
    {
        preg_match_all('/[-+]?(?:\d+\.?\d*|\.\d+)(?:[eE][-+]?\d+)?/', $text, $m);

        return array_map(floatval(...), $m[0]);
    }

    /** @return list<array{points: list<array{float, float}>, closed: bool}> */
    private static function rect(float $x, float $y, float $w, float $h, float $rx, float $ry): array
    {
        $rx = min(max(0.0, $rx), $w / 2);
        $ry = min(max(0.0, $ry), $h / 2);
        if ($rx <= 0 || $ry <= 0) {
            return [['points' => [[$x, $y], [$x + $w, $y], [$x + $w, $y + $h], [$x, $y + $h]], 'closed' => true]];
        }
        $points = [];
        foreach ([[$x + $w - $rx, $y + $ry, -90], [$x + $w - $rx, $y + $h - $ry, 0], [$x + $rx, $y + $h - $ry, 90], [$x + $rx, $y + $ry, 180]] as [$cx, $cy, $from]) {
            for ($i = 0; $i <= 10; $i++) {
                $t = deg2rad($from + $i * 9);
                $points[] = [$cx + $rx * cos($t), $cy + $ry * sin($t)];
            }
        }

        return [['points' => $points, 'closed' => true]];
    }

    /** @return array{points: list<array{float, float}>, closed: bool} */
    private static function oval(float $cx, float $cy, float $rx, float $ry): array
    {
        $points = [];
        for ($i = 0; $i < 72; $i++) {
            $t = deg2rad($i * 5);
            $points[] = [$cx + $rx * cos($t), $cy + $ry * sin($t)];
        }

        return ['points' => $points, 'closed' => true];
    }

    /** @return list<array{points: list<array{float, float}>, closed: bool}> */
    private static function path(string $d): array
    {
        [$lines, $points] = [[], []];
        [$x, $y, $sx, $sy] = [0.0, 0.0, 0.0, 0.0];
        [$cx, $cy, $last] = [0.0, 0.0, '']; // 前の曲線の手の先（s・t が続きに使う）
        preg_match_all('/([MmLlHhVvCcSsQqTtAaZz])([^MmLlHhVvCcSsQqTtAaZz]*)/', $d, $parts, PREG_SET_ORDER);
        $end = function (bool $closed) use (&$lines, &$points): void {
            if (count($points) > 1) {
                $lines[] = ['points' => $points, 'closed' => $closed];
            }
            $points = [];
        };
        foreach ($parts as [, $letter, $rest]) {
            $op = strtolower($letter);
            $size = self::COUNTS[$op];
            if ($op === 'z') {
                $end(true);
                [$x, $y, $last] = [$sx, $sy, 'z'];

                continue;
            }
            foreach (array_chunk($op === 'a' ? self::arcNumbers($rest) : self::numbers($rest), $size) as $i => $v) {
                if (count($v) < $size) {
                    break;
                }
                $do = $op === 'm' && $i > 0 ? 'l' : $op;
                if ($letter === $op) { // 小文字は、いまの点からの差
                    foreach ($v as $k => $value) {
                        $v[$k] = match (true) {
                            $do === 'h' => $value + $x,
                            $do === 'v' => $value + $y,
                            $do === 'a' => $k < 5 ? $value : $value + ($k === 5 ? $x : $y),
                            default => $value + ($k % 2 === 0 ? $x : $y),
                        };
                    }
                }
                if ($do === 'm') {
                    $end(false);
                    [$x, $y] = [$sx, $sy] = [$v[0], $v[1]];
                    $points = [[$x, $y]];
                    $last = 'm';

                    continue;
                }
                if ($points === []) {
                    $points = [[$x, $y]]; // z のあとに続けて描いた
                }
                [$px, $py] = [$x, $y];
                [$x, $y] = match ($do) {
                    'h' => [$v[0], $py],
                    'v' => [$px, $v[0]],
                    default => [$v[$size - 2], $v[$size - 1]],
                };
                if ($do === 'a') {
                    array_push($points, ...self::arc($px, $py, abs($v[0]), abs($v[1]), $v[2], $v[3] != 0, $v[4] != 0, $x, $y));
                } elseif (in_array($do, ['c', 's', 'q', 't'], true)) {
                    $smooth = in_array($last, in_array($do, ['c', 's'], true) ? ['c', 's'] : ['q', 't'], true) ? [2 * $px - $cx, 2 * $py - $cy] : [$px, $py];
                    $hands = match ($do) {
                        'c' => [[$v[0], $v[1]], [$v[2], $v[3]]],
                        's' => [$smooth, [$v[0], $v[1]]],
                        'q' => [[$v[0], $v[1]]],
                        't' => [$smooth],
                    };
                    [$cx, $cy] = $hands[count($hands) - 1];
                    array_push($points, ...self::curve([[$px, $py], ...$hands, [$x, $y]]));
                } else {
                    $points[] = [$x, $y];
                }
                $last = $do;
            }
        }
        $end(false);

        return $lines;
    }

    /** 弧の旗（0 か 1）は、「01」のようにくっつけて書かれることがある @return list<float> */
    private static function arcNumbers(string $text): array
    {
        $n = '\s*,?\s*([-+]?(?:\d+\.?\d*|\.\d+)(?:[eE][-+]?\d+)?)';
        preg_match_all("/{$n}{$n}{$n}\s*,?\s*([01])\s*,?\s*([01]){$n}{$n}/", $text, $m, PREG_SET_ORDER);

        return array_merge(...array_map(fn (array $one): array => array_map(floatval(...), array_slice($one, 1)), $m));
    }

    /**
     * @param  list<array{float, float}>  $p
     * @return list<array{float, float}>
     */
    private static function curve(array $p): array
    {
        $points = [];
        for ($i = 1; $i <= self::CURVE; $i++) {
            [$t, $q] = [$i / self::CURVE, $p];
            while (count($q) > 1) {
                $q = array_map(fn (array $a, array $b): array => [$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t], array_slice($q, 0, -1), array_slice($q, 1));
            }
            $points[] = $q[0];
        }

        return $points;
    }

    /** SVG の仕様（端の点から中心を出す式）どおり @return list<array{float, float}> */
    private static function arc(float $x1, float $y1, float $rx, float $ry, float $turn, bool $large, bool $sweep, float $x2, float $y2): array
    {
        if ($rx == 0 || $ry == 0 || ($x1 === $x2 && $y1 === $y2)) {
            return [[$x2, $y2]];
        }
        [$c, $s] = [cos(deg2rad($turn)), sin(deg2rad($turn))];
        $dx = $c * ($x1 - $x2) / 2 + $s * ($y1 - $y2) / 2;
        $dy = -$s * ($x1 - $x2) / 2 + $c * ($y1 - $y2) / 2;
        $grow = $dx ** 2 / $rx ** 2 + $dy ** 2 / $ry ** 2;
        if ($grow > 1) {
            $rx *= sqrt($grow);
            $ry *= sqrt($grow);
        }
        $under = $rx ** 2 * $dy ** 2 + $ry ** 2 * $dx ** 2;
        $k = ($large === $sweep ? -1 : 1) * sqrt(max(0, ($rx ** 2 * $ry ** 2 - $under) / $under));
        [$mx, $my] = [$k * $rx * $dy / $ry, -$k * $ry * $dx / $rx];
        $cx = $c * $mx - $s * $my + ($x1 + $x2) / 2;
        $cy = $s * $mx + $c * $my + ($y1 + $y2) / 2;
        $from = atan2(($dy - $my) / $ry, ($dx - $mx) / $rx);
        $sweepBy = atan2((-$dy - $my) / $ry, (-$dx - $mx) / $rx) - $from;
        if ($sweep && $sweepBy < 0) {
            $sweepBy += 2 * M_PI;
        } elseif (! $sweep && $sweepBy > 0) {
            $sweepBy -= 2 * M_PI;
        }
        $steps = max(4, (int) ceil(abs($sweepBy) / 0.1));
        $points = [];
        for ($i = 1; $i <= $steps; $i++) {
            $t = $from + $sweepBy * $i / $steps;
            $points[] = [$cx + $c * $rx * cos($t) - $s * $ry * sin($t), $cy + $s * $rx * cos($t) + $c * $ry * sin($t)];
        }

        return $points;
    }
}
