<?php

namespace App\Site\Lend;

use App\Features\Block\BlockLookup;
use App\Features\Priv8Notify\Priv8Notice;
use App\Models\Member;

/**
 * かしかり: SNS の通知。届けるのは、相手が次に動く必要のある 2 つだけ（借りたい人が来た・貸してもらえる）。
 * 出した・返ってきた・消した、は知らせない。title は、通知の一覧にそのまま出る文。
 */
class LendNotice extends Priv8Notice
{
    public function __construct(public readonly Member $actor, public readonly LendItem $item, public readonly string $type) {}

    public static function asked(Member $actor, LendItem $item): void
    {
        $item->owner?->notify(new self($actor, $item, 'site_lend_asked'));
    }

    public static function lent(Member $actor, LendItem $item, Member $borrower): void
    {
        $borrower->notify(new self($actor, $item, 'site_lend_lent'));
    }

    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return ! $notifiable->is($this->actor)
            && ! $notifiable->is_login_rejected
            && LendAccess::canView($notifiable, $this->item)
            && ! BlockLookup::hasAnyBlockBetween($notifiable, $this->actor);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'type' => $this->type,
            'author_id' => (int) $this->actor->getKey(),
            'title' => $this->type === 'site_lend_asked'
                ? "{$this->actor->name}さんが「{$this->item->title}」を借りたいそうです"
                : "{$this->actor->name}さんが「{$this->item->title}」を貸してくれます",
            'url' => '/lend/'.$this->item->id,
        ];
    }
}
