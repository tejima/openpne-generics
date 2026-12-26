<?php

namespace App\Features\Priv8Nav;

use Illuminate\Support\Str;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\Strikethrough\Strikethrough;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;

/**
 * priv8: リンク集の本文（Tiptap の JSON。元の Stock のエディタで書いていた形のまま持つ）と Markdown の相互変換。
 * 書く画面（LinkPageController）と NavMenu::parse が使う。Markdown の 1 回の改行は段落の中の改行にし、生の HTML は文字のまま入れる。
 */
final class LinkMarkdown
{
    // Tiptap → Markdown --------------------------------------------------------------------------

    /** @param array<string, mixed>|null $doc */
    public static function fromDoc(?array $doc): string
    {
        if ($doc === null) {
            return '';
        }

        return rtrim(self::blocks($doc['content'] ?? []), "\n");
    }

    /** @param list<mixed> $nodes */
    private static function blocks(array $nodes): string
    {
        $out = [];
        foreach ($nodes as $node) {
            if (is_array($node)) {
                $out[] = self::block($node);
            }
        }

        return implode("\n\n", array_filter($out, fn ($b) => $b !== null));
    }

    /** @param array<string, mixed> $node */
    private static function block(array $node): ?string
    {
        $children = $node['content'] ?? [];

        return match ($node['type'] ?? null) {
            'paragraph' => self::inline($children),
            'heading' => str_repeat('#', max(1, min(6, (int) ($node['attrs']['level'] ?? 1)))).' '.self::inline($children),
            'bulletList' => self::listItems($children, fn () => '- '),
            'orderedList' => self::listItems($children, fn (int $i) => ((int) ($node['attrs']['start'] ?? 1) + $i).'. '),
            'taskList' => self::listItems($children, fn (int $i, array $item) => '- ['.(($item['attrs']['checked'] ?? false) ? 'x' : ' ').'] '),
            'blockquote' => self::prefixLines(self::blocks($children), '> ', '>'),
            'codeBlock' => self::fence($node),
            'horizontalRule' => '---',
            default => $children === [] ? null : self::blocks($children),
        };
    }

    /**
     * @param  list<mixed>  $items
     * @param  callable(int, array<string, mixed>): string  $marker
     */
    private static function listItems(array $items, callable $marker): string
    {
        $lines = [];
        $i = 0;
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $mark = $marker($i++, $item);
            // 項目の中身は空行でつながず、続く行は印の幅だけ下げる（入れ子のリストもこれで並ぶ）
            $parts = [];
            foreach (($item['content'] ?? []) as $child) {
                if (is_array($child)) {
                    $parts[] = self::block($child) ?? '';
                }
            }
            $body = implode("\n", $parts);
            $lines[] = $mark.self::prefixLines($body, str_repeat(' ', mb_strlen($mark)), '', skipFirst: true);
        }

