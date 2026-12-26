<?php

namespace App\Features\Priv8Stock;

/**
 * priv8: 脚注（<ref>・<references />）。MediaWiki では Cite 拡張が受け持つが、Parsoid の本体には入っていないので、
 * Parsoid に渡す前にウィキテキストのまま番号付きの脚注に書き換える（見た目は Wikipedia と同じ「[1]」と下の一覧）。
 *
 * - `<ref>中身</ref>` → 本文に [1]、一覧に「↑ 中身」
 * - `<ref name="a">中身</ref>` と `<ref name="a" />` は同じ番号
 * - `<references />`（または {{Reflist}}）の場所に一覧。無ければ本文の最後に置く
 */
class StockRefs
{
    private const REF = '/<ref(\s[^>]*?)?(?:\/>|>(.*?)<\/ref\s*>)/isu';

    private const LIST = '/<references\s*\/>|<references\s*>\s*<\/references\s*>|\{\{\s*(?:reflist|Reflist|脚注ヘルプ)[^}]*\}\}/u';

    public static function apply(string $wikitext): string
    {
        if (stripos($wikitext, '<ref') === false) {
            return $wikitext;
        }

        /** @var array<int, array{content: string, uses: int}> $notes */
        $notes = [];
        /** @var array<string, int> $named */
        $named = [];

        $body = (string) preg_replace_callback(self::REF, function (array $m) use (&$notes, &$named): string {
            $name = null;
            if (preg_match('/name\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s\/>]+))/u', $m[1] ?? '', $n) === 1) {
                $name = $n[1] !== '' ? $n[1] : (($n[2] ?? '') !== '' ? $n[2] : ($n[3] ?? ''));
            }
            $content = isset($m[2]) ? trim((string) preg_replace('/\s*\n\s*/u', ' ', $m[2])) : '';

            if ($name !== null && $name !== '' && isset($named[$name])) {
                $number = $named[$name];
                if ($notes[$number]['content'] === '' && $content !== '') {
                    $notes[$number]['content'] = $content;
                }
            } else {
                $number = count($notes) + 1;
                $notes[$number] = ['content' => $content, 'uses' => 0];
                if ($name !== null && $name !== '') {
                    $named[$name] = $number;
                }
            }
            $notes[$number]['uses']++;
            $use = $notes[$number]['uses'];

            return '<sup id="cite_ref-'.$number.'-'.$use.'" class="reference">[[#cite_note-'.$number.'|&#91;'.$number.'&#93;]]</sup>';
        }, $wikitext);

        if ($notes === []) {
            return $wikitext;
        }

        $list = "<ol class=\"references\">\n";
        foreach ($notes as $number => $note) {
            $back = $note['uses'] === 1
                ? '[[#cite_ref-'.$number.'-1|↑]]'
                : '↑ '.implode(' ', array_map(fn (int $i) => '<sup>[[#cite_ref-'.$number.'-'.$i.'|'.$i.']]</sup>', range(1, $note['uses'])));
            $list .= '<li id="cite_note-'.$number.'"><span class="mw-cite-backlink">'.$back.'</span> <span class="reference-text">'.$note['content']."</span></li>\n";
        }
        $list .= '</ol>';

        $placed = false;
        $body = (string) preg_replace_callback(self::LIST, function () use (&$placed, $list): string {
            if ($placed) {
                return '';
            }
            $placed = true;

            return $list;
        }, $body);

        return $placed ? $body : rtrim($body)."\n\n".$list."\n";
    }
}
