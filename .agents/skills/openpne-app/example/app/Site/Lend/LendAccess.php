<?php

namespace App\Site\Lend;

use App\Features\Priv8Kit\KitAudience;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/**
 * かしかり: だれが何に触れられるか。決まりはここだけに書き、画面・カード・通知のどれもここに聞く。
 *
 * - 見る: 見せる相手（KitAudience）に入っている人
 * - 直す・消す・だれに貸すかを決める: 持ち主だけ
 * - 借りたいと言う: 見られる人（持ち主と、AI のアカウントを除く）。貸し出し中は言えない
 */
final class LendAccess
{
    /** @return Builder<LendItem> */
    public static function visible(Member $viewer): Builder
    {
        return KitAudience::visible(LendItem::query(), $viewer);
    }

    public static function canView(Member $viewer, LendItem $item): bool
    {
        return KitAudience::canView($viewer, $item->owner, $item->audience, $item->group_id === null ? null : (int) $item->group_id);
    }

    public static function isOwner(Member $member, LendItem $item): bool
    {
        return (int) $item->owner_id === (int) $member->getKey();
    }

    public static function canAsk(Member $member, LendItem $item): bool
    {
        return ! $item->isLent() && ! self::isOwner($member, $item) && ! $member->isAiAccount() && self::canView($member, $item);
    }
}
