<?php

namespace App\Features\Priv8Flow;

use App\Database\StoredTime;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Priv8Kit\KitSources;
use App\LinkCard\InternalCardTarget;
use App\Models\Group;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * priv8: イベント（時間の枠の1回）に、チケット・会場のマップ・アンケート・あとの Stock をまとめる（flow-event-things、2026-12-25。
 * 設定 PRIV8_FLOW_EVENT_THINGS）。
 *
 * - 物は、枠ではなく回に付ける（毎週の枠なら、その週の分だけ）。枠を消しても、残した巻（SlotVolumes）には残る
 * - 足す・外すのはグループの管理者。終わったあとの Stock だけは、書き込める人ならだれでも足せる
 * - 終わった回には、その時間の会話にリンクが貼られた物も添える（保存しない。priv8_kit_refs から毎回引く）
 * - 見せるのは、見る人が見られる物だけ（KitSource のカード）。見られない物は、数も出さない
 */
final class SlotThings
{
    /** 1 回に付けられる数 */
    public const MAX = 8;

    /** 会話に貼られた物を添える数 */
    public const TALKED = 6;

    /** 「次」に出す先の日数。チケットや出欠は何週間も前から動くので、くり返さない枠はここまで先を出す */
    public const FUTURE_DAYS = 365;

    public static function enabled(): bool
    {
        return FlowSlots::enabled() && (bool) config('priv8.kit_fusion') && (bool) config('priv8.flow_event_things');
    }

    /**
     * $after より後に始まる、くり返さない回
     *
     * @param  list<array<string, mixed>>  $slots  FlowSlots::withOverrides() を通したもの
     * @return list<array<string, mixed>>
     */
    public static function farAhead(array $slots, CarbonImmutable $after, CarbonImmutable $now): array
    {
        $once = array_values(array_filter($slots, fn (array $s): bool => $s['recurrence'] === 'none'));

        return array_values(array_filter(
            FlowSlots::occurrences($once, $after, $now->addDays(self::FUTURE_DAYS)),
            fn (array $o): bool => CarbonImmutable::parse($o['startsAt'])->greaterThan($after),
        ));
    }

    /**
     * 回に、物（things）と、終わった回なら会話に貼られた物（talked）・Stock を足せるか（canWriteUp）を添える。
     * $recent = false は、遡って読んだ古い巻（SlotVolumes::between）。見るだけで、足し外しはしない
     *
     * @param  list<array<string, mixed>>  $occurrences
     * @return list<array<string, mixed>>
     */
    public static function attach(Group $group, Member $viewer, array $occurrences, CarbonImmutable $now, bool $canManage, bool $recent = true): array
    {
        if ($occurrences === []) {
            return [];
        }
        $rows = DB::table('priv8_flow_slot_things')->where('group_id', $group->getKey())
            ->whereIn('slot_id', array_values(array_unique(array_column($occurrences, 'slotId'))))
            ->orderBy('id')->get()
            ->groupBy(fn (object $r): string => self::key((int) $r->slot_id, $r->scheduled_at));
        $ended = array_filter($occurrences, fn (array $o): bool => CarbonImmutable::parse($o['endsAt'])->lessThanOrEqualTo($now));
        $talk = self::talkedDuring($group, $ended);

        // カードは種類ごとにまとめて引く
        $wanted = [];
        foreach ([...$rows->flatten(1)->map(fn (object $r): array => [$r->kind, (int) $r->target_id]), ...array_merge(...array_values($talk) ?: [[]])] as [$kind, $id]) {
            $wanted[$kind][$id] = $id;
        }
        $cards = [];
        foreach (KitSources::enabled() as $kind => $source) {
            $cards[$kind] = isset($wanted[$kind]) ? $source->cards($viewer, array_values($wanted[$kind])) : [];
        }
        $canPost = GroupTalkAccess::canPost($group, $viewer);

        return array_map(function (array $o) use ($rows, $talk, $cards, $canPost, $canManage, $viewer, $now, $recent): array {
            $key = self::key($o['slotId'], $o['scheduledAt']);
            $things = $taken = [];
            foreach ($rows->get($key, []) as $row) {
                $taken[$row->kind.'-'.$row->target_id] = true;
                $card = $cards[$row->kind][(int) $row->target_id] ?? null;
                if ($card !== null) {
                    $things[] = ['id' => (int) $row->id, 'card' => $card->toArray(), 'canRemove' => $recent && ($canManage || (int) $row->member_id === (int) $viewer->getKey())];
                }
            }
            $talked = [];
            foreach ($talk[$key] ?? [] as [$kind, $id]) {
                $card = isset($taken["$kind-$id"]) ? null : ($cards[$kind][$id] ?? null);
                if ($card !== null && count($talked) < self::TALKED) {
                    $talked[] = $card->toArray();
                }
            }

            return $o + [
                'things' => $things,
                'talked' => $talked,
                'canWriteUp' => $recent && $canPost && (bool) config('priv8.stock') && CarbonImmutable::parse($o['endsAt'])->lessThanOrEqualTo($now)
                    && ! in_array('stock', array_column(array_column($things, 'card'), 'kind'), true),
            ];
        }, $occurrences);
    }

