<?php

namespace App\Features\Priv8Maps;

use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * priv8: だれがどのマップに触れられるか。
 *
 * - 見る: 作った人と、閲覧の範囲（members: ログインしたメンバー全員、group: そのグループのメンバー）の人
 * - 管理（設定・レイヤー・マップごと消す）: 作った人と、サイトの管理者
 * - オブジェクトを置く・直す: 管理できる人と、編集の範囲（viewers: 見られる人全員、group: 編集のグループの
 *   メンバー）の人。加えて、オブジェクトの管理担当グループのメンバーは、そのオブジェクトを直せる
 */
class MapAccess
{
    /** @return list<int> */
    public static function groupIdsOf(Member $member): array
    {
        return DB::table('group_members')
            ->where('member_id', $member->getKey())
            ->pluck('group_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return Builder<Map> */
    public static function visible(Member $member): Builder
    {
        $groupIds = self::groupIdsOf($member);

        return Map::query()->where(function (Builder $q) use ($member, $groupIds) {
            $q->where('owner_id', $member->getKey())
                ->orWhere('scope', Map::SCOPE_MEMBERS)
                ->orWhere(fn (Builder $q) => $q->where('scope', Map::SCOPE_GROUP)->whereIn('group_id', $groupIds === [] ? [0] : $groupIds));
        });
    }

    public static function isOwner(Member $member, Map $map): bool
    {
        return $map->owner_id !== null && (int) $map->owner_id === (int) $member->getKey();
    }

    public static function inGroup(Member $member, ?int $groupId): bool
    {
        return $groupId !== null && $groupId > 0
            && DB::table('group_members')->where('member_id', $member->getKey())->where('group_id', $groupId)->exists();
    }

    public static function canView(Member $member, Map $map): bool
    {
        return self::isOwner($member, $map) || match ($map->scope) {
            Map::SCOPE_MEMBERS => true,
            Map::SCOPE_GROUP => self::inGroup($member, $map->group_id),
            default => false,
        };
    }

    public static function canManage(Member $member, Map $map): bool
    {
        return self::isOwner($member, $map) || ($member->isAdministrator() && self::canView($member, $map));
    }

    /** オブジェクトを新しく置けるか（マップ単位の編集の権限）。 */
    public static function canEdit(Member $member, Map $map): bool
    {
        if (! self::canView($member, $map)) {
            return false;
        }
        if (self::canManage($member, $map)) {
            return true;
        }

        return match ($map->edit_scope) {
            Map::EDIT_VIEWERS => true,
            Map::EDIT_GROUP => self::inGroup($member, $map->edit_group_id),
            default => false,
        };
    }

    /**
     * そのオブジェクトを直せるか。マップの編集の権限か、オブジェクトの管理担当グループのメンバー。
     *
     * @param  list<int>|null  $groupIds  先に引いた自分のグループ（一覧で何度も問い合わせないため）
     */
    public static function canEditFeature(Member $member, Map $map, MapFeature $feature, ?bool $mapEdit = null, ?array $groupIds = null): bool
    {
        if ($mapEdit ?? self::canEdit($member, $map)) {
            return true;
        }
        if ($feature->group_id === null || ! self::canView($member, $map)) {
            return false;
        }

        return $groupIds !== null
            ? in_array((int) $feature->group_id, $groupIds, true)
            : self::inGroup($member, (int) $feature->group_id);
    }
}
