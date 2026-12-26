<?php

namespace App\Features\Priv8Maps;

use App\Features\Block\BlockLookup;
use App\Features\Priv8Notify\Priv8Notice;
use App\Models\Member;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * priv8: 自分の付箋に返信が付いた・解決にされたことの通知（map-note-notify）。設定 priv8.map_note_social がオンのときだけ。
 *
 * - 届くのは付箋を貼った人。自分の返信・解決、マップを見られなくなった人、ブロックの間柄には届かない
 * - 返信の通知をまだ読んでいなければ、新しく足さずにその1件を書き換える（数と、いちばん新しい返信）。プッシュは最初の1件だけ
 * - 続けて届いた返信を1件にまとめるため、キューに積まずにその場で書く（プッシュは上流の仕組みが別に送る）
 */
class MapNoteNotice extends Priv8Notice
{
    public function __construct(
        public readonly Member $actor,
        public readonly Map $map,
        public readonly MapNote $note,
        public readonly string $type,
        public readonly string $excerpt,
    ) {}

    public static function replied(Member $actor, Map $map, MapNote $note, string $body): void
    {
        self::deliver(new self($actor, $map, $note, self::MAP_NOTE_REPLIED, $body));
    }

    public static function resolved(Member $actor, Map $map, MapNote $note): void
    {
        self::deliver(new self($actor, $map, $note, self::MAP_NOTE_RESOLVED, (string) $note->body));
    }

    private static function deliver(self $notice): void
    {
        $to = $notice->note->member()->first();
        if (! config('priv8.map_note_social') || ! $to instanceof Member || ! $notice->shouldSend($to, 'database')) {
            return;
        }
        $unread = $to->unreadNotifications()
            ->where('data->type', $notice->type)
            ->where('data->note_id', (int) $notice->note->id)
            ->first();
        if ($unread === null) {
            Notification::sendNow($to, $notice);

            return;
        }
        $unread->forceFill([
            'data' => ['count' => (int) ($unread->data['count'] ?? 1) + 1] + $notice->toArray($to),
            'created_at' => now(),
        ])->save();
    }

    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return ! $notifiable->is($this->actor)
            && ! $notifiable->is_login_rejected
            && MapAccess::canView($notifiable, $this->map)
            && ! BlockLookup::hasAnyBlockBetween($notifiable, $this->actor);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'type' => $this->type,
            'author_id' => (int) $this->actor->getKey(),
            'note_id' => (int) $this->note->id,
            'title' => (string) $this->map->title,
            'excerpt' => mb_strimwidth(Str::trim($this->excerpt), 0, 200, '…'),
            'count' => 1,
            'url' => '/map/'.$this->map->id.'?note='.$this->note->id,
        ];
    }
}
