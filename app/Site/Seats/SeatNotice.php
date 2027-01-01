<?php

namespace App\Site\Seats;

use App\Features\Block\BlockLookup;
use App\Features\Priv8Notify\Priv8Notice;
use App\Models\Member;

/** 座席表: だれかが「知ってるよ」と言ったら、幹事にだけ知らせる */
class SeatNotice extends Priv8Notice
{
    public function __construct(public readonly Member $actor, public readonly Seat $seat, public readonly SeatRoom $room) {}

    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return ! $notifiable->is($this->actor) && ! $notifiable->is_login_rejected && SeatAccess::isOwner($notifiable, $this->room)
            && ! BlockLookup::hasAnyBlockBetween($notifiable, $this->actor);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return ['kind' => self::KIND, 'type' => 'site_seats_hint', 'author_id' => (int) $this->actor->getKey(),
            'title' => "{$this->actor->name}さんが「{$this->seat->name}」さんの連絡先を知っているそうです", 'url' => '/seats/'.$this->room->id.'?seat='.$this->seat->id];
    }
}
