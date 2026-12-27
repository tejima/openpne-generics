<?php

namespace App\Features\Priv8Stock;

use App\Models\Member;
use App\Support\Database\SearchCollation;

/**
 * priv8: Stock の画像は、だれが見られるか（stock-public-tape、2026-12-27: Stock は原則非公開で、公開の印を付けたページだけが外に出る）。
 *
 * メンバーは全部見られる。ログインしていない人は、外部に公開しているページ（その画像の説明のページか、本文で使っているページ）の画像だけ。
 */
final class StockPublicFiles
{
    public static function canRead(?Member $viewer, string $name): bool
    {
        return $viewer !== null || self::isPublic($name);
    }

    /** 外部に公開しているページが、この画像を使っているか */
    public static function isPublic(string $name): bool
    {
        $public = StockAccess::readable(null);
        if ((clone $public)->where('title', StockTitle::NAMESPACE_NAMES[6].':'.$name)->exists()) {
            return true;
        }

        // 本文では空白を _ と書いてもよい。先に粗く絞り、名前がそのまま書いてあるものだけを数える（a.png を data.png と取り違えない）
        $candidates = $public
            ->where(fn ($w) => SearchCollation::orWhereContains(SearchCollation::whereContains($w, 'content', $name), 'content', str_replace(' ', '_', $name)))
            ->pluck('content');
        $pattern = '/(?:^|[:=|\[\n])[ \t]*'.str_replace(' ', '[ _]+', preg_quote($name, '/')).'[ \t]*(?:[|\]}\n]|$)/iu';

        return $candidates->contains(fn (string $content): bool => preg_match($pattern, str_replace("\r", '', $content)) === 1);
    }
}
