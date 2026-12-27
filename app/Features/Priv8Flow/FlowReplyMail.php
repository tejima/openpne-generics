<?php

namespace App\Features\Priv8Flow;

use App\Models\GroupMessage;
use Illuminate\Support\Str;

/**
 * priv8: 返信のメールの本文に、元のメッセージも並べる（priv8-flow-notify-more、2026-12-23）。
 * 返信の通知そのものは上流のもの（GroupTalkMentionedNotification::ofReply、2026-12-28 に priv8 の FlowReplyNotification から替えた）。
 */
final class FlowReplyMail
{
    public static function body(GroupMessage $reply): string
    {
        $asked = $reply->in_reply_to_id === null ? '' : Str::trim((string) GroupMessage::query()->whereKey($reply->in_reply_to_id)->value('body'));

        return $asked === '' ? $reply->mailBody()
            : __('Your message:')."\n".mb_strimwidth($asked, 0, 400, '…')."\n\n".__('Reply:')."\n".$reply->mailBody();
    }
}
