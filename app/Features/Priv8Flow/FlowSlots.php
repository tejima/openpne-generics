<?php

namespace App\Features\Priv8Flow;

use App\Database\StoredTime;
use App\Models\Group;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * priv8: Flow の時間の枠（flow-time-slots-proto、2026-12-24、試作）。
 * グループの予定を、決めた期間に起きる回（開始・終わり）に開く。毎週のものは1週ずつ足す。
 * 画面は次の1件を上の帯に出し、過ぎた回の開始・終わりを線としてタイムラインに挟む。
 */
class FlowSlots
{
    /** 過去は2週間分、未来は8日分（毎週の次の回が必ず入る）を返す */
    public const PAST_DAYS = 14;

    public const FUTURE_DAYS = 8;

    /** 延長した回も、忘れられたままにしない。予定の終わりからこの日数で終わる */
    public const EXTEND_DAYS = 1;

    /** くり返し: しない・毎日・毎週（1回の間隔の日数） */
    public const REPEATS = ['none' => 0, 'daily' => 1, 'weekly' => 7];

    /** 設定（PRIV8_FLOW_TIME_SLOTS）がオンのときだけ、帯も線も道も出す */
    public static function enabled(): bool
    {
        return (bool) config('priv8.flow_time_slots');
    }

    /** @return list<array{id: int, title: string, startsAt: string, endsAt: string, recurrence: string}> */
    public static function slots(Group $group): array
    {
        return DB::table('priv8_flow_slots')
            ->where('group_id', $group->getKey())
            ->orderBy('starts_at')->orderBy('id')
            ->get()
            ->map(fn ($s) => self::row($s))
            ->all();
    }

    /**
     * $from〜$to に掛かる回（終わりが $from 以後で、開始が $to 以前）を開始の順に。
     *
     * @param  list<array{id: int, title: string, startsAt: string, endsAt: string, recurrence: string}>  $slots
     * @return list<array{slotId: int, title: string, startsAt: string, endsAt: string}>
     */
    public static function occurrences(array $slots, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        foreach ($slots as $slot) {
            $start = CarbonImmutable::parse($slot['startsAt']);
            $end = CarbonImmutable::parse($slot['endsAt']);
            $step = self::REPEATS[$slot['recurrence']] ?? 0;
            if ($end->lessThanOrEqualTo($start)) {
                continue;
            }
            if ($step > 0 && $end->lessThan($from)) {
                // 終わりが $from に届く最初の回まで進める（回の数は切り上げ）
                $times = (int) ceil($end->diffInSeconds($from) / ($step * 86400));
                $start = $start->addDays($step * $times);
                $end = $end->addDays($step * $times);
            }
            while ($start->lessThanOrEqualTo($to)) {
                if ($end->greaterThanOrEqualTo($from)) {
                    // その回だけの変更（早始まり・早切り上げ、flow-slot-event-controls）。scheduledAt は予定どおりの開始（どの回かの目印）
                    $override = $slot['overrides'][$start->getTimestamp()] ?? null;
                    $out[] = [
                        'slotId' => $slot['id'],
                        'title' => $slot['title'],
                        'startsAt' => ($override['startsAt'] ?? $start)->toIso8601String(),
                        'endsAt' => ($override['endsAt'] ?? $end)->toIso8601String(),
                        'scheduledAt' => $start->toIso8601String(),
                        'artUrl' => $slot['artUrl'] ?? null,
                    ] + self::openEnd($override, $end, $slot['ask'] ?? 0);
                }
                if ($step === 0) {
                    break;
                }
                $start = $start->addDays($step);
                $end = $end->addDays($step);
            }
        }
        usort($out, fn ($a, $b) => strcmp($a['startsAt'], $b['startsAt']) ?: $a['slotId'] <=> $b['slotId']);

        return self::closeOpenEnds($out);
    }

    /**
     * 予定の終わりで終わらない回（flow-slot-ask-end）に添えるもの: 予定の終わり（聞き始める時刻）と、延長したか
     *
     * @param  array{startsAt: CarbonImmutable, endsAt: CarbonImmutable, answer: string|null}|null  $override
     * @return array{plannedEnd?: string, extended?: bool}
     */
    private static function openEnd(?array $override, CarbonImmutable $end, int $ask): array
    {
        if ($ask <= 0 || ($override !== null && ($override['answer'] === 'end' || ! $override['endsAt']->equalTo($end)))) {
            return [];
        }

        return ['plannedEnd' => $end->toIso8601String(), 'extended' => ($override['answer'] ?? null) === 'extend'];
    }

