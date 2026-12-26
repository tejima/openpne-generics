<?php

namespace App\Features\Priv8GroupAdmins;

use App\Features\Group\Actions\DropMember;
use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\GroupMembership;
use App\Features\Group\GroupRole;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 固定のグループ（全員が自動で入るグループ、Fixed）は、メンバーの出入りができない（2026-12-19）。
 * SNS の管理者（App\Features\Priv8SiteAdminMembers\SiteAdmin）は、グループの管理者でなくてもふつうのメンバーを外せる。
 */
class Priv8DropMember extends DropMember
{
    public function __invoke(Member $actor, Group $group, Member $target): void
    {
        abort_if(Fixed::is($group), 403, 'このグループからはメンバーを外せません。');

        if (GroupMembership::canManage($group, $actor) || ! SiteAdmin::is($actor)) {
            parent::__invoke($actor, $group, $target);

            return;
        }

        // SNS の管理者として外す。上流と同じく、外せるのはふつうのメンバーだけ（管理者・副管理者は外せない）
        DB::transaction(function () use ($group, $target): void {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();
            $role = GroupMembership::roleOf($locked, $target);
            if ($role === null) {
                throw new GroupActionException(GroupActionFailure::NotMember);
            }
            if ($role !== GroupRole::Member) {
                throw new GroupActionException(GroupActionFailure::TargetNotPlainMember);
            }
            GroupMember::query()->where('group_id', $locked->getKey())->where('member_id', $target->getKey())->delete();
            if ((int) $locked->pending_admin_member_id === (int) $target->getKey()) {
                $locked->pending_admin_member_id = null;
                $locked->save();
            }
        });

        ViewerRelations::flush();
    }
}