        return implode("\n", $lines);
    }

    private static function prefixLines(string $text, string $prefix, string $emptyPrefix, bool $skipFirst = false): string
    {
        $lines = explode("\n", $text);
        foreach ($lines as $n => $line) {
            if ($skipFirst && $n === 0) {
                continue;
            }
            $lines[$n] = $line === '' ? $emptyPrefix : $prefix.$line;
        }

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $node */
    private static function fence(array $node): string
    {
        $text = '';
        foreach (($node['content'] ?? []) as $child) {
            $text .= is_array($child) ? (string) ($child['text'] ?? '') : '';
        }
        // 本文に ``` があれば、それより長い柵にする
        preg_match_all('/`{3,}/', $text, $runs);
        $fence = str_repeat('`', max(3, ...array_map(fn ($r) => strlen($r) + 1, $runs[0] ?: [''])));
        $lang = (string) ($node['attrs']['language'] ?? '');

        return $fence.$lang."\n".$text."\n".$fence;
    }

    /** @param list<mixed> $nodes */
    private static function inline(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['type'] ?? null) === 'hardBreak') {
                $out .= "\n";

                continue;
            }
            if (($node['type'] ?? null) !== 'text') {
                $out .= self::inline($node['content'] ?? []);

                continue;
            }
            $out .= self::marked((string) ($node['text'] ?? ''), $node['marks'] ?? []);
        }

        return $out;
    }

    /** @param list<mixed> $marks */
    private static function marked(string $text, array $marks): string
    {
        $types = [];
        $href = null;
        foreach ($marks as $mark) {
            if (is_array($mark)) {
                $types[] = $mark['type'] ?? '';
                if (($mark['type'] ?? null) === 'link') {
                    $href = (string) ($mark['attrs']['href'] ?? '');
                }
            }
        }

        if (in_array('code', $types, true)) {
            $ticks = str_repeat('`', self::longestRun($text, '`') + 1);
            $pad = str_starts_with($text, '`') || str_ends_with($text, '`') ? ' ' : '';
            $core = $ticks.$pad.$text.$pad.$ticks;
        } else {
            $core = self::escape($text);
        }

        // 印の内側に空白があると Markdown は印として読まないので、前後の空白は外に出す
        preg_match('/^(\s*)(.*?)(\s*)$/su', $core, $m);
        [$lead, $core, $trail] = [$m[1], $m[2], $m[3]];
        if ($core === '') {
            return $lead.$trail;
        }

        if (in_array('strike', $types, true)) {
            $core = '~~'.$core.'~~';
        }
        if (in_array('italic', $types, true)) {
            $core = '*'.$core.'*';
        }
        if (in_array('bold', $types, true)) {
            $core = '**'.$core.'**';
        }
        if ($href !== null && $href !== '') {
            $core = '['.$core.']('.str_replace([' ', ')'], ['%20', '%29'], $href).')';
        }

        return $lead.$core.$trail;
    }

    private static function escape(string $text): string
    {
        $text = (string) preg_replace('/([\\\\`*_\[\]~<])/u', '\\\\$1', $text);

        // 行の頭で、ブロックの印に読まれるもの
        return (string) preg_replace(['/^(\s*)([#>+\-])/mu', '/^(\s*)(\d+)([.)])/mu'], ['$1\\\\$2', '$1$2\\\\$3'], $text);
    }

    private static function longestRun(string $text, string $char): int
    {
        preg_match_all('/'.preg_quote($char, '/').'+/', $text, $runs);

        return max(0, ...array_map('strlen', $runs[0] ?: ['']));
    }

    // Markdown → Tiptap --------------------------------------------------------------------------

    /** @return array{type: 'doc', content: list<array<string, mixed>>} */
    public static function toDoc(string $markdown): array
    {
        $environment = new Environment(['html_input' => 'allow', 'allow_unsafe_links' => true]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new StrikethroughExtension);
        $environment->addExtension(new TaskListExtension);
        // 文中の https://… もリンクにする（エディタで打てばそうなるのと同じ）
        $environment->addExtension(new AutolinkExtension);
        $document = (new MarkdownParser($environment))->parse(str_replace("\r\n", "\n", $markdown));

        return ['type' => 'doc', 'content' => self::blockNodes($document)];
    }

    /** @return list<array<string, mixed>> */
    private static function blockNodes(Node $parent): array
    {
        $out = [];
        foreach ($parent->children() as $child) {
            $node = self::blockNode($child);
            if ($node !== null) {
                $out[] = $node;
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function blockNode(Node $node): ?array
    {
        return match (true) {
            $node instanceof Paragraph => self::withContent(['type' => 'paragraph'], self::inlineNodes($node, [])),
            $node instanceof Heading => self::withContent(['type' => 'heading', 'attrs' => ['level' => max(1, min(3, $node->getLevel()))]], self::inlineNodes($node, [])),
            $node instanceof ListBlock => self::listNode($node),
            $node instanceof BlockQuote => ['type' => 'blockquote', 'content' => self::blockNodes($node) ?: [['type' => 'paragraph']]],
            $node instanceof FencedCode => self::codeNode(rtrim($node->getLiteral(), "\n"), Str::trim(explode(' ', $node->getInfo() ?? '')[0]) ?: null),
            $node instanceof IndentedCode => self::codeNode(rtrim($node->getLiteral(), "\n"), null),
            $node instanceof ThematicBreak => ['type' => 'horizontalRule'],
            $node instanceof HtmlBlock => self::withContent(['type' => 'paragraph'], self::textNodes(rtrim($node->getLiteral(), "\n"), [])),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private static function listNode(ListBlock $list): array
    {
        $isTask = false;
        foreach ($list->children() as $item) {
            if (self::taskMarker($item) !== null) {
                $isTask = true;
                break;
            }
        }

        $items = [];
        foreach ($list->children() as $item) {
            if (! $item instanceof ListItem) {
                continue;
            }
            $content = self::blockNodes($item);
            // Tiptap の項目は段落から始まる
            if ($content === [] || ($content[0]['type'] ?? null) !== 'paragraph') {
                array_unshift($content, ['type' => 'paragraph']);
            }
            $items[] = $isTask
                ? ['type' => 'taskItem', 'attrs' => ['checked' => self::taskMarker($item)?->isChecked() ?? false], 'content' => $content]
                : ['type' => 'listItem', 'content' => $content];
        }

        if ($isTask) {
            return ['type' => 'taskList', 'content' => $items];
        }
        if ($list->getListData()->type === ListBlock::TYPE_ORDERED) {
            return ['type' => 'orderedList', 'attrs' => ['start' => $list->getListData()->start ?? 1], 'content' => $items];
        }

        return ['type' => 'bulletList', 'content' => $items];
    }

    private static function taskMarker(Node $item): ?TaskListItemMarker
    {
        $first = $item->firstChild();
        $marker = $first instanceof Paragraph ? $first->firstChild() : null;

        return $marker instanceof TaskListItemMarker ? $marker : null;
    }

    /** @return array<string, mixed> */
    private static function codeNode(string $text, ?string $language): array
    {
        return self::withContent(['type' => 'codeBlock', 'attrs' => ['language' => $language]], $text === '' ? [] : [['type' => 'text', 'text' => $text]]);
    }

    /**
     * @param  list<array<string, mixed>>  $marks
     * @return list<array<string, mixed>>
     */
    private static function inlineNodes(Node $parent, array $marks): array
    {
        $out = [];
        foreach ($parent->children() as $child) {
            $out = [...$out, ...self::inlineNode($child, $marks)];
        }

        return self::mergeText($out);
    }

    /**
     * @param  list<array<string, mixed>>  $marks
     * @return list<array<string, mixed>>
     */
    private static function inlineNode(Node $node, array $marks): array
    {
        return match (true) {
            $node instanceof Text => self::textNodes($node->getLiteral(), $marks),
            $node instanceof Code => self::textNodes($node->getLiteral(), [...$marks, ['type' => 'code']]),
            $node instanceof Strong => self::inlineNodes($node, [...$marks, ['type' => 'bold']]),
            $node instanceof Emphasis => self::inlineNodes($node, [...$marks, ['type' => 'italic']]),
            $node instanceof Strikethrough => self::inlineNodes($node, [...$marks, ['type' => 'strike']]),
            $node instanceof Link => self::inlineNodes($node, [...$marks, ['type' => 'link', 'attrs' => ['href' => $node->getUrl()]]]),
            // 画像は本文に置けないので、リンクにする
            $node instanceof Image => self::textNodes(self::plainOf($node) ?: $node->getUrl(), [...$marks, ['type' => 'link', 'attrs' => ['href' => $node->getUrl()]]]),
            $node instanceof Newline => [['type' => 'hardBreak']],
            $node instanceof HtmlInline => self::textNodes($node->getLiteral(), $marks),
            $node instanceof TaskListItemMarker => [],
            default => self::inlineNodes($node, $marks),
        };
    }

    private static function plainOf(Node $node): string
    {
        $text = '';
        foreach ($node->iterator() as $n) {
            if ($n instanceof Text || $n instanceof Code) {
                $text .= $n->getLiteral();
            }
        }

        return $text;
    }

    /**
     * @param  list<array<string, mixed>>  $marks
     * @return list<array<string, mixed>>
     */
    private static function textNodes(string $text, array $marks): array
    {
        if ($text === '') {
            return [];
        }
        $node = ['type' => 'text', 'text' => $text];
        if ($marks !== []) {
            $node['marks'] = $marks;
        }

        return [$node];
    }

    /**
     * 同じ印の文字がとなり合えば一つにする（チェックリストの印を外したあとの頭の空白も落とす）。
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private static function mergeText(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $last = $out === [] ? null : $out[array_key_last($out)];
            if ($last !== null && ($last['type'] ?? null) === 'text' && ($node['type'] ?? null) === 'text' && ($last['marks'] ?? []) == ($node['marks'] ?? [])) {
                $out[array_key_last($out)]['text'] .= $node['text'];

                continue;
            }
            $out[] = $node;
        }
        if (($out[0]['type'] ?? null) === 'text') {
            $out[0]['text'] = ltrim($out[0]['text']);
            if ($out[0]['text'] === '') {
                array_shift($out);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<array<string, mixed>>  $content
     * @return array<string, mixed>
     */
    private static function withContent(array $node, array $content): array
    {
        if ($content !== []) {
            $node['content'] = $content;
        }

        return $node;
    }
}
