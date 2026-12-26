<?php

namespace App\Features\Priv8Manager\Drawing;

use App\Features\Priv8Manager\ManagerRefused;
use DOMDocument;
use DOMElement;
use GdImage;
use Illuminate\Support\Str;

/**
 * priv8: Claude が書いた図（SVG）を PNG にする（manager-drawing、2026-12-25 「Claude に図で描かせる」を選んだ）。
 *
 * 新しいソフトを入れずに GD だけで塗る。SVG そのものは人に配らない（中にスクリプトを書けるため）。外のファイルも読まない。
 * 使えるのは単純な形・線・グラデーションだけ。使えないものが混ざっていたら、わけを返して Claude に描き直してもらう。
 */
final class SvgPainter
{
    private const MAX_BYTES = 60_000;

    private const MAX_SHAPES = 500;

    private const SECONDS = 20;

    private const SHAPES = ['path', 'rect', 'circle', 'ellipse', 'line', 'polygon', 'polyline'];

    /** 親から子に伝わるもの */
    private const INHERITED = ['fill', 'stroke', 'stroke-width', 'stroke-linecap', 'fill-rule', 'fill-opacity', 'stroke-opacity'];

    private const NAMES = ['white' => '#ffffff', 'black' => '#000000', 'red' => '#ff0000', 'green' => '#008000', 'blue' => '#0000ff', 'yellow' => '#ffff00',
        'orange' => '#ffa500', 'gray' => '#808080', 'grey' => '#808080', 'brown' => '#a52a2a', 'pink' => '#ffc0cb', 'purple' => '#800080', 'gold' => '#ffd700'];

    private GdImage $canvas;

    /** @var array<string, DOMElement> */
    private array $byId = [];

    private int $shapes = 0;

    private float $until = 0;

    private function __construct(private readonly int $width, private readonly int $height) {}

