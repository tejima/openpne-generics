<?php

namespace App\Features\Priv8HqWebhook;

use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Features\Priv8SecretRoom\SecretRooms;
use Illuminate\Support\Str;

/** priv8: 決めたグループに投稿されたら、HQ へ知らせるジョブを積む（投稿を記録したあとに送る） */
class NotifyHqOfPost
{
    public function handle(GroupMessagePosted $event): void
    {
        $groupId = (int) $event->message->group_id;
        if (! HqWebhook::watches($groupId) || SecretRooms::closed($groupId)) {
            return;
        }

        SendHqWebhook::dispatch((string) Str::uuid(), $groupId, (int) $event->message->getKey(), (int) $event->author->getKey())->afterCommit();
    }
}
