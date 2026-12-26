<?php

namespace App\Features\Priv8Kit;

use App\Models\Member;
use App\Support\GroupTags;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * priv8 SNS ツールキット: ジェネリックアプリの本文の @ を見つけ、新しく増えた人にだけ知らせる（2026-12-20）。
 *
 * 保存のたびに同じ人へ届かないよう、前の本文と新しい本文の @ を比べる。アプリごとに @ の書き方が違うので、見つけ方を2つ持つ。
 * - Stock（ウィキテキスト）: [[利用者:{id}|@名前]]
 * - 打った文字（Map のメモ）: 「@名前」をメンバーの名前と突き合わせる（GroupTags::ranges と同じ決まり）
 */
class KitMentions
{
    /** 1回の保存で知らせる人数の上限（貼り付けた名簿で大勢に届かないように） */
    public const MAX_RECIPIENTS = 20;

    /** @return list<int> */
    public static function inWikitext(?string $text): array
    {
        preg_match_all('/\[\[\s*(?:利用者|User)\s*:\s*(\d+)\s*\|/u', (string) $text, $m);

        return self::ids($m[1]);
    }

    /** @return list<int> */
    public static function inPlainText(?string $text): array
    {
        $text = (string) $text;
        if (! str_contains($text, '@') && ! str_contains($text, '＠')) {
            return [];
        }
        $members = GroupTags::members();
        // 長い名前を先に（「@佐藤 健太」を「@佐藤」に取られない）
        usort($members, fn (array $a, array $b): int => mb_strlen($b['name']) <=> mb_strlen($a['name']));

        return self::ids(array_column(GroupTags::ranges($text, $members), 'groupId'));
    }

    /**
     * 新しく増えた @ の人に知らせる。
     *
     * @param  list<int>  $before  前の本文の @（新しく書いたときは []）
     * @param  list<int>  $after  新しい本文の @
     * @param  callable(Member): bool  $canRead  その人がこの本文を読めるか
     */
    public static function notify(Member $author, array $before, array $after, string $app, string $title, string $url, string $excerpt, callable $canRead): int
    {
        $added = array_values(array_diff($after, $before, [(int) $author->getKey()]));
        if ($added === []) {
            return 0;
        }
        $recipients = Member::query()->whereKey(array_slice($added, 0, self::MAX_RECIPIENTS))->where('is_login_rejected', false)->get()
            ->filter(fn (Member $m): bool => $canRead($m))->values();
        if ($recipients->isEmpty()) {
            return 0;
        }
        Notification::send($recipients, new KitMentionNotification($author, $app, $title, $url, mb_substr(Str::trim($excerpt), 0, 140), $recipients->modelKeys()));

        return $recipients->count();
    }

    /** @param  array<int|string>  $raw @return list<int> */
    private static function ids(array $raw): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $raw), fn (int $id) => $id > 0)));
    }
}
