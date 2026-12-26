<?php

namespace App\Features\Priv8GroupAdmins;

use App\Features\Group\Actions\QuitGroup;
use App\Models\Group;
use App\Models\Member;

/** priv8: 固定のグループ（全員が自動で入るグループ、Fixed）は、メンバーの出入りができない（2026-12-19） */
class Priv8QuitGroup extends QuitGroup
{
    public function __invoke(Member $member, Group $group): void
    {
        abort_if(Fixed::is($group), 403, 'このグループからは抜けられません。');

        parent::__invoke($member, $group);
    }
}
