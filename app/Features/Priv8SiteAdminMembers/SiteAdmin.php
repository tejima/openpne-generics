<?php

namespace App\Features\Priv8SiteAdminMembers;

use App\Models\Member;

/**
 * priv8: SNS の管理者（管理画面に入れる人。Member::canAccessPanel と同じ条件）は、どのグループにもメンバーを入れたり
 * 外したりできる（2026-12-19）。グループの管理者になるわけではなく、ほかの管理（編集・一斉通知など）はできない。
 */
class SiteAdmin
{
    public static function is(?Member $member): bool
    {
        return $member !== null && $member->isAdministrator() && ! $member->is_login_rejected && ! $member->isAiAccount();
    }
}
