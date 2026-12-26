<?php

namespace App\Features\GroupTalk;

use App\Features\Group\GroupMembership;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\Member;

/**
 * Posting follows membership. priv8: a group whose `topic_post_authority` is admins-only takes chat
 * posts from its admins only too, so a notice group such as「SNS全員」is read-only for the rest
 * (2026-12-17; upstream deliberately left the chat open). Talk history applies no per-row filter —
 * neither the author's membership nor a block (docs/internals/group-talk.md, "History carries no
 * per-row filter").
 */
class GroupTalkAccess
{
    public static function canView(Group $group, Member $member): bool
    {
        if ($group->topic_read_access === TopicReadAccess::MembersOnly) {
            return GroupMembership::isMember($group, $member);
        }

        return true;
    }

    public static function canPost(Group $group, Member $member): bool
    {
        if ($group->topic_post_authority === TopicPostAuthority::AdminsOnly) {
            return GroupMembership::isAdmin($group, $member);
        }

        return GroupMembership::isMember($group, $member);
    }
}
