<?php

namespace App\Features\Priv8PrivateChannel;

use App\Features\Group\GroupMembership;
use App\Models\Group;
use App\Models\Member;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * priv8: プライベートチャンネルのグループは Flow でだけ使う。グループのページは Flow へ送り、メンバーの追加・引き継ぎ・
 * 設定の変更・削除など、グループとしての操作は無いものにする。
 */
class PrivateChannelRoutes
{
    private const OPEN = ['priv8.flow.*', 'group.talk.*', 'member.config.ai.groups.quit'];

    private const PAGES = ['group.show', 'priv8.group.short', 'group.talk.show'];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $name = (string) $route?->getName();
        $group = $route?->parameter('group') ?? (in_array($name, ['group.edit', 'group.save'], true) ? $request->input('id') : null);
        $id = $group instanceof Group ? (int) $group->getKey() : (is_numeric($group) ? (int) $group : 0);
        if ($id < 1 || (Str::is(self::OPEN, $name) && $name !== 'group.talk.show') || ! PrivateChannels::isPrivate($id)) {
            return $next($request);
        }

        $member = $request->user();
        abort_unless(in_array($name, self::PAGES, true) && $member instanceof Member
            && GroupMembership::isMember((new Group)->forceFill(['id' => $id]), $member), 404);

        return redirect()->route('priv8.flow.show', ['group' => $id] + $request->only('m'));
    }
}
