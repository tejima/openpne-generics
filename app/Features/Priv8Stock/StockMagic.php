<?php

namespace App\Features\Priv8Stock;

/**
 * priv8: ページの名前を返すマジックワード（{{PAGENAME}} など）。Parsoid の Mock の設定には無いので、
 * 本文とテンプレートの中身を Parsoid に渡す前に、表示するページの題で置き換える（テンプレートの中でも、表示するページの題）。
 */
final class StockMagic
{
    public static function expand(string $wikitext, string $title): string
    {
        // Mock が知らない動作の切り替え（__HIDDENCAT__ など）は字のまま出てしまうので消す（目次の __TOC__ などは残す）
        $wikitext = (string) preg_replace('/__(HIDDENCAT|NOINDEX|INDEX|NOEDITSECTION|NEWSECTIONLINK|NONEWSECTIONLINK|NOGALLERY|NOTITLECONVERT|NOTC|NOCONTENTCONVERT|NOCC|STATICREDIRECT|DISAMBIG|EXPECTUNUSEDCATEGORY|NOEXTERNALLANGLINKS)__/', '', $wikitext);
        if (! str_contains($wikitext, '{{')) {
            return $wikitext;
        }
        $full = StockTitle::normalize($title);
        $namespace = '';
        $name = $full;
        if (preg_match('/^([^:]+):(.*)$/u', $full, $m) === 1 && StockTitle::namespaceOf($m[1]) !== null) {
            [$namespace, $name] = [$m[1], $m[2]];
        }
        $parts = explode('/', $name);
        $values = [
            'FULLPAGENAME' => $full,
            'PAGENAME' => $name,
            'BASEPAGENAME' => count($parts) > 1 ? implode('/', array_slice($parts, 0, -1)) : $name,
            'ROOTPAGENAME' => $parts[0],
            'SUBPAGENAME' => end($parts),
            'NAMESPACE' => $namespace,
            'SITENAME' => config('app.name').' Stock',
        ];

        return (string) preg_replace_callback('/\{\{\s*(FULLPAGENAME|PAGENAME|BASEPAGENAME|ROOTPAGENAME|SUBPAGENAME|NAMESPACE|SITENAME)(E?)\s*\}\}/', function (array $m) use ($values) {
            $v = $values[$m[1]];

            return $m[2] === 'E' ? str_replace(' ', '_', rawurlencode($v)) : htmlspecialchars($v, ENT_NOQUOTES);
        }, $wikitext);
    }
}
