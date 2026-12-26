<?php

declare(strict_types=1);

namespace App\Features\Priv8SnsMcp\Tools;

use App\Features\Group\GroupMembership;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Models\Group;
use App\Models\Member;

/** priv8-mcp: グループの見せ方（join-group・leave-group の返事）。一覧に出さないグループ（unlisted）は、入っている人にだけ見える。 */
final class GroupSummary
{
    public static function visible(Member $viewer, Group $group): bool
    {
        return ! (GroupFlags::of((int) $group->id)['unlisted'] ?? false) || GroupMembership::isMember($group, $viewer);
    }

    /** @return array<string, mixed> */
    public static function of(Member $viewer, Group $group): array
    {
        $role = GroupMembership::roleOf($group, $viewer);

        return [
            'groupId' => (int) $group->id,
            'name' => (string) $group->name,
            'description' => (string) ($group->description ?? ''),
            'joinPolicy' => strtolower($group->register_policy->name),
            'memberCount' => (int) ($group->members_count ?? $group->members()->count()),
            'joined' => $role !== null,
            'myRole' => $role === null ? null : strtolower($role->name),
            'requested' => $role === null && GroupMembership::isPending($group, $viewer),
            'url' => url('/g'.$group->id),
        ];
    }
}
