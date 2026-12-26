<?php

namespace App\Features\Priv8GroupFlags;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * priv8: グループの表示の属性（2026-12-19）。
 *
 * - unlisted: SNS 上のグループの一覧（グループの検索・トップ）に出さない。メンバーは Flow や自分のグループからは開ける
 * - on_top: SNS のトップに出す。自動ではなく、選んだグループだけを出す（一覧に出さないものは出さない）
 * - on_profile: メンバーのプロフィールのグループの一覧に出す
 * - as_badge: メンバーのプロフィールに、グループの絵文字（App\Features\Priv8GroupIcon）をバッジとして出す
 */
class GroupFlags
{
    public const NAMES = ['unlisted', 'on_top', 'on_profile', 'as_badge'];

    public const DEFAULTS = ['unlisted' => false, 'on_top' => false, 'on_profile' => true, 'as_badge' => false];

    /** @return array{unlisted: bool, on_top: bool, on_profile: bool, as_badge: bool} */
    public static function of(int $groupId): array
    {
        return self::many([$groupId])[$groupId] ?? self::DEFAULTS;
    }

    /**
     * @param  list<int>  $groupIds
     * @return array<int, array{unlisted: bool, on_top: bool, on_profile: bool, as_badge: bool}> 行の無いグループも既定値で入る
     */
    public static function many(array $groupIds): array
    {
        $out = [];
        foreach ($groupIds as $id) {
            $out[(int) $id] = self::DEFAULTS;
        }
        if ($groupIds === []) {
            return $out;
        }
        try {
            $rows = DB::table('priv8_group_flags')->whereIn('group_id', $groupIds)->get();
        } catch (QueryException) {
            return $out;
        }
        foreach ($rows as $r) {
            $out[(int) $r->group_id] = [
                'unlisted' => (bool) $r->unlisted,
                'on_top' => (bool) $r->on_top,
                'on_profile' => (bool) $r->on_profile,
                'as_badge' => (bool) $r->as_badge,
            ];
        }

        return $out;
    }

    /** @param array<string, bool> $flags 渡したものだけ変える */
    public static function set(int $groupId, array $flags): void
    {
        $now = now();
        $values = array_intersect_key(array_map(fn ($v) => (bool) $v, $flags), self::DEFAULTS);
        $exists = DB::table('priv8_group_flags')->where('group_id', $groupId)->exists();
        if ($exists) {
            DB::table('priv8_group_flags')->where('group_id', $groupId)->update($values + ['updated_at' => $now]);
        } else {
            DB::table('priv8_group_flags')->insert(['group_id' => $groupId] + $values + self::DEFAULTS + ['created_at' => $now, 'updated_at' => $now]);
        }
    }

    /** @return list<int> 一覧に出さないグループ */
    public static function unlistedIds(): array
    {
        try {
            return DB::table('priv8_group_flags')->where('unlisted', true)->pluck('group_id')->map(fn ($id) => (int) $id)->all();
        } catch (QueryException) {
            return [];
        }
    }
}
