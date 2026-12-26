<?php

namespace App\Features\Priv8GroupAdmins;

use App\Features\Block\BlockLookup;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTalk\TalkReadCursor;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use Carbon\CarbonImmutable;

/**
 * priv8: 一斉通知（@everyone・@グループ名）の通知。見た目・届け方は個人あてのメンションと同じ。ほかのグループあての通知も
 * あるので、届ける前の確かめでは「チャンネルのメンバーか」でなく「チャンネルを読めるか」を見る（NotifyGroupMentions）。
 */
class GroupMentionNotification extends GroupTalkMentionedNotification
{
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        $group = $this->message->group;

        return static::feature()->enabled()
            && $group !== null
            && ! $notifiable->is($this->author)
            && ! $notifiable->is_login_rejected
            && GroupTalkAccess::canView($group, $notifiable)
            && ! BlockLookup::hasAnyBlockBetween($notifiable, $this->author)
            && ($channel !== 'database' || TalkReadCursor::isBehind(
                (int) $this->message->group_id,
                (int) $notifiable->getKey(),
                CarbonImmutable::instance($this->message->created_at),
                (int) $this->message->getKey(),
            ));
    }

    /** 通知の一覧・既読の処理は、個人あてのメンションと同じ種類として扱う */
    public function databaseType(object $notifiable): string
    {
        return GroupTalkMentionedNotification::class;
    }
}
