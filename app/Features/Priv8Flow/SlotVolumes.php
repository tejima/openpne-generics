<?php

namespace App\Features\Priv8Flow;

use App\Database\StoredTime;
use App\Models\Group;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 終わった時間の枠を、1巻ずつ残す（flow-slot-archive、2026-12-24）。
 * 予定（priv8_flow_slots）から計算できるのは今の予定の形だけなので、直す・消す・絵を替える前と、毎朝の
 * priv8:flow-keep-volumes で、終わった回を priv8_flow_slot_volumes に写しておく。書き込みそのものは写さない。
 * 画面に使うのは、背景色と締めのカードを出す設定（SlotClosings::enabled()）がオンのときだけ。残すのは時間の枠がオンならいつも。
 */
final class SlotVolumes
{
    /** 一度に返す巻の数の上限（画面が聞くのは、読み込んだ200件の書き込みに掛かる分だけ） */
    public const PER_READ = 300;

    /** 書き込みの無かった巻を表に残しておく日数。画面には出ない（SlotSilence） */
    public const SILENT_DAYS = 2;

    /** その枠の、まだ残していない終わった回を残す */
    public static function keep(object $slot, CarbonImmutable $now): void
    {
        if ($slot->trial) {
            return;
        }
        $from = $slot->kept_until !== null
            ? StoredTime::parse($slot->kept_until)
            : StoredTime::parse($slot->created_at)->subDays(FlowSlots::PAST_DAYS);
        DB::transaction(function () use ($slot, $from, $now): void {
            // 延長した回は予定の終わりより後に終わるので、少し前から計算して、実際の終わりで選ぶ
            foreach (FlowSlots::ofSlot($slot, $from->subDays(FlowSlots::EXTEND_DAYS + 1), $now) as $o) {
                $end = CarbonImmutable::parse($o['endsAt']);
                if ($end->greaterThan($now) || $end->lessThan($from)) {
                    continue;
                }
                DB::table('priv8_flow_slot_volumes')->insertOrIgnore([
                    'group_id' => $slot->group_id,
                    'slot_id' => $slot->id,
                    'scheduled_at' => self::stored($o['scheduledAt']),
                    'title' => $slot->title,
                    'starts_at' => self::stored($o['startsAt']),
                    'ends_at' => self::stored($o['endsAt']),
                    'art' => $slot->art,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            DB::table('priv8_flow_slots')->where('id', $slot->id)->update(['kept_until' => self::stored($now)]);
        });
    }

    /** 全部の枠の終わった回を残し、書き込みの無かった古い巻は片付ける。残っている巻の数を返す */
    public static function keepAll(CarbonImmutable $now): int
    {
        DB::table('priv8_flow_slots')->orderBy('id')->each(fn (object $slot) => self::keep($slot, $now));
        self::dropSilent(fn (Builder $q) => $q->where('ends_at', '<', self::stored($now->subDays(self::SILENT_DAYS))));

        return DB::table('priv8_flow_slot_volumes')->count();
    }

    /** 枠を消すとき: 書き込みのあった回は残し、無かった回は枠と一緒に消す */
    public static function release(object $slot, CarbonImmutable $now): void
    {
        self::keep($slot, $now);
        self::dropSilent(fn (Builder $q) => $q->where('slot_id', $slot->id));
    }

    /**
     * 計算した回のうち、もう残した分を、残した巻に置き換える（開始の順）
     *
     * @param  list<array<string, mixed>>  $computed  $from 以後に掛かる回
     * @return list<array<string, mixed>>
     */
    public static function replace(Group $group, array $computed, CarbonImmutable $from): array
    {
        $kept = DB::table('priv8_flow_slot_volumes')
            ->where('group_id', $group->getKey())
            // 1回は最長で1日、延長してもあと1日（FlowSlots::EXTEND_DAYS）なので、索引の効く開始で絞ってから終わりを見る
            ->where('starts_at', '>=', self::stored($from->subDays(2)))
            ->where('ends_at', '>=', self::stored($from))
            ->get();
        $until = DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->whereNotNull('kept_until')->pluck('kept_until', 'id')
            ->map(fn (string $at) => StoredTime::parse($at));
        $known = $kept->mapWithKeys(fn (object $v) => [$v->slot_id.'@'.StoredTime::parse($v->scheduled_at)->getTimestamp() => true]);
        $fresh = array_filter($computed, function (array $o) use ($until, $known): bool {
            $limit = $until->get($o['slotId']);

            return ! $known->has($o['slotId'].'@'.CarbonImmutable::parse($o['scheduledAt'])->getTimestamp())
                && ($limit === null || CarbonImmutable::parse($o['endsAt'])->greaterThan($limit));
        });

        return self::inOrder([...$kept->map(self::occurrence(...))->all(), ...$fresh]);
    }

    /** @return list<array<string, mixed>> $from 以後、$to より前に始まった、書き込みのあった巻 */
    public static function between(Group $group, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return self::inOrder(DB::table('priv8_flow_slot_volumes')
            ->where('group_id', $group->getKey())
            ->where('starts_at', '>=', self::stored($from))
            ->where('starts_at', '<', self::stored($to))
            ->whereExists(SlotSilence::said(...))
            ->orderByDesc('starts_at')->limit(self::PER_READ)
            ->get()->map(fn (object $v) => self::occurrence($v) + ['spoken' => true])->all());
    }

    /** その絵の画像を、残した巻がまだ使っているか */
    public static function uses(?string $art): bool
    {
        return $art !== null && DB::table('priv8_flow_slot_volumes')->where('art', $art)->exists();
    }

    /** @return array<string, mixed> FlowSlots::occurrences() と同じ形 */
    private static function occurrence(object $v): array
    {
        return [
            'slotId' => (int) $v->slot_id,
            'title' => (string) $v->title,
            'startsAt' => StoredTime::parse($v->starts_at)->toIso8601String(),
            'endsAt' => StoredTime::parse($v->ends_at)->toIso8601String(),
            'scheduledAt' => StoredTime::parse($v->scheduled_at)->toIso8601String(),
            'artUrl' => SlotArt::storedPath($v->art) === null
                ? SlotArt::url($v->art, (int) $v->group_id, (int) $v->slot_id)
                : '/flow/'.$v->group_id.'/slots/volumes/'.$v->id.'/art',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $occurrences
     * @return list<array<string, mixed>>
     */
    private static function inOrder(array $occurrences): array
    {
        usort($occurrences, fn (array $a, array $b) => CarbonImmutable::parse($a['startsAt']) <=> CarbonImmutable::parse($b['startsAt']) ?: $a['slotId'] <=> $b['slotId']);

        return $occurrences;
    }

    /** @param  callable(Builder): Builder  $which */
    private static function dropSilent(callable $which): void
    {
        $which(DB::table('priv8_flow_slot_volumes'))
            ->whereNotExists(SlotSilence::said(...))
            ->delete();
    }

    /** 表に書く時刻は、サイトの時間帯で */
    private static function stored(CarbonImmutable|string $at): string
    {
        return StoredTime::format(CarbonImmutable::parse($at));
    }
}
