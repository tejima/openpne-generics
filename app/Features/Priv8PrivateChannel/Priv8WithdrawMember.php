<?php

namespace App\Features\Priv8PrivateChannel;

use App\Features\Member\Actions\WithdrawMember;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Models\Member;

/**
 * priv8: 退会のとき、プライベートチャンネルを先に中身ごと消す。上流の片付けはグループの行を読んで席を外すので、
 * 管理者やコマンドが退会させるときも（本人の AI の席も）見えるよう、スコープを外して動かす。
 */
class Priv8WithdrawMember extends WithdrawMember
{
    public function purge(Member $member, ?Member $actor = null): void
    {
        PrivateChannels::drop($member);
        PrivateChannels::revealing(fn () => SecretRooms::revealing(fn () => parent::purge($member, $actor)));
    }
}
