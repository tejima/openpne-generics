<?php

namespace App\Features\Priv8Tickets;

use App\Features\Group\GroupRole;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Builder;

/**
 * priv8: だれがチケットに触れられるか。
 *
 * - 管理する（イベントと券種を作る・直す・売れたものを見る）: サイト管理者、作った人、
 *   グループのイベントならそのグループの管理者・副管理者
 * - 作れる: サイト管理者（サイト全体のイベント）、グループの管理者・副管理者（そのグループのイベント）
 * - 見る・買う: SNS のメンバー（ログインを止められた人・AI アカウントは買えない）。
 *   audience = group ならそのグループのメンバーだけ。下書きは管理する人だけに見える
 */
class TicketAccess
{
    /** 自分が管理者・副管理者のグループの id。 */
    public static function managedGroupIds(Member $member): array
    {
        $roles = array_map(fn (GroupRole $r) => $r->value, array_filter(GroupRole::cases(), fn (GroupRole $r) => $r->canManage()));

        return GroupMember::query()->where('member_id', $member->getKey())->whereIn('role', $roles)
            ->pluck('group_id')->map(fn ($id) => (int) $id)->all();
    }

    public static function canCreate(Member $member, ?int $groupId): bool
    {
        if (SiteAdmin::is($member)) {
            return true;
        }

        return $groupId !== null && in_array($groupId, self::managedGroupIds($member), true);
    }

    public static function canManage(Member $member, TicketEvent $event): bool
    {
        if (SiteAdmin::is($member)) {
            return true;
        }
        if ($event->owner_id !== null && (int) $event->owner_id === (int) $member->getKey()) {
            return true;
        }

        return $event->group_id !== null && in_array((int) $event->group_id, self::managedGroupIds($member), true);
    }

    /** SNS のメンバーとして買えるか（イベントによらない条件）。 */
    public static function isBuyer(Member $member): bool
    {
        return ! $member->is_login_rejected && ! $member->isAiAccount();
    }

    public static function isAudience(Member $member, TicketEvent $event): bool
    {
        if ($event->audience !== TicketEvent::AUDIENCE_GROUP) {
            return true;
        }

        return $event->group_id !== null
            && GroupMember::query()->where('group_id', $event->group_id)->where('member_id', $member->getKey())->exists();
    }

    public static function canView(Member $member, TicketEvent $event): bool
    {
        return self::canManage($member, $event) || ($event->status !== TicketEvent::STATUS_DRAFT && self::isAudience($member, $event));
    }

    public static function canBuy(Member $member, TicketEvent $event): bool
    {
        return $event->isSelling() && self::isBuyer($member) && self::isAudience($member, $event);
    }

    /**
     * 一覧に出す、下書きでないイベント。
     *
     * @return Builder<TicketEvent>
     */
    public static function listed(Member $member): Builder
    {
        $groupIds = GroupMember::query()->where('member_id', $member->getKey())->pluck('group_id')->all();

        return TicketEvent::query()
            ->where('status', '!=', TicketEvent::STATUS_DRAFT)
            ->where(fn (Builder $q) => $q->where('audience', TicketEvent::AUDIENCE_MEMBERS)
                ->orWhere(fn (Builder $q) => $q->where('audience', TicketEvent::AUDIENCE_GROUP)->whereIn('group_id', $groupIds === [] ? [0] : $groupIds)));
    }

    /**
     * 入口（ナビ・トップ・マイページ）を出すか。チケットの機能が有効で、見える売り出し中・終わったイベントがあるか、
     * 自分のチケットがあるか、イベントを作れる人（サイトの管理者・グループの管理者）のときだけ出す。
     * priv8 と メンバーのいるサイトの両方に出るので、イベントが無いうちはふつうのメンバーに空の入口を見せない（2026-12-24）
     */
    public static function showEntry(?Member $member): bool
    {
        if ($member === null || ! config('priv8.tickets')) {
            return false;
        }

        // ナビとトップの両方が聞くので、同じリクエストの中では一度だけ調べる。ナビはどのページでも聞くので、
        // 自分のチケット・見えるイベント・管理するグループを一つの問い合わせにまとめる（上流のページの問い合わせの数の検査）
        $key = 'priv8.tickets.entry.'.$member->getKey();
        $memo = request()->attributes;
        if (! $memo->has($key)) {
            $memo->set($key, SiteAdmin::is($member) || self::entryQuery($member)->exists());
        }

        return (bool) $memo->get($key);
    }

    /**
     * 入口を出す理由が一つでもあるか（自分のメンバーの行に、EXISTS をまとめて付ける）。
     * グループの機能が切られていればグループの表は読まない。管理する役は「副管理者以上」（GroupRole の SubAdmin・Admin）
     *
     * @return Builder<Member>
     */
    private static function entryQuery(Member $member): Builder
    {
        $id = $member->getKey();
        $groupsOn = Feature::Group->enabled();

        return Member::query()->whereKey($id)->where(function (Builder $q) use ($id, $groupsOn) {
            $q->whereExists(fn ($t) => $t->from('priv8_tickets')->where('priv8_tickets.member_id', $id))
                ->orWhereExists(fn ($e) => $e->from('priv8_ticket_events')
                    ->where('priv8_ticket_events.status', '!=', TicketEvent::STATUS_DRAFT)
                    ->where(fn ($a) => $a->where('priv8_ticket_events.audience', TicketEvent::AUDIENCE_MEMBERS)
                        ->when($groupsOn, fn ($a) => $a->orWhere(fn ($g) => $g->where('priv8_ticket_events.audience', TicketEvent::AUDIENCE_GROUP)
                            ->whereIn('priv8_ticket_events.group_id', fn ($m) => $m->from('group_members')->select('group_id')->where('member_id', $id))))))
                ->when($groupsOn, fn ($q) => $q->orWhereExists(fn ($m) => $m->from('group_members')
                    ->where('group_members.member_id', $id)->where('group_members.role', '>=', GroupRole::SubAdmin->value)));
        });
    }
}
