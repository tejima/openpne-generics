<?php

namespace App\Features\Priv8Kit;

use App\Features\Block\BlockLookup;
use App\Models\Group;
use App\Models\Member;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * priv8 SNS ツールキット: アプリの物を「だれに見せるか」を、SNS のつながり（フレンド・グループ・ブロック）で決める
 * （2026-12-27、openpne-app）。どのアプリでも同じ決まりにするためのもので、アプリの側では書き直さない。
 *
 * - members: メンバー全員 / friends: 持ち主のフレンド / group: そのグループのメンバー / private: 持ち主だけ
 * - 持ち主はいつでも見られる。持ち主にブロックされている人には、どの範囲でも見えない
 * - フレンドを切った・グループを抜けた人には、その時から見えない（写しを持たず、毎回つながりに聞く）
 */
final class KitAudience
{
    public const MEMBERS = 'members';

    public const FRIENDS = 'friends';

    public const GROUP = 'group';

    public const PRIVATE = 'private';

    public const ALL = [self::MEMBERS, self::FRIENDS, self::GROUP, self::PRIVATE];

    /**
     * 見る人に見える行だけにする。表には owner_id・audience・group_id の列を置く（ほかの名前なら渡す）
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function visible(Builder $query, Member $viewer, string $owner = 'owner_id', string $audience = 'audience', string $group = 'group_id'): Builder
    {
        [$owner, $audience, $group] = array_map($query->qualifyColumn(...), [$owner, $audience, $group]);
        $id = $viewer->getKey();

        return $query->where(fn (Builder $q) => $q
            ->where($owner, $id)
            ->orWhere(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q
                    ->where($audience, self::MEMBERS)
                    ->orWhere(fn (Builder $q) => $q->where($audience, self::FRIENDS)
                        ->whereIn($owner, self::friendIds($viewer)))
                    ->orWhere(fn (Builder $q) => $q->where($audience, self::GROUP)
                        ->whereIn($group, DB::table('group_members')->where('member_id', $id)->select('group_id'))))
                ->where(fn (Builder $q) => BlockLookup::excludeOwnersBlockingViewer($q->getQuery(), $viewer, $owner))));
    }

    /** 1 つの物が見えるか。{@see visible()} と同じ答えになる。持ち主が退会していれば null を渡す */
    public static function canView(Member $viewer, ?Member $owner, string $audience, ?int $groupId): bool
    {
        if ($owner !== null && $owner->is($viewer)) {
            return true;
        }
        if ($owner !== null && BlockLookup::ownerBlocksViewer($owner, $viewer)) {
            return false;
        }

        return match ($audience) {
            self::MEMBERS => true,
            self::FRIENDS => $owner !== null && Visibility::Friends->opensTo($viewer, $owner),
            self::GROUP => $groupId !== null && self::inGroup($viewer, $groupId),
            default => false,
        };
    }

    /** フレンドの id（whereIn に渡す） */
    public static function friendIds(Member $member): QueryBuilder
    {
        return DB::table('friendships')->where('member_id', $member->getKey())->select('friend_id');
    }

    /** グループのメンバーの id（whereIn に渡す） */
    public static function memberIds(int $groupId): QueryBuilder
    {
        return DB::table('group_members')->where('group_id', $groupId)->select('member_id');
    }

    public static function inGroup(Member $member, int $groupId): bool
    {
        return DB::table('group_members')->where('member_id', $member->getKey())->where('group_id', $groupId)->exists();
    }

    /**
     * 見せる相手に選べる、自分の入っているグループ
     *
     * @return list<array{id: int, name: string}>
     */
    public static function groupsOf(Member $member): array
    {
        return Group::query()->whereIn('id', DB::table('group_members')->where('member_id', $member->getKey())->select('group_id'))
            ->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(fn (Group $g): array => ['id' => (int) $g->id, 'name' => (string) $g->name])->values()->all();
    }
}
