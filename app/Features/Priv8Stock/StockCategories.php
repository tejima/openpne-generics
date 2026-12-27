<?php

namespace App\Features\Priv8Stock;

use App\Support\Database\SearchCollation;
use Illuminate\Support\Collection;

/**
 * priv8: カテゴリ。本文の [[カテゴリ:名前]]（[[Category:名前]]）を読む。テンプレートが足すカテゴリは数えない
 * （カテゴリのページの一覧は、本文に直に書かれたものだけ）。
 */
final class StockCategories
{
    /**
     * 本文に書かれたカテゴリの題（カテゴリ:名前）。
     *
     * @return list<string>
     */
    public static function of(string $content): array
    {
        if (preg_match_all('/\[\[\s*(?:Category|カテゴリ)\s*:\s*([^\]|]+)(?:\|[^\]]*)?\]\]/iu', $content, $m) === 0) {
            return [];
        }

        return array_values(array_unique(array_map(fn (string $n) => StockTitle::normalize('カテゴリ:'.$n), $m[1])));
    }

    /** 隠しカテゴリ（カテゴリのページに __HIDDENCAT__ がある） */
    public static function isHidden(?string $categoryContent): bool
    {
        return $categoryContent !== null && str_contains($categoryContent, '__HIDDENCAT__');
    }

    /**
     * カテゴリに入っているページ（題の順）。
     *
     * @return Collection<int, StockPage>
     */
    public static function members(string $category, ?bool $membersVisible = true): Collection
    {
        $name = (string) preg_replace('/^[^:]+:/u', '', $category);
        $query = StockPage::query()
            ->where(fn ($w) => SearchCollation::orWhereContains(SearchCollation::whereContains($w, 'content', 'Category:'), 'content', 'カテゴリ:'))
            ->orderBy('title')->orderBy('id');
        if (! $membersVisible) {
            $query->whereIn('id', array_keys(StockPublicList::pages()));
        }

        return $query->get(['id', 'title', 'content'])
            ->filter(fn (StockPage $p) => in_array($category, self::of((string) $p->content), true) || in_array(StockTitle::normalize('カテゴリ:'.$name), self::of((string) $p->content), true))
            ->values();
    }
}
