<?php

namespace App\Support;

use App\Models\Group;
use App\Models\Member;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 本文の `#グループ名` を、そのグループへのリンクにする。
 *
 * メンションと違って範囲は保存しない。表示のたびに、今あるグループの名前と突き合わせる。
 * 全グループは全メンバーに見える（GroupPolicy::view）ので、リンクにしても明かすものはない。
 * 規則はクライアントの resources/js/lib/group-tags.ts と同じにしてある（両方のテストが同じ例を持つ）:
 *
 * - `#` か `＃` が本文の先頭か空白の直後にある
 * - その後ろに続く文字列が、いちばん長く一致するグループ名（同名なら id の小さいほう）
 * - 名前が英数字で終わり、すぐ後ろにも英数字が続くときは一致にしない（`#ab` が `#abc` の頭を取らない）
 */
final class GroupTags
{
    /**
     * @return list<array{id: int, name: string, current?: string, unlisted?: true}> longest name first, then lowest id
     */
    public static function groups(): array
    {
        if (! config('priv8.group_tags') || ! Feature::Group->enabled()) {
            return [];
        }

        return once(function (): array {
            try {
                // priv8: 一覧に出さない印（priv8_group_flags.unlisted）も同じ問い合わせで読む（2026-12-20）。
                // 印の表がまだ無いサイト（移行の前）では、印なしでグループだけ読む
                try {
                    $rows = Group::query()
                        ->leftJoin('priv8_group_flags', 'priv8_group_flags.group_id', '=', 'groups.id')
                        ->orderBy('groups.id')
                        ->get(['groups.id', 'groups.name', 'priv8_group_flags.unlisted']);
                } catch (QueryException) {
                    $rows = Group::query()->orderBy('id')->get(['id', 'name']);
                }
            } catch (QueryException) {
                // No groups table (a database-less unit test, a site mid-install): render with no
                // group links rather than fail the whole body over a decoration.
                return [];
            }

            $groups = $rows
                ->map(fn (Group $group): array => ['id' => (int) $group->getKey(), 'name' => (string) $group->name])
                ->filter(fn (array $group): bool => $group['name'] !== '' && preg_match('/[\r\n]/', $group['name']) !== 1)
                ->values()
                ->all();

            $groups = array_merge($groups, self::formerNames($groups));

            // priv8: 一覧に出さないグループ（Priv8GroupFlags の unlisted）に印を付ける。本文のリンクにはなるが、# の候補には出さない（2026-12-19）
            $unlisted = $rows->filter(fn (Group $g): bool => (bool) $g->getAttribute('unlisted'))->map(fn (Group $g): int => (int) $g->getKey())->flip()->all();
            if ($unlisted !== []) {
                $groups = array_map(fn (array $g): array => isset($unlisted[$g['id']]) ? $g + ['unlisted' => true] : $g, $groups);
            }

            // usort is stable, so equal lengths keep the id order and the older group wins a tie.
            // priv8: 以前の名前は今の名前の後ろに足したので、同じ長さなら今の名前が勝つ。
            usort($groups, fn (array $a, array $b): int => mb_strlen($b['name']) <=> mb_strlen($a['name']));

            return $groups;
        });
    }

    /**
     * priv8: グループの以前の名前（priv8_group_former_names）。`current` に今の名前を付け、照合では今の名前と同じ
     * グループへのリンクにして、今の名前で出す（2026-12-18）。どれかのグループの今の名前と同じに読めるもの
     * （大文字・小文字、空白・-・_ の違いを無視して）は足さない（その名前は今のグループのもの）。
     *
     * @param  list<array{id: int, name: string}>  $groups
     * @return list<array{id: int, name: string, current: string}>
     */
    private static function formerNames(array $groups): array
    {
        try {
            $rows = DB::table('priv8_group_former_names')->orderBy('id')->get(['group_id', 'name']);
        } catch (QueryException) {
            return [];
        }
        $current = [];
        $taken = [];
        foreach ($groups as $group) {
            $current[$group['id']] = $group['name'];
            $taken[self::loose($group['name'])] = true;
        }
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row->group_id;
            $name = (string) $row->name;
            $key = self::loose($name);
            if (! isset($current[$id]) || $name === '' || isset($taken[$key]) || preg_match('/[\r\n]/', $name) === 1) {
                continue;
            }
            $taken[$key] = true;
            $out[] = ['id' => $id, 'name' => $name, 'current' => $current[$id]];
        }

