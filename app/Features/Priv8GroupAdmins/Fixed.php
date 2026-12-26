<?php

namespace App\Features\Priv8GroupAdmins;

use App\Models\Group;

/**
 * priv8: 「固定」のグループ。全員が自動で入るグループ（is_default）は、抜けることも外すこともできない
 * （2026-12-19: 権限はグループとグループの管理者で表す。特別扱いの設定は置かない）。
 */
class Fixed
{
    public static function is(Group $group): bool
    {
        return (bool) $group->is_default;
    }

    /** SNS 全員のグループ（固定のグループのうち一番古いもの）。トップのお知らせに使う */
    public static function everyone(): ?Group
    {
        return Group::query()->where('is_default', true)->orderBy('id')->first();
    }
}
