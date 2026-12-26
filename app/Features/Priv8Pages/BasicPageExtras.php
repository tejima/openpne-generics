<?php

namespace App\Features\Priv8Pages;

use App\Features\Friend\Queries\ListFriends;
use App\Features\Group\GroupRole;
use App\Features\Group\Queries\ListMemberGroups;
use App\Features\Group\Queries\PendingJoinRequestCounts;
use App\Features\GroupTalk\TalkNotifyLevel;
use App\Features\Priv8Flow\UnreadChannels;
use App\Features\Priv8Forms\FormLinkCard;
use App\Features\Priv8Maps\MapPlaces;
use App\Features\Priv8Stock\StockGroupPages;
use App\Features\Priv8Tickets\Ticket;
use App\Features\Priv8Tickets\TicketAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\Feature;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * priv8: 基本3ページ（マイページ /home・メンバー /member/{id}・グループ /groups/{id}）を「立体化」の
 * 画面（pages/priv8/basic-page.tsx）で出すために、上流の画面のデータに足すもの（priv8-basic-pages-3d）。
 *
 * 上流のコントローラーには手を入れず、この3つのルートでだけ `priv8Page` を共有する。画面は上流の
 * ページ（member/show・group/show）の頭で、`priv8Page` があれば priv8 の画面に切り替える。
 * ログインしていない人（Web 公開のプロフィール）には足さないので、上流の画面のままになる。
 */
class BasicPageExtras
{
    public const ROUTES = ['priv8.home', 'member.profile.show', 'group.show', 'priv8.member.short', 'priv8.group.short'];

    public function handle(Request $request, Closure $next): Response
    {
        $viewer = $request->user();
        $name = $request->route()?->getName();
        if (config('priv8.basic_pages') && $viewer instanceof Member && in_array($name, self::ROUTES, true)) {
            Inertia::share('priv8Page', fn () => in_array($name, ['group.show', 'priv8.group.short'], true)
                ? $this->group($viewer, (int) $request->route('group'))
                : $this->member($viewer, $name === 'priv8.home' ? $viewer : Member::query()->find($request->route('member'))));
        }

        return $next($request);
    }

    /** @return array<string, mixed>|null */
    private function member(Member $viewer, mixed $owner): ?array
    {
        if (! $owner instanceof Member) {
            return null;
        }
        $self = $viewer->is($owner);
        $friendsOn = Feature::Friend->enabled();
        $groupsOn = Feature::Group->enabled();
        $ownerFriendIds = $friendsOn ? $owner->friendships()->pluck('members.id')->map(fn ($id) => (int) $id)->all() : [];
        $viewerFriendIds = $friendsOn && ! $self ? $viewer->friendships()->pluck('members.id')->map(fn ($id) => (int) $id)->all() : [];
        $ownerGroupIds = $groupsOn ? GroupMember::query()->where('member_id', $owner->getKey())->pluck('group_id')->map(fn ($id) => (int) $id)->all() : [];
        $viewerGroupIds = $groupsOn && ! $self ? GroupMember::query()->where('member_id', $viewer->getKey())->pluck('group_id')->map(fn ($id) => (int) $id)->all() : [];

        return [
            'kind' => 'member',
            'isSelf' => $self,
            'friendCount' => $friendsOn ? (new ListFriends)->count($viewer, $owner) : 0,
            'groupCount' => $groupsOn ? (new ListMemberGroups)($owner, 1)->total() : 0,
            // 自分のフレンドでもある人（顔の丸に輪を付ける）と、同じグループ
            'mutualFriendIds' => array_values(array_intersect($ownerFriendIds, $viewerFriendIds)),
            'sharedGroupIds' => array_values(array_intersect($ownerGroupIds, $viewerGroupIds)),
            // 最新情報はバッジで: マイページのグループのタイルにフローの未読
            'groupUnread' => $self ? $this->groupUnread($viewer) : (object) [],
            // マップの上の場所（map-sns-where-card）
            'mapPlaces' => MapPlaces::for($viewer, 'member', (int) $owner->getKey()),
            // チケット（/tickets）の入口。自分のページだけ、有効なチケットの枚数（priv8-tickets）
            'ticketCount' => $self && TicketAccess::showEntry($viewer)
                ? Ticket::query()->where('member_id', $viewer->getKey())->where('status', Ticket::STATUS_VALID)->count()
                : null,
            // 作った物（kit-fusion-pages）。設定がオフなら null
            'things' => PageThings::byMember($viewer, $owner),
        ];
    }

    /** @return array<string, mixed>|null */
    private function group(Member $viewer, int $groupId): ?array
    {
        $group = Group::query()->find($groupId);
        if ($group === null) {
            return null;
        }
        $mine = GroupMember::query()->where('group_id', $groupId)->where('member_id', $viewer->getKey())->first();
        $staff = GroupMember::query()->where('group_id', $groupId)
            ->whereIn('role', [GroupRole::Admin, GroupRole::SubAdmin])->get(['member_id', 'role']);
        $memberIds = GroupMember::query()->where('group_id', $groupId)->pluck('member_id')->map(fn ($id) => (int) $id)->all();
        $viewerFriendIds = Feature::Friend->enabled() ? $viewer->friendships()->pluck('members.id')->map(fn ($id) => (int) $id)->all() : [];

        return [
            'kind' => 'group',
            'adminIds' => $staff->filter(fn ($m) => $m->role === GroupRole::Admin)->pluck('member_id')->map(fn ($id) => (int) $id)->values()->all(),
            'subAdminIds' => $staff->filter(fn ($m) => $m->role === GroupRole::SubAdmin)->pluck('member_id')->map(fn ($id) => (int) $id)->values()->all(),
            'friendIdsInGroup' => array_values(array_intersect($memberIds, $viewerFriendIds)),
            'talkMuted' => (bool) TalkNotifyLevel::tryFrom((string) $mine?->getRawOriginal('talk_notify_level'))?->isQuiet(),
            // 参加の承認待ち（管理者にだけ数がある）
            'pendingCount' => (int) (app(PendingJoinRequestCounts::class)($viewer)->firstWhere('id', $groupId)?->applicants_count ?? 0),
            // マップの上の場所（map-sns-where-card）
            'mapPlaces' => MapPlaces::for($viewer, 'group', $groupId),
            // このグループのアンケート（form-sns-card、受付中を上に）
            'forms' => FormLinkCard::forGroup($viewer, $groupId),
            // グループと同じ名前の Stock のページ（priv8-stock-group-pages）。無ければ編集を開く
            'stockPage' => StockGroupPages::linkFor($group),
            // グループの物（kit-fusion-pages）。設定がオフなら null
            'things' => PageThings::ofGroup($viewer, $group),
        ];
    }

    /** @return array<int, int> グループの id → フローの未読（未読のあるものだけ） */
    private function groupUnread(Member $viewer): array|object
    {
        if (! Feature::GroupTalk->enabled()) {
            return (object) [];
        }

        return UnreadChannels::counts($viewer);
    }
}
