<?php

namespace App\Features\Priv8Lunch;

use App\Features\Priv8Kit\KitAudience;
use App\Features\Priv8Notify\Priv8Notice;
use App\Models\Member;

/** ランチランダマイザー: くじを引いたら、本人に組と出発の時刻を知らせる */
class LunchNotice extends Priv8Notice
{
    public function __construct(public readonly Member $bot, public readonly LunchDay $day, public readonly string $title) {}

    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return ! $notifiable->isAiAccount() && ! $notifiable->is_login_rejected && KitAudience::inGroup($notifiable, (int) $this->day->group_id);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return ['kind' => self::KIND, 'type' => 'site_lunch_drawn', 'author_id' => (int) $this->bot->getKey(), 'title' => $this->title, 'url' => '/lunch/'.$this->day->id];
    }
}
