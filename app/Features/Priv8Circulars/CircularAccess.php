<?php

namespace App\Features\Priv8Circulars;

use App\Features\Group\GroupMembership;
use App\Features\Priv8Kit\KitAudience;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/**
 * priv8: 回覧板で、だれが何をできるか。決まりはここだけに書き、画面・カード・通知のどれもここに聞く。
 *
 * - 読む: メンバー全員の回覧はだれでも、グループの回覧はそのグループに入っている人だけ
 * - 回す: 全員にはサイトの管理者だけ、グループにはその管理者・副管理者（とサイトの管理者）。グループには自分も入っていること
 * - 「まだの人」を見る・もう一度知らせる・消す: 回した人と、いま同じ所に回せる人（役員が代わっても続けられるように）
 */
final class CircularAccess
{
    public static function enabled(): bool
    {
        return (bool) config('priv8.circulars');
    }

    /** @return Builder<Circular> */
    public static function visible(Member $viewer): Builder
    {
        return Circular::query()->where(fn (Builder $q) => $q->whereNull('group_id')
            ->orWhereIn('group_id', array_column(KitAudience::groupsOf($viewer), 'id')));
    }

    public static function canView(Member $viewer, Circular $circular): bool
    {
        return $circular->group_id === null || KitAudience::inGroup($viewer, (int) $circular->group_id);
    }

    public static function canSend(Member $member, ?Group $group): bool
    {
        if ($member->isAiAccount()) {
            return false;
        }

        return $group === null
            ? SiteAdmin::is($member)
            : GroupMembership::isMember($group, $member) && (SiteAdmin::is($member) || GroupMembership::canManage($group, $member));
    }

    public static function canManage(Member $member, Circular $circular): bool
    {
        return self::canView($member, $circular)
            && ((int) $circular->owner_id === (int) $member->getKey() || self::canSend($member, $circular->group));
    }

    /** @return list<array{id: int, name: string}> 回せるグループ */
    public static function groupsToSend(Member $member): array
    {
        $mine = KitAudience::groupsOf($member);
        $groups = Group::query()->findMany(array_column($mine, 'id'))->keyBy('id');

        return array_values(array_filter($mine, fn (array $g): bool => $groups->has($g['id']) && self::canSend($member, $groups[$g['id']])));
    }
}