    /**
     * 予定の終わりで終わらない回の、いまのところの終わり。答えが無ければ聞き始めから決めた分だけ待ち、延長したら手で終えるまで
     * （長くても EXTEND_DAYS）。どちらも、次の回が始まったらそこで終わる
     *
     * @param  list<array<string, mixed>>  $occurrences  開始の順
     * @return list<array<string, mixed>>
     */
    private static function closeOpenEnds(array $occurrences): array
    {
        foreach ($occurrences as $i => $o) {
            if (! isset($o['plannedEnd'])) {
                continue;
            }
            $planned = CarbonImmutable::parse($o['plannedEnd']);
            $end = $o['extended'] ? $planned->addDays(self::EXTEND_DAYS) : $planned->addMinutes(self::askMinutes());
            foreach (array_slice($occurrences, $i + 1) as $later) {
                $start = CarbonImmutable::parse($later['startsAt']);
                if ($start->greaterThan(CarbonImmutable::parse($o['startsAt']))) {
                    $end = $end->min($planned->max($start));
                    break;
                }
            }
            $occurrences[$i]['endsAt'] = $end->toIso8601String();
        }

        return $occurrences;
    }

    /** 予定の終わりに「終わりますか？」と聞いて待つ分。0 なら聞かない（既定） */
    public static function askMinutes(): int
    {
        return (int) config('priv8.flow_slot_ask_end');
    }

    /**
     * 回ごとの変更を、予定どおりの開始（UNIX 秒）で引けるように添える
     *
     * @param  list<array<string, mixed>>  $slots
     * @return list<array<string, mixed>>
     */
    public static function withOverrides(array $slots): array
    {
        $rows = DB::table('priv8_flow_slot_overrides')->whereIn('slot_id', array_column($slots, 'id'))->orderBy('id')->get();
        $by = [];
        foreach ($rows as $r) {
            $by[(int) $r->slot_id][StoredTime::parse($r->occurrence_start)->getTimestamp()] = [
                'startsAt' => StoredTime::parse($r->starts_at),
                'endsAt' => StoredTime::parse($r->ends_at),
                'answer' => $r->answer,
            ];
        }

        return array_map(fn (array $s) => $s + ['overrides' => $by[$s['id']] ?? [], 'ask' => self::askMinutes()], $slots);
    }

    /**
     * その回（予定どおりの開始 $scheduled）を、いま始める・いま終える（flow-slot-event-controls）。
     * 始めるのは、まだ始まっていない回だけ。終えるのは、いま続いている回だけ。延長する（extend）のは、
     * 「終わりますか？」と聞いている間だけ（flow-slot-ask-end）。できなければ false
     */
    public static function shift(object $slot, CarbonImmutable $scheduled, string $what, CarbonImmutable $now, ?int $memberId): bool
    {
        $occurrence = null;
        foreach (self::ofSlot($slot, $scheduled->subDay(), $scheduled->addDays(2)) as $o) {
            if (CarbonImmutable::parse($o['scheduledAt'])->equalTo($scheduled)) {
                $occurrence = $o;
            }
        }
        if ($occurrence === null) {
            return false;
        }
        $start = CarbonImmutable::parse($occurrence['startsAt']);
        $end = CarbonImmutable::parse($occurrence['endsAt']);
        // まだ答えていない回は、待つ分を足す前の予定の終わりで書く
        $planned = isset($occurrence['plannedEnd']) ? CarbonImmutable::parse($occurrence['plannedEnd']) : $end;
        $answer = [];
        if ($what === 'start') {
            if (! $now->lessThan($start)) {
                return false;
            }
            $start = $now;
            $end = $planned;
        } elseif ($what === 'extend') {
            if (! isset($occurrence['plannedEnd']) || $occurrence['extended'] || $now->lessThan($planned) || ! $now->lessThan($end)) {
                return false;
            }
            $end = $planned;
            $answer = ['answer' => 'extend'];
        } else {
            if ($now->lessThan($start) || ! $now->lessThan($end)) {
                return false;
            }
            $end = $now;
            $answer = ['answer' => 'end'];
        }
        $tz = (string) config('app.timezone');
        DB::table('priv8_flow_slot_overrides')->updateOrInsert(
            ['slot_id' => $slot->id, 'occurrence_start' => StoredTime::format($scheduled)],
            ['starts_at' => $start->setTimezone($tz), 'ends_at' => $end->setTimezone($tz), 'member_id' => $memberId, 'updated_at' => now(), 'created_at' => now()] + $answer,
        );

        return true;
    }

