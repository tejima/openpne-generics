<?php

namespace App\Features\Priv8Stock;

use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/**
 * priv8: Stock はだれが読めて書けるか（2026-12-27: 原則は非公開で、公開したページだけが外に出る）。
 *
 * - 「公開ページの一覧」（StockPublicList）に載っているページ: だれでも読める（ログインしていない人も）
 * - ほかのページ: ログインしたメンバーだけが読める
 *
 * 書けるのはログインしたメンバー全員（MediaWiki と同じく、読める人はだれでも直せる。ただし外の人は書けない）。
 */
class StockAccess
{
    public static function canRead(?Member $viewer, StockPage $page): bool
    {
        return $viewer !== null || StockPublicList::isPublic($page);
    }

    public static function canEdit(?Member $viewer): bool
    {
        return $viewer !== null;
    }

    /**
     * 読めるページ。
     *
     * @return Builder<StockPage>
     */
    public static function readable(?Member $viewer): Builder
    {
        $query = StockPage::query();

        return $viewer === null ? $query->whereIn('id', array_keys(StockPublicList::pages())) : $query;
    }
}
