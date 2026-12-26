<?php

namespace App\Features\Priv8Manager\Power;

use App\Features\Auth\Events\MemberRegistered;
use App\Features\DirectMessage\Actions\SendDirectMessage;
use App\Features\DirectMessage\DirectMessageComposeData;
use App\Features\Priv8Manager\ManagerDesk;
use Throwable;

/** priv8: 新しい人が登録して、管理人の「何でもできる形」が止まったことを、SNS の管理者に管理人から DM で知らせる（manager-power） */
final class PowerStopped
{
    public function __construct(private readonly ManagerDesk $desk, private readonly SendDirectMessage $send) {}

    public function handle(MemberRegistered $event): void
    {
        // 止まったときの 1 回だけ。2 人目からは知らせない
        if (! ManagerDesk::enabled() || ! config('priv8.manager_power') || ManagerPower::until() === null || ManagerPower::newcomers() !== 1) {
            return;
        }
        try {
            $manager = $this->desk->manager();
            if ($manager?->owner_member_id === null) {
                return;
            }
            ($this->send)($manager, new DirectMessageComposeData((int) $manager->owner_member_id, null,
                "新しく {$event->member->name} さんが登録しました。知らない人が、ほかの人の DM を読んだり、何かを消したりできないように、私の「だれでも何でも頼める形」を止めました。"
                .'いまは、それぞれの人が画面でもできることだけを引き受けます。この人にも使ってもらってよければ、また動かすよう Claude に頼んでください。'), false);
        } catch (Throwable $e) {
            report($e); // 知らせられなくても、登録は成功している
        }
    }
}
