<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\Exceptions\GroupTalkActionException;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** priv8: Flow の選択肢のボタン（priv8-flow-choices）。押すと返信が投稿され、選択肢は閉じる */
class FlowChoiceController extends Controller
{
    public function answer(Request $request, Group $group, GroupMessage $message, AnswerTalkChoice $answer): JsonResponse
    {
        $member = $request->user();
        abort_unless($member instanceof Member && GroupTalkAccess::canView($group, $member), 404);
        abort_unless((int) $message->group_id === (int) $group->getKey(), 404);
        $data = $request->validate(['index' => ['required', 'integer', 'min:0', 'max:'.(TalkChoices::MAX - 1)]]);

        try {
            $reply = $answer($member, $group, $message, (int) $data['index']);
        } catch (GroupTalkActionException) {
            $reply = null;
        }

        // 押せなかったとき（もう決まっていた・押せない人）も、今の選択肢を返して画面を合わせる
        return response()->json([
            'answered' => $reply !== null,
            'replyId' => $reply?->getKey(),
            // 管理人へのお願い（manager-power）で、このチャンネルごと消した
            'gone' => ! Group::query()->whereKey($group->getKey())->exists(),
            ...TalkChoices::forWeb($message, $member),
        ], $reply !== null ? 200 : 409);
    }
}
