<?php

namespace App\Features\Priv8SiteAdminMembers;

use App\Features\Group\GroupMemberManageController;
use App\Features\Priv8SiteAdminMembers\Actions\ForceJoinGroup;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\SameOriginReferer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Response as InertiaResponse;

/**
 * priv8: SNS の管理者（SiteAdmin）は、メンバー管理の画面でメンバーを入れられる（入る決まり・承認を通さない）。
 * 外すのは上流の「外す」をそのまま使う（Priv8DropMember が SNS の管理者を通す）。
 */
class Priv8GroupMemberManageController extends GroupMemberManageController
{
    public function manage(Request $request, int $group): View|InertiaResponse
    {
        $response = parent::manage($request, $group);
        if ($response instanceof InertiaResponse && SiteAdmin::is($request->user())) {
            $inside = GroupMember::query()->where('group_id', $group)->pluck('member_id');
            $response->with('priv8Addable', Member::query()
                ->whereNotIn('id', $inside)
                ->where('is_login_rejected', false)
                ->orderBy('name')->orderBy('id')
                ->get(['id', 'name'])
                ->map(fn (Member $m) => ['id' => (int) $m->id, 'name' => $m->name])
                ->all());
        }

        return $response;
    }

    public function add(Request $request, int $group): RedirectResponse
    {
        abort_unless(SiteAdmin::is($request->user()), 404);
        $found = Group::findOrFail($group);
        $target = Member::query()->whereKey($request->integer('member_id'))->where('is_login_rejected', false)->first();
        if ($target === null) {
            return redirect(SameOriginReferer::or($request, "/groups/{$found->getKey()}/members/manage"))->with('error', 'メンバーが見つかりません。');
        }

        app(ForceJoinGroup::class)($found, $target);

        return redirect("/groups/{$found->getKey()}/members/manage")->with('status', "{$target->name} さんをメンバーに入れました。");
    }
}
