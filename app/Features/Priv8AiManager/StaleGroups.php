<?php

namespace App\Features\Priv8AiManager;

use App\Database\StoredTime;
use App\Models\Group;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * priv8: しばらく動いていないグループ（2026-12-23「整理の提案。提案だけで、消さない」）。動きとは、グループができた・
 * 誰かが入った・トピック（コメントで bumped_at が進む）・イベント・トーク（Flow）の書き込み。全員が入る固定のグループは除く。
 */
class StaleGroups
{
    /** @return list<array{id: int, name: string, members: int, last_activity_at: string}> 最後の動きが古い順 */
    public static function find(int $days): array
    {
        $since = CarbonImmutable::now()->subDays($days);
        $sources = [
            DB::table('group_members')->selectRaw('group_id, MAX(created_at) AS at')->groupBy('group_id')->pluck('at', 'group_id'),
            DB::table('group_topics')->selectRaw('group_id, MAX(bumped_at) AS at')->groupBy('group_id')->pluck('at', 'group_id'),
            DB::table('group_events')->selectRaw('group_id, MAX(bumped_at) AS at')->groupBy('group_id')->pluck('at', 'group_id'),
            DB::table('group_messages')->selectRaw('group_id, MAX(created_at) AS at')->groupBy('group_id')->pluck('at', 'group_id'),
        ];
        $counts = DB::table('group_members')->selectRaw('group_id, COUNT(*) AS n')->groupBy('group_id')->pluck('n', 'group_id');

        $rows = [];
        foreach (Group::query()->where('is_default', false)->orderBy('id')->get(['id', 'name', 'created_at']) as $group) {
            $at = CarbonImmutable::parse($group->created_at);
            foreach ($sources as $source) {
                if (($value = $source[$group->id] ?? null) !== null && ($t = StoredTime::parse($value))->greaterThan($at)) {
                    $at = $t;
                }
            }
            if ($at->lessThan($since)) {
                $rows[] = ['id' => (int) $group->id, 'name' => $group->name, 'members' => (int) ($counts[$group->id] ?? 0),
                    'last_activity_at' => $at->toDateString()];
            }
        }
        usort($rows, fn ($a, $b) => strcmp($a['last_activity_at'], $b['last_activity_at']) ?: $a['id'] <=> $b['id']);

        return $rows;
    }
}
