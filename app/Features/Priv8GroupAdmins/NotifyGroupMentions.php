<?php

namespace App\Features\Priv8GroupAdmins;

use App\Features\Block\BlockLookup;
use App\Features\Group\GroupMembership;
use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Models\Group;
use App\Models\Member;

/**
 * priv8: Flow の一斉通知（GroupMentions）を、書いた人がその宛先のグループの管理者（管理者・副管理者）のときだけ送る
 * （2026-12-19: グループの管理者＝管理と一斉通知の権限を持つ人。ほかに特別な権限の仕組みは置かない）。
 * 通知は個人あてのメンションと同じもの。受け取るのは宛先のグループのメンバーのうち、書き込みのチャンネルを読める人
 * （ほかのグループあての通知もあるので、チャンネルのメンバーかどうかは問わない）。書いた人・ログインを止められた人・
 * ブロックし合っている人・個人あてのメンションですでに通知した人には送らない。
 */
class NotifyGroupMentions
{
    public function handle(GroupMessagePosted $event): void
    {
        $message = $event->message;
        $channel = $message->group;
        // priv8: プライベートチャンネルのメモの「@グループ名」で、ほかの人に知らせない
        if (! $channel instanceof Group || PrivateChannels::isPrivate((int) $channel->getKey())) {
            return;
        }
        $allowed = array_values(array_filter(
            GroupMentions::targets((string) $message->body, $channel),
            fn (int $id): bool => ($g = Group::find($id)) !== null && GroupMembership::canManage($g, $event->author),
        ));
        if ($allowed === []) {
            return;
        }
        $skip = array_flip(array_map('intval', $event->mentionedMemberIds));
        $skip[(int) $event->author->getKey()] = true;

        Member::query()
            ->whereIn('id', fn ($q) => $q->select('member_id')->from('group_members')->whereIn('group_id', $allowed))
            ->where('is_login_rejected', false)
            ->orderBy('id')
            ->each(function (Member $member) use ($skip, $channel, $event, $message): void {
                if (isset($skip[(int) $member->getKey()])
                    || ! GroupTalkAccess::canView($channel, $member)
                    || BlockLookup::hasAnyBlockBetween($member, $event->author)) {
                    return;
                }
                $member->notify(
                    (new GroupMentionNotification($event->author, $message))->locale($member->locale ?? app()->getLocale()),
                );
            });
    }
}
