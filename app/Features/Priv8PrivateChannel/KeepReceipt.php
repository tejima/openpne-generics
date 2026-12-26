<?php

namespace App\Features\Priv8PrivateChannel;

use App\Features\Notifications\Serializers\NotificationFeedSerializer;
use App\Features\Reactions\Notifications\ReactionNotificationChannel;
use App\Models\DirectMessage;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Vendor\DatabaseNotification;
use App\Support\ChatPreview;
use App\Support\Stream\StreamPage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * priv8: 通知の一覧（ベル）に入った通知の控えを、本人のプライベートチャンネルに書き込みとして残す（元の通知はそのまま）。
 *
 * 載せるのは通知の一覧と同じ1行の文と、開く先。DM は中身も載せる（誘った自分の AI に読ませてよい、2026-12-25）。
 * 中身は届いたときの写しなので、あとで DM を消しても控えは残る。
 * 書き込みの出来事（GroupMessagePosted）は起こさないので、ここから通知・webhook・リンクのカードは生まれない。
 */
class KeepReceipt
{
    public const MARK = '🔔';

    /** 同じ部屋の「書き込みがありました」は、この間に1つだけ残す（にぎやかな部屋で控えが埋まらないように） */
    public const ROOM_MINUTES = 60;

    /** 載せる DM の中身の長さ。本文の列（64KB）に、日本語でも収まる分 */
    public const TEXT_MAX = 10000;

    public function handle(NotificationSent $event): void
    {
        if (! PrivateChannels::enabled() || ! $event->notifiable instanceof Member || ! in_array($event->channel, ['database', ReactionNotificationChannel::class], true)) {
            return;
        }

        // 控えのつまずきで、元の通知を失敗させない（SendWebPushNudge と同じ）
        try {
            $row = $event->response instanceof DatabaseNotification
                ? $event->response
                // リアクションの経路は行を返さない。まとめられて行が無ければ、控えも要らない
                : DatabaseNotification::query()->find($event->notification->id);
            if ($row !== null) {
                $this->keep($event->notifiable, $row);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function keep(Member $member, DatabaseNotification $row): void
    {
        $source = ($row->data['kind'] ?? null) === 'group_talk_new_message' ? 'room:'.(int) ($row->data['group_id'] ?? 0) : null;
        if ($source !== null && DB::table('priv8_private_channel_receipts')->where('member_id', $member->getKey())
            ->where('source_key', $source)->where('created_at', '>', now()->subMinutes(self::ROOM_MINUTES))->exists()) {
            return;
        }
        $channel = PrivateChannels::ensure($member);
        if ($channel === null) {
            return;
        }

        $label = NotificationFeedSerializer::classicRows(new StreamPage(new Collection([$row]), false), $member)->first()?->label ?? '';
        $label = mb_substr((string) preg_replace('/\s+/u', ' ', $label), 0, 500);
        $url = NotificationFeedSerializer::targetUrl($row);
        $url = $url !== null && mb_strlen($url) <= 500 ? $url : null;

        $text = self::directMessageText($member, $row);

        DB::transaction(function () use ($member, $channel, $label, $url, $text, $source): void {
            $message = GroupMessage::create([
                'group_id' => $channel->getKey(),
                'member_id' => null,
                'body' => self::MARK.' '.$label.($url === null ? '' : "\n".url($url)).($text === null ? '' : "\n\n".$text),
            ]);
            $now = now();
            DB::table('priv8_private_channel_receipts')->insert([
                'group_message_id' => $message->getKey(), 'member_id' => $member->getKey(),
                'label' => $label, 'url' => $url, 'text' => $text, 'source_key' => $source, 'created_at' => $now, 'updated_at' => $now,
            ]);
        });
    }

    /** 届いた DM の中身。DM の知らせでなければ、また本人あてでなければ null。画像やファイルは、あることだけを書く */
    private static function directMessageText(Member $member, DatabaseNotification $row): ?string
    {
        if (($row->data['kind'] ?? null) !== 'direct_message_received') {
            return null;
        }
        $message = DirectMessage::query()
            ->whereHas('recipients', fn ($q) => $q->where('recipient_id', $member->getKey())->whereNull('recipient_purged_at'))
            ->find($row->data['direct_message_id'] ?? null);
        if ($message === null) {
            return null;
        }
        $attached = ChatPreview::imagesLine($message->pictures()->exists(), $message->files()->exists());
        $parts = [Str::trim((string) $message->subject), Str::trim((string) $message->body), $attached === '' ? '' : "［{$attached}］"];
        $text = implode("\n", array_filter($parts, fn (string $part): bool => $part !== ''));

        return $text === '' ? null : (mb_strlen($text) > self::TEXT_MAX ? mb_substr($text, 0, self::TEXT_MAX).'…' : $text);
    }
}
