<?php

namespace App\Features\Priv8GroupIcon;

use App\Features\Group\Actions\CreateGroup;
use App\Features\Group\Actions\UpdateGroup;
use App\Features\Group\GroupController;
use App\Features\Group\Queries\ShowGroup;
use App\Features\GroupCalendar\Queries\CalendarItems;
use App\Features\GroupEvent\Queries\RecentGroupEvents;
use App\Features\GroupTalk\Queries\LatestGroupMessage;
use App\Features\GroupTalk\Queries\TalkUnreadSnapshot;
use App\Features\GroupTodo\Queries\ReadTodos;
use App\Features\GroupTopic\Queries\RecentGroupTopics;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Features\Priv8SiteEvents\SiteEvents;
use App\Http\Requests\Group\GroupRequest;
use App\Models\Group;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Response as InertiaResponse;

/**
 * priv8: グループの編集画面に、アイコンの絵文字（priv8_icon）を足す。イベント用のグループ以外の画面からイベントを消す（SiteEvents）。上流の GroupController を
 * Priv8ServiceProvider で差し替える（上流のファイルは変えない）。
 */
class Priv8GroupController extends GroupController
{
    /**
     * イベントはイベント用のグループのものだけ（App\Features\Priv8SiteEvents）。ほかのグループの画面には
     * イベントの欄・入口を出さない。
     */
    public function show(Request $request, int $group, ShowGroup $query, RecentGroupTopics $recentTopics, RecentGroupEvents $recentEvents, LatestGroupMessage $latestMessage, TalkUnreadSnapshot $talkUnread, ConsumeNotificationRows $feedRows, CalendarItems $calendar, ReadTodos $todos): View|InertiaResponse
    {
        $response = parent::show($request, $group, $query, $recentTopics, $recentEvents, $latestMessage, $talkUnread, $feedRows, $calendar, $todos);
        if ($response instanceof InertiaResponse && ! SiteEvents::allows($group)) {
            $response->with('recentEvents', null)->with('canPostEvent', false);
        }
        // SNS の管理者は、グループの管理者でなくてもメンバー管理を開ける（App\Features\Priv8SiteAdminMembers）
        if ($response instanceof InertiaResponse) {
            $response->with('priv8SiteAdmin', SiteAdmin::is($request->user()));
        }
        // 固定のグループからは抜けられない（Priv8QuitGroup）
        if ($response instanceof InertiaResponse && (bool) Group::query()->whereKey($group)->value('is_default')) {
            $response->with('canLeave', false);
        }

        return $response;
    }

    public function edit(Request $request): View|InertiaResponse
    {
        $response = parent::edit($request);
        if ($response instanceof InertiaResponse) {
            $id = $request->integer('id');
            $response->with('priv8Icon', $id > 0 ? GroupIcon::of($id) : null)
                ->with('priv8Flags', $id > 0 ? GroupFlags::of($id) : GroupFlags::DEFAULTS);
        }

        return $response;
    }

    public function save(GroupRequest $request, CreateGroup $create, UpdateGroup $update): RedirectResponse
    {
        $emoji = Str::trim((string) $request->input('priv8_icon', ''));
        if ($emoji !== '' && ! GroupIcon::valid($emoji)) {
            throw ValidationException::withMessages(['priv8_icon' => '絵文字を1文字だけ入れてください。']);
        }

        // 作ったときは、できたグループの id をここで受け取る
        $created = null;
        Event::listen('eloquent.created: '.Group::class, function (Group $g) use (&$created) {
            $created ??= $g;
        });

        $response = parent::save($request, $create, $update);

        $groupId = $request->integer('id') ?: $created?->getKey();
        // 送られてこなかったとき（Classic の画面など）は変えない
        if ($groupId && $request->has('priv8_icon') && ! session()->has('error') && Group::whereKey($groupId)->exists()) {
            GroupIcon::set((int) $groupId, $emoji);
        }
        // 表示の属性（App\Features\Priv8GroupFlags）。送られてきたものだけ変える
        if ($groupId && ! session()->has('error') && Group::whereKey($groupId)->exists()) {
            $flags = [];
            foreach (GroupFlags::NAMES as $name) {
                if ($request->has("priv8_{$name}")) {
                    $flags[$name] = $request->boolean("priv8_{$name}");
                }
            }
            if ($flags !== []) {
                GroupFlags::set((int) $groupId, $flags);
            }
        }

        return $response;
    }
}
