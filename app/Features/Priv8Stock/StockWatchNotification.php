<?php

namespace App\Features\Priv8Stock;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * priv8: ウォッチしている Stock のページが直されたことの通知（StockWatches、priv8-stock-features の (2)）。
 *
 * 通知の一覧と、そこからのプッシュ（SendWebPushNudge は database の通知で送る）で届く。メールは送らない
 * （Kit の @ の通知 App\Features\Priv8Kit\KitMentionNotification と同じ届け方）。開くとその版の差分へ。
 */
class StockWatchNotification extends Notification
{
    use Queueable;

    public const KIND = 'priv8_wiki_watched';

    public function __construct(
        public readonly Member $author,
        public readonly string $title,
        public readonly string $url,
        public readonly bool $created,
        public readonly string $summary,
    ) {}

    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return ! $notifiable->is($this->author)
            && ! $notifiable->is_login_rejected
            && ! BlockLookup::hasAnyBlockBetween($notifiable, $this->author);
    }

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'author_id' => $this->author->getKey(),
            'title' => $this->title,
            'url' => $this->url,
            'created' => $this->created,
            'summary' => $this->summary,
        ];
    }
}
