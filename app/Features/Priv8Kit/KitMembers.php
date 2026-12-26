<?php

namespace App\Features\Priv8Kit;

use App\Features\Block\BlockLookup;
use App\Models\Group;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8 SNS ツールキット: @ の候補（2026-12-19）。ジェネリックアプリ（Flow・Stock・Map・Form）が同じ決まりで使う。
 *
 * - 範囲は SNS 全体か、1つのグループのメンバー
 * - 自分も出す。ログインを止めたメンバーと、どちら向きでもブロックのある相手は出さない
 * - 自分を先頭に、あとは名前の順（同じ名前は id の順）。多くて LIMIT 人
 */
class KitMembers
{
    public const LIMIT = 8;

    /** @return Collection<int, Member> */
    public function __invoke(Member $viewer, string $q, ?Group $group = null): Collection
    {
        $query = Member::query()
            ->with('avatar.file')
            ->where('members.is_login_rejected', false)
            ->when($group !== null, fn ($w) => $w->whereIn('members.id', DB::table('group_members')->where('group_id', $group->getKey())->select('member_id')))
            ->tap(fn ($w) => SearchCollation::whereContains($w, 'members.name', Str::trim($q)))
            // 自分を先頭に（何も打たないときも候補に入るように）。あとは名前の順
            ->orderByRaw('case when members.id = ? then 0 else 1 end', [$viewer->getKey()])
            ->tap(fn ($w) => SearchCollation::orderBy($w, 'members.name'))
            ->orderBy('members.id');
        BlockLookup::excludeBlockedBetween($query, $viewer, 'members.id');

        return $query->limit(self::LIMIT)->get();
    }
}
