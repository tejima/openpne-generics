<?php

namespace App\Features\Priv8Stock;

/**
 * priv8: 見たまま編集（priv8-stock-visual-edit）のために、ウィキテキストを上から順のかたまり（見出し・段落・箇条書き・表など）に分ける。
 * かたまりを全部つなぐと元のウィキテキストに一字も違わず戻る（触っていないかたまりは元の字のまま保存するため）。
 *
 * kind:
 * - heading / paragraph / list / indent（: の字下げ）: 見たまま書ける（ただし、表示の DOM が書ける形でなければ StockEditModel が raw にする）
 * - table: 見たまま書ける表（simpleTable。セルの書式・結合・続きの行は書ける。行の書式・入れ子は書けない。2026-12-19、2026-12-23）
 * - raw: 書けない箱（込み入った表・テンプレート・整形済み・定義の箇条書きなど）。中身はその場のソースの欄で直す
 */
final class StockBlocks
{
    /** 中を閉じるまで1つのかたまりにするタグ */
    private const PAIRED_TAGS = ['ref', 'pre', 'nowiki', 'gallery', 'dpl', 'div', 'poem', 'math', 'syntaxhighlight', 'source', 'references', 'table', 'blockquote', 'center', 'code', 'span', 'small', 'big', 'imagemap', 'score', 'timeline', 'graph', 'inputbox', 'categorytree', 'includeonly', 'noinclude', 'onlyinclude'];

    /**
     * @return array{prefix: string, blocks: list<array{kind: 'heading'|'paragraph'|'list'|'indent'|'table'|'raw', src: string}>}
     */
    public static function split(string $text): array
    {
        $lines = preg_split('/(?<=\n)/', $text) ?: [];
        $lines = array_values(array_filter($lines, fn (string $l) => $l !== ''));
        $n = count($lines);
        $prefix = '';
        $blocks = [];
        $i = 0;

        while ($i < $n && self::blank($lines[$i])) {
            $prefix .= $lines[$i++];
        }

        while ($i < $n) {
            $line = $lines[$i];
            $body = rtrim($line, "\n");
            $src = $line;
            $i++;

            if (preg_match('/^(={1,6}).+\1[ \t]*$/u', $body) === 1) {
                $kind = 'heading';
            } elseif (preg_match('/^[*#]/', $body) === 1) {
                $kind = 'list';
                while ($i < $n && preg_match('/^[*#:;]/', $lines[$i]) === 1) {
                    if (preg_match('/^[*#]/', $lines[$i]) !== 1) {
                        $kind = 'raw';
                    }
                    $src .= $lines[$i++];
                }
            } elseif (preg_match('/^:[^:*#;]/', $body) === 1) {
                // 字下げ（: 文）。字下げだけの行が続く間は見たまま書ける
                $kind = 'indent';
                while ($i < $n && preg_match('/^[*#:;]/', $lines[$i]) === 1) {
                    if (preg_match('/^:[^:*#;]/', $lines[$i]) !== 1) {
                        $kind = 'raw';
                    }
                    $src .= $lines[$i++];
                }
            } elseif (preg_match('/^[;:]/', $body) === 1) {
                $kind = 'raw';
                while ($i < $n && preg_match('/^[*#:;]/', $lines[$i]) === 1) {
                    $src .= $lines[$i++];
                }
            } elseif (preg_match('/^\s*\{\|/', $body) === 1) {
                $kind = 'raw';
            } elseif (preg_match('/^ \S/', $body) === 1 || preg_match('/^-{4,}/', $body) === 1) {
                $kind = 'raw';
                while (preg_match('/^ \S/', $body) === 1 && $i < $n && preg_match('/^ \S/', $lines[$i]) === 1) {
                    $src .= $lines[$i++];
                }
            } else {
                $kind = 'paragraph';
                while ($i < $n && ! self::blank($lines[$i]) && ! self::startsConstruct($lines[$i]) && self::balanced($src)) {
                    $src .= $lines[$i++];
                }
            }

            // テンプレート・表・タグ・コメントが次の行へ続いていれば、閉じるまで1つにする（書けない箱）
            if (! self::balanced($src)) {
                $kind = 'raw';
                while ($i < $n && ! self::balanced($src)) {
                    $src .= $lines[$i++];
                }
            }
            // 1行がまるごとテンプレート・画像・カテゴリ・コメント・マジックワードなら、書けない箱
            if ($kind === 'paragraph' && preg_match('/^\s*(\{\{.*\}\}|\[\[\s*:?\s*(ファイル|画像|File|Image|カテゴリ|Category)\s*:.*\]\]|<!--.*-->|__[A-Z]+__|#(REDIRECT|転送|リダイレクト).*)\s*$/isu', $src) === 1) {
                $kind = 'raw';
            }

            if ($kind === 'raw' && self::simpleTable($src)) {
                $kind = 'table';
            }

            while ($i < $n && self::blank($lines[$i])) {
                $src .= $lines[$i++];
            }
            $blocks[] = ['kind' => $kind, 'src' => $src];
        }

        return ['prefix' => $prefix, 'blocks' => $blocks];
    }

