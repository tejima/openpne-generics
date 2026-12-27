<?php

namespace App\Features\Priv8Flow;

use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Notifications\GroupTalk\GroupTalkMessagePostedNotification;
use App\Notifications\GroupTalk\GroupTalkReactedNotification;
use Illuminate\Notifications\Events\NotificationSending;

/**
 * priv8: 「何も通知しない」にしたチャンネルのトークの通知を、送る直前に止める（FlowSilence）。
 * メンション・返信（どちらも GroupTalkMentionedNotification）・リアクション・メッセージごとの通知の、どの経路（一覧・メール・プッシュ）も。
 */
class SilenceFlowNotifications
{
    public function handle(NotificationSending $event): ?bool
    {
        if (! $event->notifiable instanceof Member) {
            return null;
        }
        $groupId = self::groupOf($event->notification);

        return $groupId !== null && FlowSilence::is((int) $event->notifiable->getKey(), $groupId) ? false : null;
    }

    private static function groupOf(object $notification): ?int
    {
        if ($notification instanceof GroupTalkMentionedNotification || $notification instanceof GroupTalkMessagePostedNotification) {
            return (int) $notification->message->group_id;
        }
        // トークのリアクションの通知は、いつもトークのメッセージについて届く（ReactedContent）
        if ($notification instanceof GroupTalkReactedNotification) {
            $groupId = GroupMessage::query()->whereKey($notification->reactableId)->value('group_id');

            return $groupId === null ? null : (int) $groupId;
        }

        return null;
    }
}