    /** @throws ManagerRefused */
    public static function png(string $svg): string
    {
        if (strlen($svg) > self::MAX_BYTES) {
            throw new ManagerRefused('図が大きすぎます。'.intdiv(self::MAX_BYTES, 1000).'KB までにしてください。');
        }
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $svg) === 1) {
            throw new ManagerRefused('図に DOCTYPE や ENTITY は使えません。');
        }
        $dom = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $read = $svg !== '' && $dom->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $root = $dom->documentElement;
        if (! $read || $root === null || $root->localName !== 'svg') {
            throw new ManagerRefused('図が、正しい SVG になっていません。');
        }
        $box = SvgShape::numbers($root->getAttribute('viewBox'));
        if (count($box) !== 4 || $box[2] <= 0 || $box[3] <= 0 || max($box[2], $box[3]) / min($box[2], $box[3]) > 4) {
            throw new ManagerRefused('図には viewBox="0 0 幅 高さ" が要ります。縦横の比は 4 倍までです。');
        }
        // 正方形は 800、横長は 1200 で出す。ふちをなめらかにするため、大きく塗ってから縮める
        $wide = $box[2] !== $box[3];
        [$long, $fine] = $wide ? [1200, 2] : [800, 3];
        $scale = $long / max($box[2], $box[3]);
        [$w, $h] = [max(1, (int) round($box[2] * $scale)), max(1, (int) round($box[3] * $scale))];

        $painter = new self($w * $fine, $h * $fine);
        $canvas = imagecreatetruecolor($painter->width, $painter->height) ?: throw new ManagerRefused('図を描けませんでした。');
        imagefill($canvas, 0, 0, 0xFFFFFF);
        imagealphablending($canvas, true);
        $painter->canvas = $canvas;
        $painter->until = microtime(true) + self::SECONDS;
        foreach ($dom->getElementsByTagName('*') as $element) {
            if ($element->getAttribute('id') !== '') {
                $painter->byId[$element->getAttribute('id')] = $element;
            }
        }
        $s = $scale * $fine;
        $painter->paint($root, [$s, 0.0, 0.0, $s, -$box[0] * $s, -$box[1] * $s], ['fill' => '#000000', 'stroke' => 'none', 'stroke-width' => '1'], 1.0, 0);
        if ($painter->shapes === 0) {
            throw new ManagerRefused('図に、何も描かれていません。');
        }
        $small = imagecreatetruecolor($w, $h) ?: throw new ManagerRefused('図を描けませんでした。');
        imagecopyresampled($small, $canvas, 0, 0, 0, 0, $w, $h, $painter->width, $painter->height);
        ob_start();
        imagepng($small, null, 6);

        return (string) ob_get_clean();
    }

    /**
     * @param  array{float, float, float, float, float, float}  $m
     * @param  array<string, string>  $style
     */
    private function paint(DOMElement $element, array $m, array $style, float $alpha, int $depth): void
    {
        if ($depth > 12) {
            throw new ManagerRefused('図の入れ子が深すぎます。');
        }
        foreach ($element->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = (string) $child->localName;
            if (in_array($tag, ['defs', 'title', 'desc', 'metadata', 'linearGradient', 'radialGradient'], true)) {
                continue;
            }
            $a = self::attributes($child);
            foreach (['clip-path', 'mask', 'filter'] as $no) {
                if (($a[$no] ?? 'none') !== 'none') {
                    throw new ManagerRefused("図に {$no} は使えません。形・線・グラデーション・opacity だけで描いてください。");
                }
            }
            $own = array_filter(array_intersect_key($a, array_flip(self::INHERITED)), fn (string $v): bool => $v !== 'inherit') + $style;
            $to = isset($a['transform']) ? self::times($m, self::transform($a['transform'])) : $m;
            $seen = $alpha * self::ratio($a['opacity'] ?? '1');
            if (($a['display'] ?? '') === 'none' || $seen <= 0) {
                continue;
            }
            if ($tag === 'g') {
                $this->paint($child, $to, $own, $seen, $depth + 1);
            } elseif ($tag === 'use') {
                $target = $this->byId[ltrim($a['href'] ?? '', '#')] ?? throw new ManagerRefused('図の use の先がありません。');
                $holder = $target->ownerDocument->createElement('g');
                $holder->appendChild($target->cloneNode(true));
                $this->paint($holder, self::times($to, [1.0, 0.0, 0.0, 1.0, (float) ($a['x'] ?? 0), (float) ($a['y'] ?? 0)]), $own, $seen, $depth + 1);
            } elseif (in_array($tag, self::SHAPES, true)) {
                $this->shape($tag, $a, $to, $own, $seen);
            } else {
                throw new ManagerRefused("図に {$tag} は使えません。使えるのは g・use・".implode('・', self::SHAPES).'・linearGradient・radialGradient だけです。'.($tag === 'text' ? '字は形として描くか、入れないでください。' : ''));
            }
        }
    }

    /**
     * @param  array<string, string>  $a
     * @param  array{float, float, float, float, float, float}  $m
     * @param  array<string, string>  $style
     */
    private function shape(string $tag, array $a, array $m, array $style, float $alpha): void
    {
        if (++$this->shapes > self::MAX_SHAPES) {
            throw new ManagerRefused('図の形が多すぎます。'.self::MAX_SHAPES.' 個までにしてください。');
        }
        $lines = SvgShape::lines($tag, $a);
        $all = array_merge(...array_map(fn (array $l): array => $l['points'], $lines));
        if ($all === []) {
            return;
        }
        $box = [min(array_column($all, 0)), min(array_column($all, 1)), max(array_column($all, 0)), max(array_column($all, 1))];
        $lines = array_map(fn (array $l): array => ['points' => array_map(fn (array $p): array => self::at($m, $p[0], $p[1]), $l['points']), 'closed' => $l['closed']], $lines);
        if ($tag !== 'line') {
            $this->fill(array_column($lines, 'points'), $style['fill'], $alpha * self::ratio($style['fill-opacity'] ?? '1'), $m, $box, ($style['fill-rule'] ?? '') === 'evenodd');
        }
        $width = (float) $style['stroke-width'] * sqrt(abs($m[0] * $m[3] - $m[1] * $m[2]));
        if ($style['stroke'] !== 'none' && $width > 0) {
            $this->fill(self::stroke($lines, max($width, 1.0) / 2, $style['stroke-linecap'] ?? 'butt'), $style['stroke'], $alpha * self::ratio($style['stroke-opacity'] ?? '1'), $m, $box, false);
        }
    }

    /**
     * 線を、太さのある面に直す。つなぎ目はいつも丸
     *
     * @param  list<array{points: list<array{float, float}>, closed: bool}>  $lines
     * @return list<list<array{float, float}>>
     */
    private static function stroke(array $lines, float $r, string $cap): array
    {
        $faces = [];
        $steps = max(8, min(32, (int) ($r * 1.5)));
        foreach ($lines as ['points' => $p, 'closed' => $closed]) {
            if ($closed) {
                $p[] = $p[0];
            }
            $last = count($p) - 1;
            for ($i = 0; $i < $last; $i++) {
                [[$x1, $y1], [$x2, $y2]] = [$p[$i], $p[$i + 1]];
                $length = hypot($x2 - $x1, $y2 - $y1);
                if ($length < 1e-6) {
                    continue;
                }
                [$ux, $uy] = [($x2 - $x1) / $length * $r, ($y2 - $y1) / $length * $r];
                if ($cap === 'square' && ! $closed) {
                    [$x1, $y1] = $i === 0 ? [$x1 - $ux, $y1 - $uy] : [$x1, $y1];
                    [$x2, $y2] = $i === $last - 1 ? [$x2 + $ux, $y2 + $uy] : [$x2, $y2];
                }
                // 4 つの角も丸も、同じ向きに回す（重なっても抜けない）
                $faces[] = [[$x1 + $uy, $y1 - $ux], [$x2 + $uy, $y2 - $ux], [$x2 - $uy, $y2 + $ux], [$x1 - $uy, $y1 + $ux]];
            }
            foreach ($p as $i => [$x, $y]) {
                if (($i === 0 || $i === $last) && ! $closed && $cap !== 'round') {
                    continue;
                }
                $faces[] = array_map(fn (int $k): array => [$x + $r * cos($k * 2 * M_PI / $steps), $y + $r * sin($k * 2 * M_PI / $steps)], range(0, $steps - 1));
            }
        }

        return $faces;
    }

    /**
     * 面を 1 段ずつ塗る
     *
     * @param  list<list<array{float, float}>>  $faces
     * @param  array{float, float, float, float, float, float}  $m
     * @param  array{float, float, float, float}  $box
     */
    private function fill(array $faces, string $paint, float $alpha, array $m, array $box, bool $evenOdd): void
    {
        if ($paint === 'none' || $paint === 'transparent' || $alpha <= 0) {
            return;
        }
        $color = preg_match('/^url\(\s*[\'"]?#([^\'")]+)[\'"]?\s*\)/', $paint, $u) === 1 ? $this->gradient($u[1], $m, $box, $alpha) : self::color($paint, $alpha);
        $starts = [];
        foreach ($faces as $face) {
            $count = count($face);
            for ($i = 0; $i < $count; $i++) {
                [[$x1, $y1], [$x2, $y2]] = [$face[$i], $face[($i + 1) % $count]];
                $way = 1;
                if ($y1 > $y2) {
                    [$x1, $y1, $x2, $y2, $way] = [$x2, $y2, $x1, $y1, -1];
                }
                $from = max(0, (int) ceil($y1 - 0.5));
                $to = min($this->height - 1, (int) ceil($y2 - 0.5) - 1);
                if ($from <= $to) {
                    $slope = ($x2 - $x1) / ($y2 - $y1);
                    $starts[$from][] = [$to, $x1 + ($from + 0.5 - $y1) * $slope, $slope, $way];
                }
            }
        }
        if ($starts === []) {
            return;
        }
        $live = [];
        $y = min(array_keys($starts));
        $bottom = max(array_keys($starts));
        for (; $y < $this->height && ($live !== [] || $y <= $bottom); $y++) {
            if ($y % 64 === 0 && microtime(true) > $this->until) {
                throw new ManagerRefused('図が細かすぎて、描ききれませんでした。もっと少ない形で描いてください。');
            }
            array_push($live, ...($starts[$y] ?? []));
            usort($live, fn (array $a, array $b): int => $a[1] <=> $b[1]);
            [$turn, $left] = [0, 0.0];
            foreach ($live as $edge) {
                $was = $turn;
                $turn = $evenOdd ? 1 - $turn : $turn + $edge[3];
                if ($was === 0) {
                    $left = $edge[1];
                } elseif ($turn === 0) {
                    $a = max(0, (int) ceil($left - 0.5));
                    $b = min($this->width - 1, (int) ceil($edge[1] - 0.5) - 1);
                    if ($a <= $b) {
                        is_int($color) ? imagefilledrectangle($this->canvas, $a, $y, $b, $y, $color) : $color($a, $b, $y);
                    }
                }
            }
            $next = [];
            foreach ($live as $edge) {
                if ($edge[0] > $y) {
                    $edge[1] += $edge[2];
                    $next[] = $edge;
                }
            }
            $live = $next;
        }
    }

    /**
     * @param  array{float, float, float, float, float, float}  $m
     * @param  array{float, float, float, float}  $box
     * @return callable(int, int, int): void
     */
    private function gradient(string $id, array $m, array $box, float $alpha): callable
    {
        $g = $this->byId[$id] ?? throw new ManagerRefused("図のグラデーション #{$id} がありません。");
        $a = self::attributes($g);
        $stops = $this->stops($g, $alpha);
        if (($a['gradientUnits'] ?? '') !== 'userSpaceOnUse') {
            $m = self::times($m, [max($box[2] - $box[0], 1e-6), 0.0, 0.0, max($box[3] - $box[1], 1e-6), $box[0], $box[1]]);
        }
        if (isset($a['gradientTransform'])) {
            $m = self::times($m, self::transform($a['gradientTransform']));
        }
        $det = $m[0] * $m[3] - $m[1] * $m[2];
        if (abs($det) < 1e-12) {
            return fn (int $from, int $to, int $y): bool => true;
        }
        $n = fn (string $key, float $default): float => ! isset($a[$key]) ? $default : (float) $a[$key] / (str_ends_with($a[$key], '%') ? 100 : 1);
        // 画面の点から、グラデーションの中の点へ戻す
        [$ia, $ib, $ic, $id2] = [$m[3] / $det, -$m[1] / $det, -$m[2] / $det, $m[0] / $det];
        if ($g->localName === 'linearGradient') {
            [$x1, $y1] = [$n('x1', 0.0), $n('y1', 0.0)];
            [$dx, $dy] = [$n('x2', 1.0) - $x1, $n('y2', 0.0) - $y1];
            $length = max($dx ** 2 + $dy ** 2, 1e-12);
            $where = fn (float $gx, float $gy): float => (($gx - $x1) * $dx + ($gy - $y1) * $dy) / $length;
        } else {
            [$cx, $cy, $r] = [$n('cx', 0.5), $n('cy', 0.5), max($n('r', 0.5), 1e-6)];
            $where = fn (float $gx, float $gy): float => hypot($gx - $cx, $gy - $cy) / $r;
        }
        $canvas = $this->canvas;

        return function (int $from, int $to, int $y) use ($where, $stops, $canvas, $m, $ia, $ib, $ic, $id2): void {
            [$start, $color] = [$from, null];
            for ($x = $from; $x <= $to; $x += 3) {
                [$sx, $sy] = [$x + 1 - $m[4], $y + 0.5 - $m[5]];
                $c = $stops[max(0, min(255, (int) ($where($sx * $ia + $sy * $ic, $sx * $ib + $sy * $id2) * 255)))];
                if ($c !== $color) {
                    if ($color !== null) {
                        imagefilledrectangle($canvas, $start, $y, $x - 1, $y, $color);
                    }
                    [$start, $color] = [$x, $c];
                }
            }
            imagefilledrectangle($canvas, $start, $y, $to, $y, (int) $color);
        };
    }

    /** @return list<int> 256 段の色 */
    private function stops(DOMElement $g, float $alpha): array
    {
        $href = ltrim(self::attributes($g)['href'] ?? '', '#');
        $stops = [];
        foreach ($g->childNodes as $stop) {
            if ($stop instanceof DOMElement && $stop->localName === 'stop') {
                $a = self::attributes($stop);
                $offset = (float) ($a['offset'] ?? 0) / (str_ends_with($a['offset'] ?? '', '%') ? 100 : 1);
                $c = self::color($a['stop-color'] ?? '#000000', self::ratio($a['stop-opacity'] ?? '1') * $alpha);
                $stops[] = [max(0.0, min(1.0, $offset)), [($c >> 16) & 255, ($c >> 8) & 255, $c & 255, $c >> 24]];
            }
        }
        if ($stops === [] && $href !== '' && isset($this->byId[$href]) && ! $this->byId[$href]->isSameNode($g) && ! isset(self::attributes($this->byId[$href])['href'])) {
            return $this->stops($this->byId[$href], $alpha);
        }
        if ($stops === []) {
            throw new ManagerRefused('図のグラデーションに stop がありません。');
        }
        $colors = [];
        for ($i = 0; $i < 256; $i++) {
            [$t, $a, $b] = [$i / 255, $stops[0], $stops[count($stops) - 1]];
            foreach ($stops as $stop) {
                if ($stop[0] <= $t) {
                    $a = $stop;
                } else {
                    $b = $stop;
                    break;
                }
            }
            $k = $b[0] > $a[0] ? max(0.0, min(1.0, ($t - $a[0]) / ($b[0] - $a[0]))) : 0.0;
            [$r, $gr, $bl, $al] = array_map(fn (int $x, int $z): int => (int) round($x + ($z - $x) * $k), $a[1], $b[1]);
            $colors[] = ($al << 24) | ($r << 16) | ($gr << 8) | $bl;
        }

        return $colors;
    }

    /** 色を GD の形（7 ビットの透け具合＋RGB）にする */
    private static function color(string $text, float $alpha): int
    {
        $text = strtolower(Str::trim($text));
        $text = self::NAMES[$text] ?? $text;
        if (preg_match('/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $text, $m) === 1) {
            $hex = strlen($m[1]) < 6 ? (string) preg_replace('/./', '$0$0', $m[1]) : $m[1];
            $rgb = (int) hexdec(substr($hex, 0, 6));
            $alpha *= strlen($hex) === 8 ? hexdec(substr($hex, 6)) / 255 : 1;
        } elseif (preg_match('/^rgba?\(([^%]+)\)$/', $text, $m) === 1 && count($v = SvgShape::numbers($m[1])) >= 3) {
            $rgb = ((int) max(0, min(255, $v[0])) << 16) | ((int) max(0, min(255, $v[1])) << 8) | (int) max(0, min(255, $v[2]));
            $alpha *= max(0.0, min(1.0, $v[3] ?? 1));
        } else {
            throw new ManagerRefused('図の色「'.mb_substr($text, 0, 30).'」が読めません。#rrggbb で書いてください。');
        }

        return ((int) round(127 * (1 - max(0.0, min(1.0, $alpha)))) << 24) | $rgb;
    }

    /** 属性と style="…" を合わせたもの @return array<string, string> */
    private static function attributes(DOMElement $element): array
    {
        $a = [];
        foreach ($element->attributes as $attribute) {
            $a[(string) $attribute->localName] = Str::trim((string) $attribute->value);
        }
        foreach (explode(';', $a['style'] ?? '') as $rule) {
            if (str_contains($rule, ':')) {
                [$key, $value] = explode(':', $rule, 2);
                $a[Str::trim($key)] = Str::trim($value);
            }
        }

        return $a;
    }

    private static function ratio(string $text): float
    {
        return max(0.0, min(1.0, (float) $text / (str_ends_with($text, '%') ? 100 : 1)));
    }

    /** @return array{float, float, float, float, float, float} */
    private static function transform(string $text): array
    {
        $m = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        preg_match_all('/([a-zA-Z]+)\s*\(([^)]*)\)/', $text, $parts, PREG_SET_ORDER);
        foreach ($parts as [, $name, $inside]) {
            $v = SvgShape::numbers($inside);
            $t = deg2rad($v[0] ?? 0);
            $next = match ($name) {
                'translate' => [1.0, 0.0, 0.0, 1.0, $v[0] ?? 0.0, $v[1] ?? 0.0],
                'scale' => [$v[0] ?? 1.0, 0.0, 0.0, $v[1] ?? $v[0] ?? 1.0, 0.0, 0.0],
                'rotate' => [cos($t), sin($t), -sin($t), cos($t), 0.0, 0.0],
                'skewX' => [1.0, 0.0, tan($t), 1.0, 0.0, 0.0],
                'skewY' => [1.0, tan($t), 0.0, 1.0, 0.0, 0.0],
                'matrix' => count($v) === 6 ? $v : throw new ManagerRefused('図の matrix が読めません。'),
                default => throw new ManagerRefused("図の transform「{$name}」が読めません。"),
            };
            if ($name === 'rotate' && isset($v[2])) {
                $next = self::times(self::times([1.0, 0.0, 0.0, 1.0, $v[1], $v[2]], $next), [1.0, 0.0, 0.0, 1.0, -$v[1], -$v[2]]);
            }
            $m = self::times($m, $next);
        }

        return $m;
    }

    /** @return array{float, float, float, float, float, float} */
    private static function times(array $a, array $b): array
    {
        return [$a[0] * $b[0] + $a[2] * $b[1], $a[1] * $b[0] + $a[3] * $b[1], $a[0] * $b[2] + $a[2] * $b[3], $a[1] * $b[2] + $a[3] * $b[3],
            $a[0] * $b[4] + $a[2] * $b[5] + $a[4], $a[1] * $b[4] + $a[3] * $b[5] + $a[5]];
    }

    /** @return array{float, float} */
    private static function at(array $m, float $x, float $y): array
    {
        return [$m[0] * $x + $m[2] * $y + $m[4], $m[1] * $x + $m[3] * $y + $m[5]];
    }
}
