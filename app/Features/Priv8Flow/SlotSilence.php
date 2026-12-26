<?php

namespace App\Features\Priv8Flow;

use App\Models\Group;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 誰も発言しないまま終わった回は、Flow に跡を残さない（flow-slot-silent、2026-12-25）。
 * 開始の線・バナー・背景色・終わりのどれも出さないよう、回そのものを渡さない。続いている回・これからの回・予定は変えない。
 * 毎回いまの書き込みから決めるので、あとで書き込みが全部消された回も出なくなる。
 */
final class SlotSilence
{
    /**
     * 終わった回のうち、書き込みの無かったものを除く。始まった回で書き込みのあったものには spoken を付ける
     *
     * @param  list<array<string, mixed>>  $occurrences
     * @return list<array<string, mixed>>
     */
    public static function drop(Group $group, array $occurrences, CarbonImmutable $now): array
    {
        $tz = (string) config('app.timezone');
        $out = [];
        foreach ($occurrences as $o) {
            $start = CarbonImmutable::parse($o['startsAt']);
            $end = CarbonImmutable::parse($o['endsAt']);
            $spoken = $start->lessThanOrEqualTo($now) && DB::table('group_messages')
                ->where('group_id', $group->getKey())
                ->where('created_at', '>=', $start->setTimezone($tz))
                ->where('created_at', '<', $end->setTimezone($tz))
                ->exists();
            if ($spoken) {
                $out[] = $o + ['spoken' => true];
            } elseif ($end->greaterThan($now)) {
                $out[] = $o;
            }
        }

        return $out;
    }

    /** 残した巻（priv8_flow_slot_volumes）の、その間の書き込み。whereExists・whereNotExists に渡す */
    public static function said(Builder $q): void
    {
        $q->selectRaw('1')->from('group_messages')
            ->whereColumn('group_messages.group_id', 'priv8_flow_slot_volumes.group_id')
            ->whereColumn('group_messages.created_at', '>=', 'priv8_flow_slot_volumes.starts_at')
            ->whereColumn('group_messages.created_at', '<', 'priv8_flow_slot_volumes.ends_at');
    }
}
