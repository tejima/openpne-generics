<?php

namespace App\Features\Priv8Stock;

/**
 * priv8: DynamicPageList の <dpl> の一部（ページの一覧を作る）。取り込んだ Wiki のページリストが使うので、
 * namespace・titlematch・nottitlematch・category・order・count だけを読み、箇条書きのリンクにする。
 * 公開範囲はここでは見ない（一覧に出るのは題だけで、開けば StockAccess が見る）。ただしゲストには公開のページだけ出す。
 */
final class StockDpl
{
    public static function apply(string $wikitext, bool $membersVisible): string
    {
        if (! str_contains($wikitext, '<dpl')) {
            return $wikitext;
        }

        return (string) preg_replace_callback('#<dpl>(.*?)</dpl>#is', fn (array $m) => self::listing($m[1], $membersVisible), $wikitext);
    }

    private static function listing(string $body, bool $membersVisible): string
    {
        $opt = [];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            if (preg_match('/^\s*([a-z]+)\s*=\s*(.*?)\s*$/i', $line, $m) === 1) {
                $opt[strtolower($m[1])] = $m[2];
            }
        }
        $ns = isset($opt['namespace']) ? (int) $opt['namespace'] : null;
        $match = isset($opt['titlematch']) ? self::likeRegex($opt['titlematch']) : null;
        $notMatch = isset($opt['nottitlematch']) ? self::likeRegex($opt['nottitlematch']) : null;
        $category = isset($opt['category']) ? StockTitle::normalize($opt['category']) : null;

        $query = StockPage::query()->orderBy('title')->orderBy('id');
        if (! $membersVisible) {
            $query->whereIn('id', array_keys(StockPublicList::pages()));
        }
        $titles = [];
        foreach ($query->get(['title', 'content']) as $page) {
            $title = (string) $page->title;
            [$pageNs, $name] = self::split($title);
            if ($ns !== null && $pageNs !== $ns) {
                continue;
            }
            if (StockTitle::redirectTarget((string) $page->content) !== null) {
                continue;
            }
            if (($match !== null && preg_match($match, $name) !== 1) || ($notMatch !== null && preg_match($notMatch, $name) === 1)) {
                continue;
            }
            if ($category !== null && ! in_array($category, StockCategories::of((string) $page->content), true)) {
                continue;
            }
            $titles[] = $title;
        }
        if (strtolower($opt['order'] ?? 'ascending') === 'descending') {
            $titles = array_reverse($titles);
        }
        $titles = array_slice($titles, 0, max(1, min(500, (int) ($opt['count'] ?? 500))));

        return $titles === [] ? '' : "\n".implode("\n", array_map(fn (string $t) => '* [[:'.$t.']]', $titles))."\n";
    }

    /** @return array{0: int, 1: string} */
    private static function split(string $title): array
    {
        if (preg_match('/^([^:]+):(.*)$/u', $title, $m) === 1 && ($id = StockTitle::namespaceOf($m[1])) !== null) {
            return [$id, $m[2]];
        }

        return [0, $title];
    }

    /** SQL の LIKE（% と _）を正規表現にする */
    private static function likeRegex(string $like): string
    {
        $parts = preg_split('/([%_])/', $like, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $re = '';
        foreach ($parts as $p) {
            $re .= match ($p) {
                '%' => '.*',
                '_' => '.',
                default => preg_quote(str_replace('_', ' ', $p), '/'),
            };
        }

        return '/^'.$re.'$/u';
    }
}
