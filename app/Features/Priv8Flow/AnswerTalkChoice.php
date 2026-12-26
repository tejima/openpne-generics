<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 選択肢のボタンを押す（priv8-flow-choices）。選択肢の文字を本文にした返信を、押した人の名前で投稿し、
 * 選択肢を閉じる。同時に二人が押しても、決まるのは先の一人（行を握ってから確かめる）。押せない・もう決まっているなら null。
 */
class AnswerTalkChoice
{
    public function __construct(private CreateGroupMessage $create) {}

    public function __invoke(Member $member, Group $group, GroupMessage $question, int $index): ?GroupMessage
    {
        return DB::transaction(function () use ($member, $group, $question, $index) {
            $choice = TalkChoice::query()->where('group_message_id', $question->getKey())->lockForUpdate()->first();
            if ($choice === null || ! isset($choice->options[$index]) || ! TalkChoices::canAnswer($member, $choice, $question, $group)) {
                return null;
            }

            $reply = ($this->create)($member, $group, (string) $choice->options[$index], inReplyTo: $question);

            $choice->forceFill([
                'answer_index' => $index,
                'answered_by' => $member->getKey(),
                'answer_message_id' => $reply->getKey(),
                'answered_at' => now(),
            ])->save();

            return $reply;
        });
    }
}
