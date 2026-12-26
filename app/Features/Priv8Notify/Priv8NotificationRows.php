<?php

namespace App\Features\Priv8Notify;

use App\Features\Priv8Kit\KitMentionNotification;
use App\Features\Priv8Stock\StockWatchNotification;

/**
 * priv8: 上流の通知の一覧（NotificationFeedSerializer・NotificationPreview）が、priv8 の種類の行を読むための口。
 * 種類ごとに上流のファイルへ分岐を足さないよう、priv8 の種類はここでまとめて答える。
 * - priv8_kit_mentioned（SNS ツールキットの @、KitMentionNotification）
 * - priv8_wiki_watched（ウォッチしている Stock のページの編集、StockWatchNotification）
 * - priv8_notice（アンケートの通知・Flow のお知らせなど、Priv8Notice）
 */
final class Priv8NotificationRows
{
    public static function handles(?string $kind): bool
    {
        return in_array($kind, [KitMentionNotification::KIND, StockWatchNotification::KIND, Priv8Notice::KIND], true);
    }

    /** @param  array<string, mixed>  $data */
    public static function actorId(array $data): ?int
    {
        $id = $data['author_id'] ?? null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }

    /**
     * 書いた時に決めた SNS の中のパス（読めるかは開いた先が確かめる）
     *
     * @param  array<string, mixed>  $data
     */
    public static function url(array $data): ?string
    {
        $url = (string) ($data['url'] ?? '');

        return str_starts_with($url, '/') && ! str_starts_with($url, '//') ? $url : null;
    }

    /** @param  array<string, mixed>  $data */
    public static function label(array $data, ?string $actorName): string
    {
        $name = $actorName ?? __('%Withdrawn_member%');
        $title = (string) ($data['title'] ?? '');

        if (($data['kind'] ?? null) === KitMentionNotification::KIND) {
            return __(':name mentioned you in :app “:title”.', ['name' => $name, 'app' => KitMentionNotification::appLabel($data['app'] ?? null), 'title' => $title]);
        }

        if (($data['kind'] ?? null) === StockWatchNotification::KIND) {
            return __(($data['created'] ?? false) ? ':name created the Stock page “:title” on your watchlist.' : ':name edited the Stock page “:title” on your watchlist.', ['name' => $name, 'title' => $title]);
        }

        return match ($data['type'] ?? null) {
            // Flow のお知らせ（FlowAnnouncementNotice）
            'flow_announcement' => __('Announcement from :name: :title', ['name' => $name, 'title' => $title]),
            Priv8Notice::FORM_PUBLISHED => __(':name sent you the form “:title”.', ['name' => $name, 'title' => $title]),
            Priv8Notice::FORM_REMINDER => __('The form “:title” closes within a day, and you have not answered yet.', ['title' => $title]),
            Priv8Notice::FORM_RESPONSES => (int) ($data['count'] ?? 1) === 1
                ? __('Your form “:title” got 1 new response', ['title' => $title])
                : __('Your form “:title” got :count new responses', ['title' => $title, 'count' => (int) ($data['count'] ?? 1)]),
            // マップの付箋（App\Features\Priv8Maps\MapNoteNotice）
            Priv8Notice::MAP_NOTE_REPLIED => (int) ($data['count'] ?? 1) === 1
                ? __(':name replied to your note on the map “:title”.', ['name' => $name, 'title' => $title])
                : __('Your note on the map “:title” got :count new replies, the latest from :name.', ['name' => $name, 'title' => $title, 'count' => (int) $data['count']]),
            Priv8Notice::MAP_NOTE_RESOLVED => __(':name resolved your note on the map “:title”.', ['name' => $name, 'title' => $title]),
            default => $title,
        };
    }

    /** @param  array<string, mixed>  $data */
    public static function preview(array $data): ?string
    {
        // ツールキットの @ はまわりの本文、Stock のウォッチは編集の要約
        $excerpt = (string) (($data['kind'] ?? null) === StockWatchNotification::KIND ? ($data['summary'] ?? '') : ($data['excerpt'] ?? ''));

        return $excerpt === '' ? null : $excerpt;
    }
}
