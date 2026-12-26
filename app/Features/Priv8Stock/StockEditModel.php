<?php

namespace App\Features\Priv8Stock;

use Dom\Comment;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * priv8: 見たまま編集（priv8-stock-visual-edit）に渡す、ページのかたまりごとのウィキテキストと HTML。
 *
 * 閲覧の本文と同じ HTML（StockRenderer）を、かたまりの境目に印（<!--pbN-->）を入れて作り、印で切り分ける。
 * 見たまま書くかたまりは、書けない部分（脚注・テンプレートなど）を <span data-stock-atom data-src="元の字"> で包む。
 * 編集画面は、触っていないかたまりを元の字のまま保存する（何も直さずに保存しても差分が出ない）。
 */
final class StockEditModel
{
    private const TEXT_INLINE = ['b', 'i', 'a', 'br', 'span'];

    /** いま組み立てているかたまりの元の字（表のセルの数を確かめる） */
    private string $currentSrc = '';

    public function __construct(private readonly StockRenderer $renderer) {}

    /**
     * @return array{prefix: string, blocks: list<array{kind: string, src: string, html: string}>, tail: string}
     */
    public function build(string $title, string $content, bool $membersVisible): array
    {
        $split = StockBlocks::split($content);
        $blocks = $split['blocks'];

        $marked = $split['prefix'];
        $atomSrc = [];
        foreach ($blocks as $i => $block) {
            $src = $block['src'];
            if ($block['kind'] !== 'raw') {
                $out = '';
                $at = 0;
                foreach (StockBlocks::atoms($src) as $k => [$start, $length]) {
                    $piece = substr($src, $start, $length);
                    $atomSrc["{$i}_{$k}"] = $piece;
                    $out .= substr($src, $at, $start - $at)."<!--wa{$i}_{$k}-->".$piece."<!--/wa{$i}_{$k}-->";
                    $at = $start + $length;
                }
                $src = $out.substr($src, $at);
            }
            $marked .= "<!--pb{$i}-->".$src;
        }
        $marked .= "\n<!--pend-->";

        $html = $this->renderer->render($title, $marked, $membersVisible)['html'];
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);
        $body = $doc->body;
        if ($body === null) {
            return ['prefix' => $split['prefix'], 'blocks' => array_map(fn ($b) => ['kind' => 'raw', 'src' => $b['src'], 'html' => ''], $blocks), 'tail' => ''];
        }

        // 上の階の節を、印ごとに組へ分ける。1つの節に印が2つ以上あれば（Parsoid が1つにまとめた）、そのかたまりはまとめる
        $count = count($blocks);
        $groupOf = range(0, max(0, $count - 1));
        /** @var array<int, list<Node>> $nodes */
        $nodes = [];
        $tail = [];
        $current = null;
        foreach (iterator_to_array($body->childNodes) as $child) {
            if ($child instanceof Comment && preg_match('/^p(b(\d+)|end)$/', (string) $child->data, $m) === 1) {
                $current = $m[1] === 'end' ? 'end' : (int) $m[2];

                continue;
            }
            $inside = $child instanceof Element ? $this->markersIn($child) : [];
            if ($inside !== []) {
                $first = $inside[0];
                $start = $this->markerAtStart($child) ? $first : $current;
                $ids = array_values(array_filter(array_merge([$start], $inside), fn ($m) => is_int($m)));
                if ($ids !== []) {
                    $lo = min($ids);
                    $hi = max($ids);
                    for ($k = $lo; $k <= $hi; $k++) {
                        $groupOf[$k] = $groupOf[$lo];
                    }
                }
                $owner = is_int($start) ? $start : ($start === 'end' ? 'end' : null);
                $current = end($inside);
            } else {
                $owner = $current;
            }
            if ($owner === 'end') {
                $tail[] = $child;
            } elseif (is_int($owner)) {
                $nodes[$owner][] = $child;
            }
        }

        // まとめたかたまりを1つにする
        $result = [];
        $index = 0;
        for ($i = 0; $i < $count; $i = $j) {
            $j = $i + 1;
            while ($j < $count && $groupOf[$j] === $groupOf[$i]) {
                $j++;
            }
            $src = '';
            $groupNodes = [];
            for ($k = $i; $k < $j; $k++) {
                $src .= $blocks[$k]['src'];
                foreach ($nodes[$k] ?? [] as $node) {
                    $groupNodes[] = $node;
                }
            }
            $kind = $j - $i === 1 ? $blocks[$i]['kind'] : 'raw';
            $result[] = $this->finish($doc, $index++, $kind, $src, $groupNodes, $atomSrc);
        }

