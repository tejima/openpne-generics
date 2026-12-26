<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Priv8Notify\Priv8Notice;
use App\Models\Group;
use App\Models\Member;

/**
 * priv8: 当番の前日の催促（flow-shifts）。確定した人へ「明日の当番」、世話役（空きなら管理者）へ「明日の当番が足りない」。
 * 文面は送るときに呼び名（PRIV8_SHIFT_WORDS）で組み立てて title に入れる（通知の一覧はそれをそのまま出す）。
 */
class FlowShiftNotice extends Priv8Notice
{
    public const TYPE = 'flow_shift';

    public function __construct(
        public readonly int $groupId,
        public readonly string $text,
    ) {}

    public function shouldSend(Member $notifiable, string $channel): bool
    {
        $group = Group::query()->find($this->groupId);

        return FlowShifts::enabled() && $group !== null && ! $notifiable->is_login_rejected && GroupTalkAccess::canView($group, $notifiable);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'type' => self::TYPE,
            'author_id' => null,
            'title' => $this->text,
            'url' => '/flow/'.$this->groupId.'?shifts=1',
        ];
    }
}
