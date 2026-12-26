<?php

namespace App\Features\Priv8Kit;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * priv8 SNS ツールキット: ジェネリックアプリ（Stock・Map のメモ）の本文で @ されたことの通知（2026-12-20）。
 *
 * 通知の一覧と、そこからのプッシュ（SendWebPushNudge は database の通知で送る）で届く。メールは送らない。
 * 届ける前に、ログイン停止・ブロック・その本文を今も読めるか（canRead）を確かめる。
 */
class KitMentionNotification extends Notification
{
    use Queueable;

    public const KIND = 'priv8_kit_mentioned';

    /**
     * @param  string  $app  stock・map
     * @param  string  $title  ページ・マップの名前（通知の一覧に出す）
     * @param  string  $url  開く先（/stock/ページ・/map/1?note=2）
     * @param  string  $excerpt  @ のまわりの本文
     * @param  list<int>  $readers  null でなければ、この人たちだけが読める（届ける時に読めない人には送らない）
     */
    public function __construct(
        public readonly Member $author,
        public readonly string $app,
        public readonly string $title,
        public readonly string $url,
        public readonly string $excerpt,
        public readonly ?array $readers = null,
    ) {}

    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return ! $notifiable->is($this->author)
            && ! $notifiable->is_login_rejected
            && ($this->readers === null || in_array((int) $notifiable->getKey(), $this->readers, true))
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
            'app' => $this->app,
            'title' => $this->title,
            'url' => $this->url,
            'excerpt' => $this->excerpt,
        ];
    }

    public static function appLabel(?string $app): string
    {
        return match ($app) {
            // 'wiki' は、Stock が Wiki という名前だったころ（2026-12-26 まで）の通知
            'stock', 'wiki' => 'Stock',
            'map' => 'Map',
            default => 'SNS',
        };
    }
}
