<?php

namespace App\Features\Priv8Stock;

use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/**
 * priv8: Stock はだれが読めて書けるか（2026-12-12: 公開範囲は「全体公開」「SNS の参加者だけ」の2つ）。
 *
 * - public:  だれでも読める（ログインしていない人も）
 * - members: ログインしたメンバーだけが読める
 *
 * 書けるのはログインしたメンバー全員（MediaWiki と同じく、読める人はだれでも直せる。ただし外の人は書けない）。
 */
class StockAccess
{
    public static function canRead(?Member $viewer, StockPage $page): bool
    {
        return $viewer !== null || $page->scope === StockPage::SCOPE_PUBLIC;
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

        return $viewer === null ? $query->where('scope', StockPage::SCOPE_PUBLIC) : $query;
    }
}
