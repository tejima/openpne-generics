<?php

namespace App\Features\Priv8Manager\Reader;

use App\Database\InstantColumns;
use App\Database\StoredTime;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Support\Database\SearchCollation;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * priv8: サーバーの外の Claude が、頼みを読むために見てよい表（manager-reader）。読むだけ。
 * 鍵・ログイン・トークンの表は入れず、入れた表でも、名前が鍵やメールアドレスらしい列は返さない。
 * プライベートチャンネルの中は「管理者にも見せない」と決めてあるので返さない（2026-12-24）。
 */
final class PowerTables
{
    private const TABLES = [
        'members', 'profiles', 'member_profiles', 'friendships', 'friend_requests', 'member_blocks',
        'diaries', 'diary_comments', 'timeline_posts', 'direct_messages', 'direct_message_recipients',
        'groups', 'group_members', 'group_join_requests', 'group_categories', 'group_topics', 'group_topic_comments',
        'group_events', 'group_event_comments', 'group_event_members', 'group_messages', 'reactions', 'navigations', 'navigation_translations',
        'priv8_flow_categories', 'priv8_flow_channels', 'priv8_flow_slots', 'priv8_flow_rotas', 'priv8_flow_shift_signups', 'priv8_flow_announcements',
        'priv8_group_icons', 'priv8_wiki_pages', 'priv8_forms', 'priv8_form_responses', 'priv8_maps', 'priv8_map_layers', 'priv8_map_features', 'priv8_map_notes', 'priv8_map_note_replies',
        'priv8_ticket_events', 'priv8_ticket_types', 'priv8_manager_asks', 'priv8_group_operations', 'priv8_looks', 'sns_settings',
    ];

    private const HIDDEN = '/pass|secret|token|remember|recovery|email|mail|scheme|hash|key_|_key$/i';

    private const MAX_ROWS = 50;

    private const MAX_TEXT = 2000;

    /** @return array<string, list<string>> 表 => 列 */
    public static function map(): array
    {
        $map = [];
        foreach (self::TABLES as $table) {
            $columns = Schema::getColumnListing($table);
            if ($columns !== []) {
                $map[$table] = self::visible($columns);
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $query  table・where（列 => 値）・contains（列 => 言葉）・order（列。頭に - で大きい順）・limit
     * @return list<array<string, mixed>>
     *
     * @throws ManagerRefused
     */
    public static function look(array $query): array
    {
        $table = (string) ($query['table'] ?? '');
        if (! in_array($table, self::TABLES, true)) {
            throw new ManagerRefused("{$table} という表は見られません。");
        }
        $columns = self::visible(Schema::getColumnListing($table));
        $known = function (string $column) use ($columns, $table): string {
            return in_array($column, $columns, true) ? $column : throw new ManagerRefused("{$table} に {$column} という列は無いか、見られません。");
        };
        $rows = DB::table($table)->select($columns);
        foreach ((array) ($query['where'] ?? []) as $column => $value) {
            is_array($value) ? $rows->whereIn($known((string) $column), $value) : $rows->where($known((string) $column), $value);
        }
        foreach ((array) ($query['contains'] ?? []) as $column => $word) {
            SearchCollation::whereContains($rows, $known((string) $column), (string) $word);
        }
        foreach (['group_messages' => 'group_id', 'groups' => 'id', 'group_members' => 'group_id', 'group_topics' => 'group_id', 'group_events' => 'group_id',
            'priv8_group_operations' => 'group_id', 'priv8_secret_rooms' => 'group_id'] as $of => $column) {
            if ($table === $of) {
                $rows->whereNotIn($column, SecretRooms::closedIds());
            }
        }
        if ($table === 'group_topic_comments') {
            $rows->whereNotIn('group_topic_id', DB::table('group_topics')->whereIn('group_id', SecretRooms::closedIds())->select('id'));
        }
        if ($table === 'sns_settings') {
            $rows->where('key', '!=', SnsSettingKey::AdminMailAddress->value);
        }
        $order = (string) ($query['order'] ?? '');
        if ($order !== '') {
            $rows->orderBy($known(ltrim($order, '-')), str_starts_with($order, '-') ? 'desc' : 'asc');
        }

        return $rows->limit(max(1, min(self::MAX_ROWS, (int) ($query['limit'] ?? 20))))->get()
            ->map(function (object $row) use ($table): array {
                $row = array_map(
                    fn (mixed $v): mixed => is_string($v) && mb_strlen($v) > self::MAX_TEXT ? mb_substr($v, 0, self::MAX_TEXT).'…（続きあり）' : $v, (array) $row);
                // 表の中の時刻は UTC。見せるのはサイトの時計で
                foreach (InstantColumns::TABLES[$table] ?? [] as $column) {
                    if (is_string($row[$column] ?? null)) {
                        $row[$column] = StoredTime::parse($row[$column])->toDateTimeString();
                    }
                }

                return $row;
            })->all();
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    private static function visible(array $columns): array
    {
        return array_values(array_filter($columns, fn (string $c): bool => preg_match(self::HIDDEN, $c) !== 1));
    }
}