    /**
     * 見たまま書ける表か：「{|」で始まり「|}」で終わり、中は「|-」（書式なし）と、見出しのセル（!）・セル（|）だけ。
     * セルは次の行に続いてよい（続きの行）。セルの書式（「align="right" | 字」）と結合（colspan・rowspan）も書ける（2026-12-23）。
     * 表見出し（|+）は「{|」の次の1行なら書ける。入れ子の表・行の書式・書式付きの表見出しは書けない
     */
    public static function simpleTable(string $src): bool
    {
        return self::tableCells($src) > 0;
    }

    /** 見たまま書ける表のセルの数（書けない表なら 0） */
    public static function tableCells(string $src): int
    {
        return count(self::tableCellAttrs($src) ?? []);
    }

    /**
     * 見たまま書ける表の、上から順のセルごとの書式（「style=… |」の | の手前。無ければ ''）。書けない表なら null。
     * {{!}}（| になるテンプレート）を使う表は書けない。
     *
     * @return list<string>|null
     */
    public static function tableCellAttrs(string $src): ?array
    {
        if (str_contains($src, '{{!')) {
            return null;
        }
        $lines = explode("\n", rtrim($src));
        if (count($lines) < 2 || preg_match('/^\{\|/', $lines[0]) !== 1 || trim(end($lines)) !== '|}') {
            return null;
        }
        $body = array_slice($lines, 1, -1);
        // 表見出し（「|+ 字」）は「{|」のすぐ次の1行だけ。書式付き（「|+ style=… | 字」）は書けない
        if ($body !== [] && str_starts_with($body[0], '|+')) {
            if (self::hasBarePipe(substr($body[0], 2))) {
                return null;
            }
            array_shift($body);
        }
        $attrs = [];
        // 行ごとのセルの [colspan, rowspan]（結合を数えて、どの行も同じ幅でなければ書けない。そろっていない表は、エディターが空のセルを足してしまう）
        $rows = [[]];
        $inCell = false;
        foreach ($body as $line) {
            if (trim($line) === '|-') {
                $rows[] = [];
                $inCell = false;

                continue;
            }
            if (preg_match('/^[!|]/', $line) !== 1) {
                // 続きの行（前のセルの字の続き。表示では段落になる。空の行は段落の区切り）。入れ子の表は書けない。
                // 箇条書きなど段落でないものになる行は、表示の DOM を StockEditModel が見て書けない箱にする
                if (! $inCell || str_contains($line, '{|')) {
                    return null;
                }

                continue;
            }
            if (preg_match('/^\|[-+}]/', $line) === 1 || str_contains($line, '{|')) {
                return null;
            }
            $sep = $line[0] === '!' ? '/\|\||!!/' : '/\|\|/';
            foreach (self::splitOutside(substr($line, 1), $sep) as $cell) {
                $parts = self::splitOutside($cell, '/^\|/');
                if (count($parts) > 2) {
                    return null;
                }
                $cellAttrs = count($parts) === 2 ? trim($parts[0]) : '';
                if ($cellAttrs !== '' && preg_match('/^(\s*[A-Za-z][\w-]*\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'|=]+))+\s*$/', $cellAttrs) !== 1) {
                    return null;
                }
                $attrs[] = $cellAttrs;
                $rows[count($rows) - 1][] = [self::spanOf($cellAttrs, 'colspan'), self::spanOf($cellAttrs, 'rowspan')];
            }
            $inCell = true;
        }

        return $attrs !== [] && self::evenGrid(array_values(array_filter($rows))) ? $attrs : null;
    }

    /**
     * 見たまま書ける表の、行ごとの元のソース（「|-」の行を除いた、その行のセルの行と続きの行）。見たまま編集で
     * 触っていない行をこのまま書き戻す（1つのセルを直しても、表のほかの行の書き方は変えない）。書けない表なら null。
     *
     * @return list<string>|null
     */
    public static function tableRowSources(string $src): ?array
    {
        if (self::tableCellAttrs($src) === null) {
            return null;
        }
        $body = array_slice(explode("\n", rtrim($src)), 1, -1);
        if ($body !== [] && str_starts_with($body[0], '|+')) {
            array_shift($body);
        }
        $rows = [[]];
        foreach ($body as $line) {
            if (trim($line) === '|-') {
                $rows[] = [];

                continue;
            }
            $rows[count($rows) - 1][] = $line;
        }

        return array_values(array_map(
            fn (array $lines) => implode("\n", $lines),
            array_filter($rows, fn (array $lines) => array_filter($lines, fn (string $l) => preg_match('/^[!|]/', $l) === 1) !== []),
        ));
    }

    private static function spanOf(string $attrs, string $name): int
    {
        return preg_match('/\b'.$name.'\s*=\s*["\']?\s*(\d+)/i', $attrs, $m) === 1 ? max(1, (int) $m[1]) : 1;
    }

    /**
     * 結合を数えて、どの行も同じ幅か（上の行から縦に結合したセルが占める列も数える）。
     *
     * @param  list<list<array{0: int, 1: int}>>  $rows
     */
    private static function evenGrid(array $rows): bool
    {
        $carry = [];
        $widths = [];
        foreach ($rows as $cells) {
            $taken = array_map(fn (int $left) => $left > 0, $carry);
            $col = 0;
            foreach ($cells as [$colspan, $rowspan]) {
                while ($taken[$col] ?? false) {
                    $col++;
                }
                for ($k = 0; $k < $colspan; $k++) {
                    $taken[$col + $k] = true;
                    $carry[$col + $k] = max($carry[$col + $k] ?? 0, $rowspan);
                }
                $col += $colspan;
            }
            $widths[] = count(array_filter($taken));
            $carry = array_map(fn (int $left) => max(0, $left - 1), $carry);
        }

        return count(array_unique($widths)) === 1 && array_sum($carry) === 0;
    }

    /** [[ ]] と {{ }} の外の区切りで分ける
     *
     * @return list<string>
     */
    private static function splitOutside(string $line, string $sep): array
    {
        $out = [];
        $depth = 0;
        $start = 0;
        $len = strlen($line);
        for ($k = 0; $k < $len; $k++) {
            $two = substr($line, $k, 2);
            if ($two === '[[' || $two === '{{') {
                $depth++;
                $k++;
            } elseif (($two === ']]' || $two === '}}') && $depth > 0) {
                $depth--;
                $k++;
            } elseif ($depth === 0 && preg_match($sep, $two) === 1) {
                $out[] = substr($line, $start, $k - $start);
                $start = $k + 2;
                $k++;
            }
        }
        $out[] = substr($line, $start);

        return $out;
    }

    /** [[ ]] と {{ }} の外に | がある（セルの書式） */
    private static function hasBarePipe(string $cell): bool
    {
        return count(self::splitOutside($cell, '/^\|/')) > 1;
    }

    private static function blank(string $line): bool
    {
        return trim($line) === '';
    }

    /** 段落を終わらせる行（見出し・箇条書き・表・整形済み・横線） */
    private static function startsConstruct(string $line): bool
    {
        $body = rtrim($line, "\n");

        return preg_match('/^(={1,6}).+\1[ \t]*$/u', $body) === 1
            || preg_match('/^[*#;:]/', $body) === 1
            || preg_match('/^\s*\{\|/', $body) === 1
            || preg_match('/^ \S/', $body) === 1
            || preg_match('/^-{4,}/', $body) === 1;
    }

    /** テンプレート・表・コメント・タグが閉じているか */
    public static function balanced(string $src): bool
    {
        // コメントの中は数えない
        if (substr_count($src, '<!--') > substr_count($src, '-->')) {
            return false;
        }
        $s = (string) preg_replace('/<!--.*?-->/s', '', $src);
        if (substr_count($s, '{{') > substr_count($s, '}}')) {
            return false;
        }
        if (preg_match_all('/^\s*\{\|/m', $s) > preg_match_all('/^\s*\|\}/m', $s)) {
            return false;
        }
        foreach (self::PAIRED_TAGS as $tag) {
            $open = preg_match_all('/<'.$tag.'(\s[^>]*)?(?<!\/)>/i', $s);
            $close = preg_match_all('/<\/'.$tag.'\s*>/i', $s);
            if ($open > $close) {
                return false;
            }
        }

        return true;
    }

    /**
     * 見たまま書くかたまりの中で、書けない部分（脚注・テンプレート・タグ・コメント・画像・SNS のリンク・カテゴリなど）を探す。
     * 返すのは [始まり, 長さ] の並び（バイト）。それ以外の字・太字・斜体・ページへのリンク・外部リンクは見たまま書ける。
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function atoms(string $src): array
    {
        $atoms = [];
        $len = strlen($src);
        $i = 0;
        while ($i < $len) {
            $rest = substr($src, $i, 12);
            $end = null;
            if (str_starts_with($rest, '<!--')) {
                $close = strpos($src, '-->', $i + 4);
                $end = $close === false ? $len : $close + 3;
            } elseif (str_starts_with($rest, '{{')) {
                $end = self::matchBraces($src, $i);
            } elseif (str_starts_with($rest, '[[')) {
                $close = self::matchBrackets($src, $i);
                $inner = substr($src, $i + 2, $close - $i - 4);
                $target = trim(explode('|', $inner, 2)[0]);
                $label = str_contains($inner, '|') ? explode('|', $inner, 2)[1] : '';
                $special = preg_match('/^:?\s*(ファイル|画像|File|Image|メディア|Media|カテゴリ|Category|利用者|User|ユーザー|グループ|Group)\s*:/iu', $target) === 1
                    || str_starts_with($target, ':')
                    || preg_match('/[{}<\[\]]|\'\'/', $label) === 1
                    || preg_match('/^[a-z-]+:/i', $target) === 1 && StockTitle::namespaceOf(explode(':', $target)[0]) === null;
                if ($special) {
                    $end = $close;
                } else {
                    $i = $close;

                    continue;
                }
            } elseif (preg_match('/^<\/?([a-zA-Z][a-zA-Z0-9]*)/', $rest, $m) === 1) {
                $end = self::matchTag($src, $i, strtolower($m[1]));
            } elseif (preg_match('/^\[(https?:)?\/\/[^\s\]]+\]/', substr($src, $i, 2048), $m) === 1) {
                // 番号だけの外部リンク [https://…]
                $end = $i + strlen($m[0]);
            } elseif (preg_match('/^\[(https?:)?\/\/[^\s\]]+\s+([^\]]*)\]/', substr($src, $i, 2048), $m) === 1) {
                if (preg_match('/[{}<\[]|\'\'/', $m[2]) === 1) {
                    $end = $i + strlen($m[0]);
                } else {
                    $i += strlen($m[0]);

                    continue;
                }
            } elseif (preg_match('/^__[A-Z]+__/', $rest, $m) === 1) {
                $end = $i + strlen($m[0]);
            } elseif (str_starts_with($rest, '~~~')) {
                $end = $i + strspn($src, '~', $i);
            }

            if ($end !== null) {
                $atoms[] = [$i, $end - $i];
                $i = $end;

                continue;
            }
            $i++;
        }

        return $atoms;
    }

    private static function matchBraces(string $s, int $i): int
    {
        $depth = 0;
        $len = strlen($s);
        while ($i < $len) {
            if (substr($s, $i, 2) === '{{') {
                $depth++;
                $i += 2;
            } elseif (substr($s, $i, 2) === '}}') {
                $depth--;
                $i += 2;
                if ($depth === 0) {
                    return $i;
                }
            } else {
                $i++;
            }
        }

        return $len;
    }

    private static function matchBrackets(string $s, int $i): int
    {
        $depth = 0;
        $len = strlen($s);
        while ($i < $len) {
            if (substr($s, $i, 2) === '[[') {
                $depth++;
                $i += 2;
            } elseif (substr($s, $i, 2) === ']]') {
                $depth--;
                $i += 2;
                if ($depth === 0) {
                    return $i;
                }
            } else {
                $i++;
            }
        }

        return $len;
    }

    private static function matchTag(string $s, int $i, string $tag): int
    {
        $gt = strpos($s, '>', $i);
        if ($gt === false) {
            return strlen($s);
        }
        $open = substr($s, $i, $gt - $i + 1);
        // 閉じタグだけ・自分で閉じるタグ・中身の無いタグ
        if (str_starts_with($open, '</') || str_ends_with($open, '/>') || in_array($tag, ['br', 'hr', 'wbr', 'img'], true)) {
            return $gt + 1;
        }
        $depth = 1;
        $pos = $gt + 1;
        while ($depth > 0 && preg_match('/<(\/?)'.preg_quote($tag, '/').'(\s[^>]*)?>/i', $s, $m, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $at = $m[0][1];
            $whole = $m[0][0];
            if ($m[1][0] === '/') {
                $depth--;
            } elseif (! str_ends_with($whole, '/>')) {
                $depth++;
            }
            $pos = $at + strlen($whole);
        }

        return $depth > 0 ? strlen($s) : $pos;
    }
}
