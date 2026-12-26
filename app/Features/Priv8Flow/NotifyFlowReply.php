<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Features\GroupTalk\GroupTalkNotificationEligibility;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;

/**
 * priv8: Flow（と上流のトークの画面）で返信したら、元のメッセージの人に知らせる（FlowReplyNotification）。
 * 自分への返信・退会した人・その返信でメンションして既に通知した人には送らない。グループのメンバーでなくなった人・
 * ログインを止められた人・ブロックし合っている人も送らない（メンションと同じ GroupTalkNotificationEligibility::canReceiveMention）。
 * 「メンションだけ」のチャンネルでもメンションと同じく届き、「なし」のチャンネルでは届かない（priv8-flow-notify）。
 */
class NotifyFlowReply
{
    public function handle(GroupMessagePosted $event): void
    {
        $message = $event->message;
        if ($message->in_reply_to_id === null) {
            return;
        }
        $group = $message->group;
        $parent = GroupMessage::query()->find($message->in_reply_to_id);
        if (! $group instanceof Group || $parent === null || (int) $parent->group_id !== (int) $group->getKey()) {
            return;
        }
        $recipient = Member::query()->find($parent->member_id);
        if ($recipient === null
            || $recipient->is($event->author)
            || in_array((int) $recipient->getKey(), array_map('intval', $event->mentionedMemberIds), true)
            || ! GroupTalkNotificationEligibility::canReceiveMention($recipient, $group, $event->author)) {
            return;
        }

        $recipient->notify((new FlowReplyNotification($event->author, $message))->locale($recipient->locale ?? app()->getLocale()));
    }
}
