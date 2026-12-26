<?php

namespace App\Features\Priv8Flow;

use App\Features\Group\GroupMembership;
use App\Models\Group;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 当番の前日の催促（flow-shifts）。毎時、24〜25 時間後に始まる当番の回を見て、
 * 確定した人へ「明日の当番」、足りない回は世話役（空きならグループの管理者）へ。同じ回・同じ人・同じ種類は一度だけ。
 */
class FlowShiftReminders
{
    public static function run(CarbonImmutable $now): int
    {
        if (! FlowShifts::enabled()) {
            return 0;
        }
        $sent = 0;
        $from = $now->addHours(24);
        $to = $now->addHours(25);
        $w = FlowShifts::words();
        $groups = DB::table('priv8_flow_slots')->whereNotNull('rota_id')->distinct()->pluck('group_id');
        foreach (Group::query()->whereIn('id', $groups)->get() as $group) {
            $rows = DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->orderBy('id')->get();
            $shiftSlots = $rows->filter(fn ($s) => $s->rota_id !== null)->keyBy('id');
            $occurrences = FlowSlots::occurrences(FlowSlots::withOverrides($rows->map(fn ($s) => FlowSlots::row($s))->all()), $from, $to);
            foreach ($occurrences as $o) {
                $start = CarbonImmutable::parse($o['startsAt']);
                if (! $shiftSlots->has($o['slotId']) || $start->lessThan($from) || $start->greaterThanOrEqualTo($to)) {
                    continue;
                }
                $slot = $shiftSlots[$o['slotId']];
                $scheduled = CarbonImmutable::parse($o['scheduledAt']);
                $at = FlowShifts::at($scheduled);
                $local = $start->setTimezone((string) config('app.timezone'));
                $when = $local->format('n/j H:i');
                $confirmed = DB::table('priv8_flow_shift_signups')->where(['slot_id' => $slot->id, 'occurrence_start' => $at, 'status' => FlowShifts::CONFIRMED])->pluck('member_id');
                foreach ($confirmed as $memberId) {
                    $sent += self::once($group, (int) $memberId, $slot, $at, 'confirmed', "明日 {$when} は「{$slot->title}」の{$w['shift']}です。");
                }
                $short = max(0, (int) ($slot->min_people ?? 0) - $confirmed->count());
                if ($short > 0) {
                    $steward = DB::table('priv8_flow_rotas')->where('id', $slot->rota_id)->value('steward_member_id');
                    $to_ = $steward !== null ? [(int) $steward] : self::admins($group);
                    foreach ($to_ as $memberId) {
                        $sent += self::once($group, $memberId, $slot, $at, 'short', "明日 {$when} の「{$slot->title}」の{$w['shift']}が、あと{$short}人足りません。");
                    }
                }
            }
        }

        return $sent;
    }

    private static function once(Group $group, int $memberId, object $slot, string $at, string $kind, string $text): int
    {
        $member = Member::query()->find($memberId);
        if ($member === null) {
            return 0;
        }
        $inserted = DB::table('priv8_flow_shift_reminders')->insertOrIgnore([
            'slot_id' => $slot->id, 'occurrence_start' => $at, 'member_id' => $memberId, 'kind' => $kind, 'created_at' => now(),
        ]);
        if ($inserted === 0) {
            return 0;
        }
        $member->notify(new FlowShiftNotice((int) $group->getKey(), $text));

        return 1;
    }

    /** @return list<int> */
    private static function admins(Group $group): array
    {
        return $group->members()->pluck('member_id')
            ->filter(fn ($id) => ($m = Member::query()->find($id)) !== null && GroupMembership::canManage($group, $m))
            ->map(fn ($id) => (int) $id)->values()->all();
    }
}