    /**
     * その枠の回だけ。終わりは同じグループの次の回にも左右されるので（closeOpenEnds）、ほかの枠も入れて計算してから絞る
     *
     * @return list<array<string, mixed>>
     */
    public static function ofSlot(object $slot, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('priv8_flow_slots')->where('group_id', $slot->group_id)->orderBy('id')->get()->map(fn ($s) => self::row($s))->all();

        return array_values(array_filter(
            self::occurrences(self::withOverrides($rows), $from, $to),
            fn (array $o) => $o['slotId'] === (int) $slot->id,
        ));
    }

    /** 予定の終わりを過ぎて続いている回（聞いている間・延長中）を、いま終える。枠を直す・消す前に */
    public static function settle(object $slot, CarbonImmutable $now, ?int $memberId): void
    {
        foreach (self::ofSlot($slot, $now->subDays(self::EXTEND_DAYS + 1), $now) as $o) {
            if (isset($o['plannedEnd']) && CarbonImmutable::parse($o['plannedEnd'])->lessThanOrEqualTo($now) && CarbonImmutable::parse($o['endsAt'])->greaterThan($now)) {
                self::shift($slot, CarbonImmutable::parse($o['scheduledAt']), 'end', $now, $memberId);
            }
        }
    }

    /** @return array<string, mixed> 表の1行を slots() と同じ形に */
    public static function row(object $s): array
    {
        return [
            'id' => (int) $s->id,
            'title' => (string) $s->title,
            'startsAt' => StoredTime::parse($s->starts_at)->toIso8601String(),
            'endsAt' => StoredTime::parse($s->ends_at)->toIso8601String(),
            'recurrence' => array_key_exists((string) $s->recurrence, self::REPEATS) ? (string) $s->recurrence : 'none',
            'artSource' => SlotArt::split($s->art ?? null)[0],
            'artUrl' => SlotArt::url($s->art ?? null, (int) $s->group_id, (int) $s->id),
        ] + (FlowShifts::enabled() ? [
            // 当番（flow-shifts）。オフなら足さない（答えを今と同じに保つ）
            'rotaId' => isset($s->rota_id) ? (int) $s->rota_id : null,
            'minPeople' => isset($s->min_people) ? (int) $s->min_people : null,
            'maxPeople' => isset($s->max_people) ? (int) $s->max_people : null,
        ] : []);
    }

    /**
     * いまの前後に掛かる回。終わった回は、残した巻（SlotVolumes）があればそちらを使う
     *
     * @param  list<array<string, mixed>>  $slots  withOverrides() を通したもの
     * @return list<array<string, mixed>>
     */
    public static function around(Group $group, array $slots, CarbonImmutable $now, CarbonImmutable $to): array
    {
        $from = $now->subDays(self::PAST_DAYS);
        $computed = self::occurrences($slots, $from, $to);

        return SlotSilence::drop($group, SlotClosings::enabled() ? SlotVolumes::replace($group, $computed, $from) : $computed, $now);
    }

    /** 画面に渡すもの。時刻の判定は画面の時計で行う（now で画面との時計のずれを直す） */
    public static function state(Group $group, CarbonImmutable $now): array
    {
        $slots = self::withOverrides(self::slots($group));
        $soon = $now->addDays(self::FUTURE_DAYS);

        return [
            'now' => $now->toIso8601String(),
            'slots' => array_map(fn (array $s) => array_diff_key($s, ['overrides' => true, 'ask' => true]), $slots),
            // 選べる同梱の絵と、挿絵のサーバーが使えるか
            'arts' => array_map(fn (string $key, string $label) => ['key' => $key, 'label' => $label, 'url' => '/priv8/slot-art/'.$key.'.svg'], array_keys(SlotArt::BUNDLED), SlotArt::BUNDLED),
            // 枠の間の背景色と締めのカードを出すか（flow-slot-scroll）
            'scroll' => SlotClosings::enabled(),
            'artServer' => SlotArt::serverUrl() !== null,
        ] + (FlowShifts::enabled() ? ['shifts' => true] : []) + [
            'occurrences' => [...self::around($group, $slots, $now, $soon), ...(SlotThings::enabled() ? SlotThings::farAhead($slots, $soon, $now) : [])],
        ];
    }
}