    /**
     * その回に物を足す。足せなければ、わけを返す
     *
     * @param  array<string, mixed>  $occurrence
     */
    public static function add(Group $group, Member $member, array $occurrence, string $href, bool $canManage, CarbonImmutable $now): ?string
    {
        $sources = KitSources::enabled();
        $target = KitSources::targetOf($href, $sources);
        $card = $target === null ? null : ($sources[$target[0]]->cards($member, [$target[1]])[$target[1]] ?? null);
        if ($card === null) {
            return '見つかりませんでした';
        }
        $writeUp = $card->kind === 'stock' && GroupTalkAccess::canPost($group, $member) && CarbonImmutable::parse($occurrence['endsAt'])->lessThanOrEqualTo($now);
        if (! $canManage && ! $writeUp) {
            return '足せるのは、グループの管理者だけです';
        }
        if ($card->status === 'draft') {
            return 'まだ下書きです。公開してから足してください';
        }
        if ($card->group !== null && (int) $card->group->id !== (int) $group->getKey()) {
            return "「{$card->group->name}」のメンバーだけが見られるので、ここには足せません";
        }
        $where = ['slot_id' => $occurrence['slotId'], 'scheduled_at' => self::stored($occurrence['scheduledAt'])];
        if (DB::table('priv8_flow_slot_things')->where($where)->count() >= self::MAX) {
            return '1 回に足せるのは '.self::MAX.' 個までです';
        }
        DB::table('priv8_flow_slot_things')->insertOrIgnore($where + [
            'group_id' => $group->getKey(), 'kind' => $card->kind, 'target_id' => $card->id,
            'member_id' => $member->getKey(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    public static function remove(Group $group, Member $member, int $id, bool $canManage): void
    {
        DB::table('priv8_flow_slot_things')->where('group_id', $group->getKey())->where('id', $id)
            ->when(! $canManage, fn ($q) => $q->where('member_id', $member->getKey()))
            ->delete();
    }

    /** 枠の開始を動かしたら、まだ終わっていない回の物も一緒に動かす（終わった回は、先に SlotVolumes::keep が残している） */
    public static function moved(int $slot, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $shift = $to->getTimestamp() - $from->getTimestamp();
        if ($shift === 0) {
            return;
        }
        // ずらす向きの先から順に書き、隣の回の物と重ならないようにする
        $rows = self::unkept($slot)->orderBy('scheduled_at', $shift > 0 ? 'desc' : 'asc')->get(['id', 'scheduled_at']);
        foreach ($rows as $row) {
            DB::table('priv8_flow_slot_things')->where('id', $row->id)
                ->update(['scheduled_at' => self::stored(StoredTime::parse($row->scheduled_at)->addSeconds($shift))]);
        }
    }

    /** 枠を消したら、残した巻の無い回の物も消す */
    public static function forget(int $slot): void
    {
        self::unkept($slot)->delete();
    }

    private static function unkept(int $slot): Builder
    {
        return DB::table('priv8_flow_slot_things')->where('slot_id', $slot)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('priv8_flow_slot_volumes')
                ->whereColumn('priv8_flow_slot_volumes.slot_id', 'priv8_flow_slot_things.slot_id')
                ->whereColumn('priv8_flow_slot_volumes.scheduled_at', 'priv8_flow_slot_things.scheduled_at'));
    }

    /**
     * 終わった回の間の会話に、リンクが貼られた物（貼られた順）
     *
     * @param  array<int, array<string, mixed>>  $occurrences
     * @return array<string, list<array{0: string, 1: int}>>
     */
    private static function talkedDuring(Group $group, array $occurrences): array
    {
        if ($occurrences === []) {
            return [];
        }
        $starts = array_map(fn (array $o): CarbonImmutable => CarbonImmutable::parse($o['startsAt']), $occurrences);
        $ends = array_map(fn (array $o): CarbonImmutable => CarbonImmutable::parse($o['endsAt']), $occurrences);
        $refs = DB::table('priv8_kit_refs')
            ->join('group_messages', 'group_messages.id', '=', 'priv8_kit_refs.source_id')
            ->where('priv8_kit_refs.source_kind', InternalCardTarget::TalkMessage->value)
            ->where('group_messages.group_id', $group->getKey())
            ->where('group_messages.created_at', '>=', self::stored(min($starts)))
            ->where('group_messages.created_at', '<', self::stored(max($ends)))
            ->orderBy('group_messages.created_at')->orderBy('group_messages.id')->orderBy('priv8_kit_refs.id')
            ->limit(1000)
            ->get(['priv8_kit_refs.target_kind', 'priv8_kit_refs.target_id', 'group_messages.created_at'])
            ->map(fn (object $r): array => [StoredTime::parse($r->created_at), [(string) $r->target_kind, (int) $r->target_id]]);

        $out = [];
        foreach ($occurrences as $i => $o) {
            $out[self::key($o['slotId'], $o['scheduledAt'])] = $refs
                ->filter(fn (array $r): bool => $r[0]->greaterThanOrEqualTo($starts[$i]) && $r[0]->lessThan($ends[$i]))
                ->map(fn (array $r): array => $r[1])->unique(fn (array $t): string => $t[0].'-'.$t[1])->values()->all();
        }

        return $out;
    }

    private static function key(int $slot, string $scheduled): string
    {
        return $slot.'@'.StoredTime::parse($scheduled)->getTimestamp();
    }

    private static function stored(CarbonImmutable|string $at): string
    {
        return StoredTime::format(CarbonImmutable::parse($at));
    }
}
