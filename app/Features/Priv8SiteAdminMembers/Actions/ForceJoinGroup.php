<?php

namespace App\Features\Priv8SiteAdminMembers\Actions;

use App\Features\Group\GroupRole;
use App\Features\GroupTalk\TalkReadCursor;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\DB;

/**
 * priv8: SNS 管理者が、メンバーをグループに入れる（参加の手順・承認を通さない）。参加の申し込みがあれば済んだことにする。
 */
class ForceJoinGroup
{
    public function __invoke(Group $group, Member $target): void
    {
        DB::transaction(function () use ($group, $target): void {
            Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();
            GroupMember::query()->firstOrCreate(
                ['group_id' => $group->getKey(), 'member_id' => $target->getKey()],
                ['role' => GroupRole::Member, ...TalkReadCursor::snapshot((int) $group->getKey())],
            );
            DB::table('group_join_requests')->where('group_id', $group->getKey())->where('member_id', $target->getKey())->delete();
        });
        ViewerRelations::flush();
    }
}