        return ['prefix' => $split['prefix'], 'blocks' => $result, 'tail' => $this->outer($tail)];
    }

    /**
     * @param  list<Node>  $nodes
     * @param  array<string, string>  $atomSrc
     * @return array{kind: string, src: string, html: string}
     */
    private function finish(HTMLDocument $doc, int $index, string $kind, string $src, array $nodes, array $atomSrc): array
    {
        $elements = array_values(array_filter($nodes, fn (Node $n) => ! ($n instanceof Text && trim((string) $n->textContent) === '') && ! $n instanceof Comment));

        $this->currentSrc = $src;
        if ($kind !== 'raw' && $this->wrapAtoms($doc, $nodes, $atomSrc) && $this->writable($kind, $elements)) {
            foreach ($elements as $el) {
                if ($el instanceof Element) {
                    $el->setAttribute('data-block', (string) $index);
                    // 表の「{|」の後ろの書式（class など）。書き直すときにそのまま戻す
                    if ($kind === 'table' && preg_match('/^\{\|(.*)$/m', $src, $m) === 1) {
                        $el->setAttribute('data-stock-attrs', trim($m[1]));
                        // 表見出しは、元の字（data-stock-caption）と見せる字（data-stock-caption-text）にして外す。エディターの表は
                        // 行しか持てないので、表見出しは表の属性として持つ
                        if (preg_match('/^\{\|.*\n\|\+(.*)$/m', $src, $c) === 1) {
                            $el->setAttribute('data-stock-caption', trim($c[1]));
                        }
                        foreach (iterator_to_array($el->childNodes) as $child) {
                            if ($child instanceof Element && strtolower($child->tagName) === 'caption') {
                                $el->setAttribute('data-stock-caption-text', trim((string) $child->textContent));
                                $child->remove();
                            }
                        }
                        // 行ごとの元のソース。触っていない行は書き直さずにこのまま戻す（2026-12-23）
                        $rowSrc = StockBlocks::tableRowSources($src) ?? [];
                        $trs = iterator_to_array($el->querySelectorAll('tr'));
                        if (count($trs) === count($rowSrc)) {
                            foreach ($trs as $k => $tr) {
                                $tr->setAttribute('data-stock-src', $rowSrc[$k]);
                            }
                        }
                        // セルの書式（「align="right" | 字」の | の手前）。書き直すときにそのまま戻す。結合（colspan・rowspan）は
                        // エディターが持つので外しておく（2026-12-23）
                        $cellAttrs = StockBlocks::tableCellAttrs($src) ?? [];
                        foreach (iterator_to_array($el->querySelectorAll('th, td')) as $k => $cell) {
                            $own = trim((string) preg_replace('/\b(colspan|rowspan)\s*=\s*("[^"]*"|\'[^\']*\'|\S+)/i', '', $cellAttrs[$k] ?? ''));
                            if ($own !== '') {
                                $cell->setAttribute('data-stock-attrs', (string) preg_replace('/\s+/', ' ', $own));
                            }
                        }
                    }
                }
            }

            return ['kind' => 'text', 'src' => $src, 'html' => $this->outer($elements)];
        }

        $this->unwrapAtoms($nodes);

        return ['kind' => 'raw', 'src' => $src, 'html' => $this->outer($nodes)];
    }

    /** 見たまま書ける形か（見出し1つ／段落だけ／箇条書きだけで、中は字・太字・斜体・リンク・改行・包んだ箱だけ） */
    private function writable(string $kind, array $elements): bool
    {
        if ($elements === []) {
            return false;
        }
        foreach ($elements as $el) {
            if (! $el instanceof Element) {
                return false;
            }
            $tag = strtolower($el->tagName);
            $ok = match ($kind) {
                'heading' => count($elements) === 1 && preg_match('/^h[1-6]$/', $tag) === 1 && $this->inlineOnly($el),
                'paragraph' => $tag === 'p' && $this->inlineOnly($el),
                'list' => in_array($tag, ['ul', 'ol'], true) && $this->listOnly($el),
                'indent' => count($elements) === 1 && $tag === 'dl' && $this->indentOnly($el),
                'table' => count($elements) === 1 && $tag === 'table' && $this->tableOnly($el) === StockBlocks::tableCells($this->currentSrc),
                default => false,
            };
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    private function inlineOnly(Element $el): bool
    {
        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof Text || $child instanceof Comment) {
                continue;
            }
            if (! $child instanceof Element) {
                return false;
            }
            if ($child->hasAttribute('data-stock-atom')) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (! in_array($tag, self::TEXT_INLINE, true)) {
                return false;
            }
            if ($tag === 'span' && $child->attributes->length > 0) {
                return false;
            }
            if ($tag === 'a' && ! $child->hasAttribute('href')) {
                return false;
            }
            if (! $this->inlineOnly($child)) {
                return false;
            }
        }

        return true;
    }

    private function listOnly(Element $list): bool
    {
        foreach (iterator_to_array($list->childNodes) as $li) {
            if ($li instanceof Text && trim((string) $li->textContent) === '') {
                continue;
            }
            if (! $li instanceof Element || strtolower($li->tagName) !== 'li') {
                return false;
            }
            foreach (iterator_to_array($li->childNodes) as $child) {
                if ($child instanceof Element && in_array(strtolower($child->tagName), ['ul', 'ol'], true)) {
                    if (! $this->listOnly($child)) {
                        return false;
                    }
                } elseif ($child instanceof Element && ! $child->hasAttribute('data-stock-atom')) {
                    $tag = strtolower($child->tagName);
                    if (! in_array($tag, self::TEXT_INLINE, true) || ($tag === 'span' && $child->attributes->length > 0) || ($tag === 'a' && ! $child->hasAttribute('href')) || ! $this->inlineOnly($child)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * 表の中が行（tr）とセル（th・td）だけで、セルの中は字・太字・斜体・リンク・改行・包んだ箱と、それだけの段落（続きの行）。
     * 結合したセルも書ける（2026-12-23）
     */
    private function tableOnly(Element $table): int
    {
        $cells = 0;
        foreach (iterator_to_array($table->childNodes) as $part) {
            if ($part instanceof Text && trim((string) $part->textContent) === '') {
                continue;
            }
            if (! $part instanceof Element) {
                return 0;
            }
            $tag = strtolower($part->tagName);
            if ($tag === 'caption') {
                if (! $this->inlineOnly($part)) {
                    return 0;
                }

                continue;
            }
            $trs = $tag === 'tr' ? [$part] : (in_array($tag, ['tbody', 'thead'], true) ? iterator_to_array($part->childNodes) : null);
            if ($trs === null) {
                return 0;
            }
            foreach ($trs as $tr) {
                if ($tr instanceof Text && trim((string) $tr->textContent) === '') {
                    continue;
                }
                if (! $tr instanceof Element || strtolower($tr->tagName) !== 'tr') {
                    return 0;
                }
                foreach (iterator_to_array($tr->childNodes) as $cell) {
                    if ($cell instanceof Text && trim((string) $cell->textContent) === '') {
                        continue;
                    }
                    if (! $cell instanceof Element || ! in_array(strtolower($cell->tagName), ['th', 'td'], true) || ! $this->cellOnly($cell)) {
                        return 0;
                    }
                    $cells++;
                }
            }
        }

        return $cells;
    }

    /** セルの中: 字・太字などのほかに、続きの行の段落（中は字・太字などだけ）があってよい */
    private function cellOnly(Element $cell): bool
    {
        foreach (iterator_to_array($cell->childNodes) as $child) {
            if ($child instanceof Element && strtolower($child->tagName) === 'p') {
                if (! $this->inlineOnly($child)) {
                    return false;
                }

                continue;
            }
            if ($child instanceof Element && ! $child->hasAttribute('data-stock-atom')) {
                $tag = strtolower($child->tagName);
                if (! in_array($tag, self::TEXT_INLINE, true) || ($tag === 'span' && $child->attributes->length > 0) || ($tag === 'a' && ! $child->hasAttribute('href')) || ! $this->inlineOnly($child)) {
                    return false;
                }
            } elseif (! $child instanceof Element && ! $child instanceof Text && ! $child instanceof Comment) {
                return false;
            }
        }

        return true;
    }

    private function indentOnly(Element $dl): bool
    {
        foreach (iterator_to_array($dl->childNodes) as $dd) {
            if ($dd instanceof Text && trim((string) $dd->textContent) === '') {
                continue;
            }
            if (! $dd instanceof Element || strtolower($dd->tagName) !== 'dd' || ! $this->inlineOnly($dd)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 書けない部分（<!--waI_K--> … <!--/waI_K-->）を <span data-stock-atom data-src> で包む。印が同じ親の中に無ければ false
     *
     * @param  list<Node>  $nodes
     * @param  array<string, string>  $atomSrc
     */
    private function wrapAtoms(HTMLDocument $doc, array $nodes, array $atomSrc): bool
    {
        $opens = [];
        foreach ($nodes as $node) {
            foreach ($this->comments($node) as $comment) {
                if (preg_match('/^wa(\d+_\d+)$/', (string) $comment->data, $m) === 1) {
                    $opens[$m[1]] = $comment;
                }
            }
        }
        foreach ($opens as $id => $open) {
            $nodesBetween = [];
            $close = null;
            for ($n = $open->nextSibling; $n !== null; $n = $n->nextSibling) {
                if ($n instanceof Comment && $n->data === '/wa'.$id) {
                    $close = $n;
                    break;
                }
                $nodesBetween[] = $n;
            }
            // 行の終わりの箱は、閉じの印が段落の外（すぐ後ろ）に出される（Parsoid がコメントを段落の外へ動かす）
            if ($close === null) {
                $close = $this->closeAfterParent($open, '/wa'.$id);
            }
            if ($close === null || ! isset($atomSrc[$id])) {
                return false;
            }
            $span = $doc->createElement('span');
            $span->setAttribute('data-stock-atom', '');
            $span->setAttribute('data-src', $atomSrc[$id]);
            $open->parentNode?->insertBefore($span, $open);
            foreach ($nodesBetween as $n) {
                $span->append($n);
            }
            // 中の印（入れ子の箱）は消す
            foreach ($this->comments($span) as $c) {
                $c->remove();
            }
            $open->remove();
            $close->remove();
        }

        return true;
    }

    private function closeAfterParent(Comment $open, string $data): ?Comment
    {
        for ($node = $open->parentNode; $node !== null && ! ($node instanceof Element && strtolower($node->tagName) === 'body'); $node = $node->parentNode) {
            for ($n = $node->nextSibling; $n !== null; $n = $n->nextSibling) {
                if ($n instanceof Comment && $n->data === $data) {
                    return $n;
                }
                if (! ($n instanceof Text && trim((string) $n->textContent) === '') && ! $n instanceof Comment) {
                    break;
                }
            }
            if ($node->nextSibling !== null && ! ($node->nextSibling instanceof Text && trim((string) $node->nextSibling->textContent) === '')) {
                // 段落の後ろに、ほかのものが続いている
                if (! ($node->nextSibling instanceof Comment)) {
                    return null;
                }
            }
        }

        return null;
    }

    /** @param list<Node> $nodes */
    private function unwrapAtoms(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Element) {
                foreach (iterator_to_array($node->querySelectorAll('span[data-stock-atom]')) as $span) {
                    foreach (iterator_to_array($span->childNodes) as $c) {
                        $span->parentNode?->insertBefore($c, $span);
                    }
                    $span->remove();
                }
            }
        }
    }

    /**
     * かたまりの境目の印（pbN・pend）。節の中にあるもの
     *
     * @return list<int|string>
     */
    private function markersIn(Element $el): array
    {
        $found = [];
        foreach ($this->comments($el) as $c) {
            if (preg_match('/^p(b(\d+)|end)$/', (string) $c->data, $m) === 1) {
                $found[] = $m[1] === 'end' ? 'end' : (int) $m[2];
            }
        }

        return $found;
    }

    /** 節の中の最初の印より前に、字も画像なども無いか */
    private function markerAtStart(Element $el): bool
    {
        $walk = function (Node $node) use (&$walk): ?bool {
            foreach (iterator_to_array($node->childNodes) as $c) {
                if ($c instanceof Comment && preg_match('/^p(b\d+|end)$/', (string) $c->data) === 1) {
                    return true;
                }
                if ($c instanceof Text && trim((string) $c->textContent) !== '') {
                    return false;
                }
                if ($c instanceof Element) {
                    if (in_array(strtolower($c->tagName), ['img', 'hr', 'br', 'table', 'figure', 'audio', 'video'], true)) {
                        return false;
                    }
                    $r = $walk($c);
                    if ($r !== null) {
                        return $r;
                    }
                }
            }

            return null;
        };

        return $walk($el) ?? false;
    }

    /** @return list<Comment> */
    private function comments(Node $node): array
    {
        if ($node instanceof Comment) {
            return [$node];
        }
        $out = [];
        foreach (iterator_to_array($node->childNodes) as $c) {
            foreach ($this->comments($c) as $found) {
                $out[] = $found;
            }
        }

        return $out;
    }

    /** @param list<Node> $nodes */
    private function outer(array $nodes): string
    {
        $html = '';
        foreach ($nodes as $node) {
            foreach ($this->comments($node) as $c) {
                if (preg_match('/^\/?(wa\d+_\d+|pb\d+|pend)$/', (string) $c->data) === 1 && $c->parentNode !== null) {
                    $c->parentNode->removeChild($c);
                }
            }
            if ($node instanceof Comment) {
                continue;
            }
            $html .= $node instanceof Element ? $node->outerHTML : ($node->ownerDocument?->saveHtml($node) ?? '');
        }

        return $html;
    }
}
