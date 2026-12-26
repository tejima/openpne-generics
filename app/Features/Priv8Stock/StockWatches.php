<?php

namespace App\Features\Priv8Stock;

use App\Models\Member;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * priv8: Stock のウォッチリスト（MediaWiki の Watchlist。priv8-stock-features の (2)、2026-12-23）。
 *
 * - ページのタブの ☆ で入れる・外す。自分で編集したページは自動で入る（MediaWiki の既定と同じ）
 * - ページとノートは組（どちらでウォッチしても両方。表にはページの題で持つ）
 * - ウォッチしたページをほかの人が直したら、SNS の通知へ（StockWatchNotification）。
 *   MediaWiki のメール通知と同じく、そのページの通知を読むまでは重ねて送らない
 * - ページを移動したら、ウォッチも新しい名前へ写す（旧名の転送のページのウォッチも残す）
 */
class StockWatches
{
    public const TABLE = 'priv8_wiki_watches';

    /** 表に持つ題（ノート:X なら X） */
    public static function key(string $title): string
    {
        $title = StockTitle::normalize($title);
        $prefix = StockTitle::TALK.':';

        return str_starts_with($title, $prefix) ? substr($title, strlen($prefix)) : $title;
    }

    public static function isWatching(Member $member, string $title): bool
    {
        return DB::table(self::TABLE)->where('member_id', $member->getKey())->where('title', self::key($title))->exists();
    }

    public static function watch(Member $member, string $title): void
    {
        DB::table(self::TABLE)->insertOrIgnore(['member_id' => $member->getKey(), 'title' => self::key($title), 'created_at' => now()]);
    }

    public static function unwatch(Member $member, string $title): void
    {
        DB::table(self::TABLE)->where('member_id', $member->getKey())->where('title', self::key($title))->delete();
    }

    /** @return Collection<int, string> ウォッチしている題（ページの題。名前の順） */
    public static function titles(Member $member): Collection
    {
        return DB::table(self::TABLE)->where('member_id', $member->getKey())->orderBy('title')->pluck('title');
    }

    /** ページを移動したら、旧名をウォッチしていた人に新しい名前もウォッチさせる */
    public static function follow(string $from, string $to): void
    {
        $from = self::key($from);
        $to = self::key($to);
        if ($from === $to) {
            return;
        }
        $rows = DB::table(self::TABLE)->where('title', $from)->pluck('member_id')
            ->map(fn ($id) => ['member_id' => (int) $id, 'title' => $to, 'created_at' => now()])->all();
        if ($rows !== []) {
            DB::table(self::TABLE)->insertOrIgnore($rows);
        }
    }

    /**
     * 保存された版を、そのページをウォッチしている人に知らせる（書いた本人・読めない人・まだ前の通知を読んでいない人を除く）。
     */
    public static function notify(Member $author, StockPage $page, StockRevision $revision): void
    {
        $title = (string) $page->title;
        $recipients = Member::query()
            ->whereIn('id', DB::table(self::TABLE)->where('title', self::key($title))->select('member_id'))
            ->whereKeyNot($author->getKey())
            ->get()
            ->filter(fn (Member $m) => StockAccess::canRead($m, $page))
            ->reject(fn (Member $m) => $m->unreadNotifications()
                ->where('data->kind', StockWatchNotification::KIND)
                ->where('data->title', $title)
                ->exists());
        if ($recipients->isEmpty()) {
            return;
        }

        $url = StockTitle::url($title).($revision->parent_id !== null ? '?diff='.$revision->id.'&oldid='.$revision->parent_id : '');
        Notification::send($recipients, new StockWatchNotification(
            $author,
            $title,
            $url,
            $revision->parent_id === null,
            Str::limit((string) $revision->summary, 140, '…'),
        ));
    }
}
