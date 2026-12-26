<?php

namespace App\Features\Priv8Stock;

/**
 * priv8: 2つの版の差分（MediaWiki の「差分」と同じく、左に古い版・右に新しい版を行で並べる）。
 * 変わった行の前後2行を残し、間は「行 N:」で区切る。1行の中で変わった字は <del>・<ins> で印を付ける。
 */
class StockDiff
{
    private const CONTEXT = 2;

    /** これより大きいと行の突き合わせ（O(n×m)）をやめ、全部を消して足したことにする */
    private const MAX_CELLS = 4_000_000;

    /**
     * @return list<array{type: 'header', left: int, right: int}|array{type: 'context'|'change'|'add'|'del', left: ?string, right: ?string}>
     */
    public static function rows(string $old, string $new): array
    {
        $a = self::lines($old);
        $b = self::lines($new);
        $ops = self::lineOps($a, $b);

        // 消した行と足した行が続くところは、並べて1行の中の違いを出す
        $paired = [];
        $count = count($ops);
        for ($i = 0; $i < $count;) {
            if ($ops[$i]['op'] === '=') {
                $paired[] = ['type' => 'context', 'a' => $ops[$i]['a'], 'b' => $ops[$i]['b'], 'left' => $a[$ops[$i]['a']], 'right' => $b[$ops[$i]['b']]];
                $i++;

                continue;
            }
            $dels = [];
            $adds = [];
            while ($i < $count && $ops[$i]['op'] !== '=') {
                $ops[$i]['op'] === '-' ? $dels[] = $ops[$i] : $adds[] = $ops[$i];
                $i++;
            }
            $n = max(count($dels), count($adds));
            for ($k = 0; $k < $n; $k++) {
                $d = $dels[$k] ?? null;
                $p = $adds[$k] ?? null;
                if ($d !== null && $p !== null) {
                    [$l, $r] = self::inline($a[$d['a']], $b[$p['b']]);
                    $paired[] = ['type' => 'change', 'a' => $d['a'], 'b' => $p['b'], 'left' => $l, 'right' => $r];
                } elseif ($d !== null) {
                    $paired[] = ['type' => 'del', 'a' => $d['a'], 'b' => null, 'left' => e($a[$d['a']]), 'right' => null];
                } elseif ($p !== null) {
                    $paired[] = ['type' => 'add', 'a' => null, 'b' => $p['b'], 'left' => null, 'right' => e($b[$p['b']])];
                }
            }
        }

        // 変わった行の前後だけ残す
        $keep = [];
        foreach ($paired as $idx => $row) {
            if ($row['type'] !== 'context') {
                for ($j = max(0, $idx - self::CONTEXT); $j <= min(count($paired) - 1, $idx + self::CONTEXT); $j++) {
                    $keep[$j] = true;
                }
            }
        }

        $out = [];
        $last = -2;
        $aLine = 0;
        $bLine = 0;
        foreach ($paired as $idx => $row) {
            if (isset($keep[$idx])) {
                if ($idx !== $last + 1) {
                    $out[] = ['type' => 'header', 'left' => ($row['a'] ?? $aLine) + 1, 'right' => ($row['b'] ?? $bLine) + 1];
                }
                $out[] = [
                    'type' => $row['type'],
                    'left' => $row['type'] === 'context' ? e((string) $row['left']) : $row['left'],
                    'right' => $row['type'] === 'context' ? e((string) $row['right']) : $row['right'],
                ];
                $last = $idx;
            }
            if ($row['a'] !== null) {
                $aLine = $row['a'] + 1;
            }
            if ($row['b'] !== null) {
                $bLine = $row['b'] + 1;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return $text === '' ? [] : explode("\n", $text);
    }

    /**
     * 行の突き合わせ（最長共通部分列）。
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<array{op: '='|'-'|'+', a: ?int, b: ?int}>
     */
    private static function lineOps(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $start = 0;
        while ($start < $n && $start < $m && $a[$start] === $b[$start]) {
            $start++;
        }
        $endA = $n;
        $endB = $m;
        while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
            $endA--;
            $endB--;
        }

        $ops = [];
        for ($i = 0; $i < $start; $i++) {
            $ops[] = ['op' => '=', 'a' => $i, 'b' => $i];
        }
        foreach (self::lcs(array_slice($a, $start, $endA - $start), array_slice($b, $start, $endB - $start)) as $op) {
            $ops[] = ['op' => $op['op'], 'a' => $op['a'] === null ? null : $op['a'] + $start, 'b' => $op['b'] === null ? null : $op['b'] + $start];
        }
        for ($i = 0; $i < $n - $endA; $i++) {
            $ops[] = ['op' => '=', 'a' => $endA + $i, 'b' => $endB + $i];
        }

        return $ops;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<array{op: '='|'-'|'+', a: ?int, b: ?int}>
     */
    private static function lcs(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        if ($n * $m > self::MAX_CELLS) {
            return [
                ...array_map(fn (int $i) => ['op' => '-', 'a' => $i, 'b' => null], $n > 0 ? range(0, $n - 1) : []),
                ...array_map(fn (int $j) => ['op' => '+', 'a' => null, 'b' => $j], $m > 0 ? range(0, $m - 1) : []),
            ];
        }

        // $len[$i][$j] = a[i..] と b[j..] の最長共通部分列の長さ
        $len = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $len[$i][$j] = $a[$i] === $b[$j] ? $len[$i + 1][$j + 1] + 1 : max($len[$i + 1][$j], $len[$i][$j + 1]);
            }
        }

        $ops = [];
        $i = 0;
        $j = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
                $ops[] = ['op' => '=', 'a' => $i++, 'b' => $j++];
            } elseif ($j < $m && ($i >= $n || $len[$i][$j + 1] >= $len[$i + 1][$j])) {
                $ops[] = ['op' => '+', 'a' => null, 'b' => $j++];
            } else {
                $ops[] = ['op' => '-', 'a' => $i++, 'b' => null];
            }
        }

        // 同じ塊の中は「消した行 → 足した行」の順にそろえる（並べるため）
        return self::deletesFirst($ops);
    }

    /**
     * @param  list<array{op: '='|'-'|'+', a: ?int, b: ?int}>  $ops
     * @return list<array{op: '='|'-'|'+', a: ?int, b: ?int}>
     */
    private static function deletesFirst(array $ops): array
    {
        $out = [];
        $dels = [];
        $adds = [];
        foreach ($ops as $op) {
            if ($op['op'] === '=') {
                array_push($out, ...$dels, ...$adds);
                $dels = $adds = [];
                $out[] = $op;
            } elseif ($op['op'] === '-') {
                $dels[] = $op;
            } else {
                $adds[] = $op;
            }
        }
        array_push($out, ...$dels, ...$adds);

        return $out;
    }

    /**
     * 1行の中の違い。日本語は1字ずつ、英数字は語ごとに比べる。
     *
     * @return array{0: string, 1: string}
     */
    private static function inline(string $old, string $new): array
    {
        $ta = self::tokens($old);
        $tb = self::tokens($new);
        if (count($ta) * count($tb) > 250_000) {
            return ['<del>'.e($old).'</del>', '<ins>'.e($new).'</ins>'];
        }

        $left = '';
        $right = '';
        foreach (self::lcs($ta, $tb) as $op) {
            if ($op['op'] === '=') {
                $left .= e($ta[$op['a']]);
                $right .= e($tb[$op['b']]);
            } elseif ($op['op'] === '-') {
                $left .= '<del>'.e($ta[$op['a']]).'</del>';
            } else {
                $right .= '<ins>'.e($tb[$op['b']]).'</ins>';
            }
        }

        // 隣り合う印をまとめる
        return [str_replace('</del><del>', '', $left), str_replace('</ins><ins>', '', $right)];
    }

    /** @return list<string> */
    private static function tokens(string $line): array
    {
        preg_match_all('/[A-Za-z0-9_]+|\s+|./us', $line, $m);

        return $m[0];
    }
}
