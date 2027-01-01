<?php

namespace App\Site\Seats;

use App\Features\Group\GroupMembership;
use App\Features\Priv8Kit\KitAudience;
use App\Features\Priv8Site\SiteValues;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/**
 * 座席表: だれが何に触れられるか。決まりはここだけに書き、画面・カード・通知のどれもここに聞く。
 *
 * - 見る: そのグループの人だけ。SNS に入っていない人の名前が並ぶので、ほかの人には見せない
 * - 名前を足す・直す・外す、だれが「知ってるよ」と言ったかを見る: 幹事（持ち主）だけ
 * - 座る・「知ってるよ」と言う: 見られる人（AI のアカウントを除く）
 */
final class SeatAccess
{
    /** @return Builder<SeatRoom> */
    public static function visible(Member $viewer): Builder
    {
        return SeatRoom::query()->whereIn('group_id', array_column(KitAudience::groupsOf($viewer), 'id'));
    }

    /** ナビとトップに入口を出すか。使い始めていない SNS では、表を見に行かない（どの画面でも聞かれるため） */
    public static function showEntry(Member $member): bool
    {
        return app(SiteValues::class)->get(Seats::VALUE) === true && self::visible($member)->exists();
    }

    public static function canView(Member $viewer, SeatRoom $room): bool
    {
        return KitAudience::inGroup($viewer, (int) $room->group_id);
    }

    public static function isOwner(Member $member, SeatRoom $room): bool
    {
        return (int) $room->owner_id === (int) $member->getKey() && self::canView($member, $room);
    }

    public static function canSit(Member $member, SeatRoom $room): bool
    {
        return ! $member->isAiAccount() && self::canView($member, $room);
    }

    public static function canOpen(Member $member, Group $group): bool
    {
        return ! $member->isAiAccount() && GroupMembership::canManage($group, $member);
    }
}
