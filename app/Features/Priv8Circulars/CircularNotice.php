<?php

namespace App\Features\Priv8Circulars;

use App\Features\Priv8MemberNames\MemberNames;
use App\Features\Priv8Notify\Priv8Notice;
use App\Models\Member;

/** priv8: 回覧の通知（回ってきた・まだ見ていない）。届ける時に、まだ見ていないか・いまも読めるかを確かめ直す */
class CircularNotice extends Priv8Notice
{
    public const SENT = 'circular_sent';

    public const REMINDER = 'circular_reminder';

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Circular $circular, public readonly string $type) {}

    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return CircularAccess::enabled()
            && $this->circular->recipients()->where('member_id', $notifiable->getKey())->waiting()->exists();
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        $title = $this->circular->title;
        $by = MemberNames::plain($this->circular->owner);

        return [
            'kind' => self::KIND,
            'type' => $this->type,
            'author_id' => $this->circular->owner_id,
            'title' => match (true) {
                $this->type === self::REMINDER => "回覧「{$title}」を、まだ見ていません",
                $by === null => "回覧「{$title}」が回ってきました",
                default => "{$by}さんから、回覧「{$title}」が回ってきました",
            },
            'url' => $this->circular->url(),
        ];
    }
}