        return $out;
    }

    private static function loose(string $name): string
    {
        return implode('', array_map(self::fold(...), mb_str_split($name)));
    }

    /**
     * priv8: 「#名前」「@名前」の行き先（グループとメンバー）。
     *
     * @return list<array{id: int, name: string, href?: string}> longest name first
     */
    public static function targets(): array
    {
        return once(function (): array {
            $user = auth()->user();
            $all = [...self::groups(), ...($user instanceof Member ? [...self::members()] : [])];
            // usort は安定なので、同じ長さならグループ（先に並べた）が勝つ
            usort($all, fn (array $a, array $b): int => mb_strlen($b['name']) <=> mb_strlen($a['name']));

            return $all;
        });
    }

    private const MEMBER_LIMIT = 2000;

    /**
     * 「@名前」の行き先のメンバー（priv8-mentions-everywhere、2026-12-04）。同じ名前なら先に登録した人。
     *
     * @return list<array{id: int, name: string, href: string, marker: '@'}>
     */
    public static function members(): array
    {
        if (! config('priv8.group_tags')) {
            return [];
        }

        return once(function (): array {
            try {
                $rows = Member::query()->where('is_login_rejected', false)->orderBy('id')->limit(self::MEMBER_LIMIT)->get(['id', 'name']);
            } catch (QueryException) {
                return [];
            }
            $seen = [];
            $out = [];
            foreach ($rows as $member) {
                $name = (string) $member->name;
                if ($name === '' || isset($seen[$name]) || preg_match('/[\r\n]/', $name) === 1) {
                    continue;
                }
                $seen[$name] = true;
                $out[] = ['id' => (int) $member->id, 'name' => $name, 'href' => '/m'.$member->id, 'marker' => '@'];
            }

            return $out;
        });
    }

    /**
     * @param  list<array{id: int, name: string, href?: string}>|null  $groups  defaults to every group and member
     * @return list<array{groupId: int, offset: int, length: int, href?: string, label?: string}> code points, ascending, non-overlapping
     */
    public static function ranges(?string $text, ?array $groups = null): array
    {
        $text = (string) $text;

        // The marker is checked first, so a body without one never reads the groups at all.
        if (! str_contains($text, '#') && ! str_contains($text, '＃') && ! str_contains($text, '@') && ! str_contains($text, '＠')) {
            return [];
        }

        $groups ??= self::targets();
        if ($groups === []) {
            return [];
        }

        $chars = mb_str_split($text);
        $count = count($chars);
        $ranges = [];

        for ($i = 0; $i < $count; $i++) {
            $at = $chars[$i] === '@' || $chars[$i] === '＠';
            if ((! $at && $chars[$i] !== '#' && $chars[$i] !== '＃') || ($i > 0 && ! self::isSpace($chars[$i - 1]))) {
                continue;
            }

            foreach ($groups as $group) {
                if ((($group['marker'] ?? null) === '@') !== $at) {
                    continue;
                }
                $name = mb_str_split($group['name']);
                $length = count($name);

                if ($i + 1 + $length > $count || ! self::sameName(array_slice($chars, $i + 1, $length), $name, $at)) {
                    continue;
                }

                $next = $chars[$i + 1 + $length] ?? '';
                if (self::isWord($name[$length - 1]) && self::isWord($next)) {
                    continue;
                }

                $range = ['groupId' => $group['id'], 'offset' => $i, 'length' => 1 + $length] + (isset($group['href']) ? ['href' => $group['href']] : []);
                // priv8: グループは、書いた字（#dbk・#以前の名前）でなく今の名前で出す
                if (! $at && ! isset($group['href'])) {
                    $label = $chars[$i].($group['current'] ?? $group['name']);
                    if ($label !== implode('', array_slice($chars, $i, 1 + $length))) {
                        $range['label'] = $label;
                    }
                }
                $ranges[] = $range;
                $i += $length;

                break;
            }
        }

        return $ranges;
    }

    /**
     * Plain text as HTML, with each group tag an anchor and the rest passed through $plain (which
     * escapes it). The anchor's own text is escaped and never autolinked.
     *
     * @param  callable(string): string  $plain
     */
    public static function render(string $text, callable $plain): string
    {
        $ranges = self::ranges($text);

        if ($ranges === []) {
            return $plain($text);
        }

        $html = '';
        $cursor = 0;

        foreach ($ranges as $range) {
            $html .= $plain(mb_substr($text, $cursor, $range['offset'] - $cursor));
            $html .= self::anchor($range, $range['label'] ?? mb_substr($text, $range['offset'], $range['length']));
            $cursor = $range['offset'] + $range['length'];
        }

        return $html.$plain(mb_substr($text, $cursor));
    }

    /**
     * Group tags in already-rendered, already-sanitized HTML (a Markdown body): only text nodes are
     * read, and never those inside a link or code, so no markup the sanitizer passed is rewritten.
     */
    public static function linkHtml(string $html): string
    {
        if ((! str_contains($html, '#') && ! str_contains($html, '＃') && ! str_contains($html, '@') && ! str_contains($html, '＠')) || self::targets() === []) {
            return $html;
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><div id="priv8-group-tags">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->getElementById('priv8-group-tags');
        if (! $root instanceof DOMElement) {
            return $html;
        }

        $changed = false;
        $texts = (new DOMXPath($document))->query('.//text()[not(ancestor::a) and not(ancestor::code) and not(ancestor::pre)]', $root);

        foreach ($texts === false ? [] : iterator_to_array($texts) as $node) {
            if ($node instanceof DOMText && self::replaceText($document, $node)) {
                $changed = true;
            }
        }

        if (! $changed) {
            return $html;
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $document->saveHTML($child);
        }

        return $out;
    }

    private static function replaceText(DOMDocument $document, DOMText $node): bool
    {
        $text = $node->data;
        $ranges = self::ranges($text);

        if ($ranges === []) {
            return false;
        }

        $parent = $node->parentNode;
        if (! $parent instanceof DOMNode) {
            return false;
        }

        $cursor = 0;
        foreach ($ranges as $range) {
            $parent->insertBefore($document->createTextNode(mb_substr($text, $cursor, $range['offset'] - $cursor)), $node);
            $anchor = $document->createElement('a');
            $anchor->setAttribute('href', self::href($range));
            $anchor->setAttribute('class', 'group-tag');
            $anchor->appendChild($document->createTextNode($range['label'] ?? mb_substr($text, $range['offset'], $range['length'])));
            $parent->insertBefore($anchor, $node);
            $cursor = $range['offset'] + $range['length'];
        }
        $parent->insertBefore($document->createTextNode(mb_substr($text, $cursor)), $node);
        $parent->removeChild($node);

        return true;
    }

    /** @param array{groupId: int, href?: string} $range */
    private static function anchor(array $range, string $label): string
    {
        return '<a href="'.e(self::href($range)).'" class="group-tag">'.e($label).'</a>';
    }

    /** @param array{groupId: int, href?: string} $range */
    private static function href(array $range): string
    {
        // priv8: グループは短い URL（/g{id}、priv8-short-urls）
        return url($range['href'] ?? '/g'.$range['groupId']);
    }

    private static function isSpace(string $char): bool
    {
        return preg_match('/^[\s\p{Z}]$/u', $char) === 1;
    }

    private static function isWord(string $char): bool
    {
        return preg_match('/^[A-Za-z0-9_]$/', $char) === 1;
    }

    /**
     * priv8: `#` は、大文字・小文字の違いと、空白・`-`・`_` の違いを無視して名前と比べる（`#dbk`・`#road-to-2027` が
     * 「DBK」「Road to 2027」になる。グループ名を Stock のページ名にそろえたとき、2026-12-18）。`@` の名前はそのまま比べる。
     * 画面側の resources/js/lib/group-tags.ts の sameName と同じ規則。
     *
     * @param  list<string>  $text
     * @param  list<string>  $name
     */
    private static function sameName(array $text, array $name, bool $at): bool
    {
        if ($at) {
            return $text === $name;
        }
        foreach ($name as $k => $char) {
            if (self::fold($char) !== self::fold($text[$k] ?? '')) {
                return false;
            }
        }

        return true;
    }

    private static function fold(string $char): string
    {
        return $char === '-' || $char === '_' ? ' ' : mb_strtolower($char);
    }
}
