<?php

namespace App\Features\Priv8Flow;

use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * priv8: トークの画面（/groups/{id}/talk）を、同じグループの Flow へ送る（talk-to-flow、設定 PRIV8_TALK_TO_FLOW）。
 *
 * 送るのは画面だけ。Flow が読み書きに使うトークの JSON と POST はそのまま通す。見られる範囲は Flow の側がトークと同じ
 * 決まりで確かめる。トークの機能が切られているとき・ログインしていないときは手を出さず、今までどおり 404・ログインの画面になる。
 */
class TalkToFlow
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('priv8.talk_to_flow') || ! $request->routeIs('group.talk.show')
            || ! $request->user() instanceof Member || ! Feature::GroupTalk->enabled()) {
            return $next($request);
        }

        $group = $request->route('group');

        // ?m= は「そのメッセージを開く」で、Flow も同じ名前で受ける。ほかの古い画面だけの指定（before・reply）は捨てる
        return redirect()->route('priv8.flow.show', ['group' => $group instanceof Group ? $group->getKey() : $group] + $request->only('m'));
    }
}
