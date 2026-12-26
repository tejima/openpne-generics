<?php

namespace App\Features\Priv8PrivateChannel;

use App\Models\GroupMessage;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Notifications\GroupTalk\GroupTalkMessagePostedNotification;
use App\Notifications\GroupTalk\GroupTalkReactedNotification;
use Illuminate\Notifications\Events\NotificationSending;

/**
 * priv8: プライベートチャンネルの中の書き込み・メンション・返信・リアクションからは、どの経路の通知も出さない
 * （新着バッジ・未読は絶対に出さない、2026-12-25。控えがまた控えを生むことも、これで起きない）。
 */
class QuietPrivateChannel
{
    public function handle(NotificationSending $event): ?bool
    {
        $notification = $event->notification;
        $groupId = match (true) {
            $notification instanceof GroupTalkMentionedNotification, $notification instanceof GroupTalkMessagePostedNotification => $notification->message->group_id,
            $notification instanceof GroupTalkReactedNotification => GroupMessage::query()->whereKey($notification->reactableId)->value('group_id'),
            default => null,
        };

        return $groupId !== null && PrivateChannels::isPrivate((int) $groupId) ? false : null;
    }
}
