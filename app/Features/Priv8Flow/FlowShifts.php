<?php

namespace App\Features\Priv8Flow;

use App\Database\StoredTime;
use App\Features\Group\GroupMembership;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Priv8Audit\Audit;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Group;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8: 当番（flow-shifts）。役目（rota）・時間の枠に付けた役目と人数・申し込み（signup）。
 * Humans・Realities（AGPL）の考え方だけを借りて独自に書いたもの。コードは写していない。
 *
 * 状態は決めた動きだけ: 申し込み中→確定／断られた、確定→辞退／来なかった。申し込み中の取り消しは行を消す。
 */
class FlowShifts
{
    public const PENDING = 'pending';

    public const CONFIRMED = 'confirmed';

    public const DECLINED = 'declined';

    public const NO_SHOW = 'no_show';

    public const REFUSED = 'refused';

    /** 動き → [前の状態, 後の状態] */
    public const MOVES = [
        'confirm' => [self::PENDING, self::CONFIRMED],
        'refuse' => [self::PENDING, self::REFUSED],
        'decline' => [self::CONFIRMED, self::DECLINED],
        'no_show' => [self::CONFIRMED, self::NO_SHOW],
    ];

    public const PHASES = ['build', 'event', 'strike'];

    public const WEIGHTS = [1, 3, 6];

    /** 一覧に出す先の日数（時間の枠の帯と同じ 8 日） */
    public const AHEAD_DAYS = 8;

    /** 終わった回も、来なかったを付けられるよう 1 日は一覧に残す */
    public const BEHIND_DAYS = 1;

    public static function enabled(): bool
    {
        return FlowSlots::enabled() && (bool) config('priv8.flow_shifts');
    }

    /** @return array{shift: string, rota: string, steward: string} 呼び名（PRIV8_SHIFT_WORDS） */
    public static function words(): array
    {
        $parts = array_map(Str::trim(...), explode(',', (string) config('priv8.shift_words')));
        $fallback = ['当番', '役目', '世話役'];
        $pick = fn (int $i) => ($parts[$i] ?? '') !== '' ? mb_substr($parts[$i], 0, 12) : $fallback[$i];

        return ['shift' => $pick(0), 'rota' => $pick(1), 'steward' => $pick(2)];
    }

    public static function canManage(Group $group, Member $member): bool
    {
        return SiteAdmin::is($member) || GroupMembership::canManage($group, $member);
    }

    /** 申し込みを決められる人: その役目の世話役と、グループの管理者・サイトの管理者 */
    public static function canSteward(Group $group, ?object $rota, Member $member): bool
    {
        return self::canManage($group, $member) || ($rota !== null && (int) $rota->steward_member_id === (int) $member->getKey());
    }

    /** 当番に入れるのはグループのメンバー（公開のチャンネルを読めるだけの人は入れない） */
    public static function canJoin(Group $group, Member $member): bool
    {
        return GroupMembership::isMember($group, $member) && GroupTalkAccess::canView($group, $member);
    }

    /** @return list<array<string, mixed>> */
    public static function rotas(Group $group): array
    {
        $rows = DB::table('priv8_flow_rotas')->where('group_id', $group->getKey())->orderBy('id')->get();
        $names = self::names($rows->pluck('steward_member_id')->filter()->all());

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'title' => (string) $r->title,
            'description' => (string) ($r->description ?? ''),
            'phase' => $r->phase,
            'needsApproval' => (bool) $r->needs_approval,
            'weight' => (int) $r->weight,
            'stewardId' => $r->steward_member_id === null ? null : (int) $r->steward_member_id,
            'stewardName' => $r->steward_member_id === null ? null : ($names[(int) $r->steward_member_id] ?? null),
        ])->all();
    }

    /**
     * 当番の一覧: これから 8 日（と終わって 1 日以内）の、役目の付いた枠の回。足りない数×重みの大きい順、同じなら早い順。終わった回は後ろ
     *
     * @return list<array<string, mixed>>
     */
    public static function board(Group $group, Member $viewer, CarbonImmutable $now): array
    {
        $rows = DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->orderBy('id')->get();
        $shiftSlots = $rows->filter(fn ($s) => $s->rota_id !== null)->keyBy('id');
        if ($shiftSlots->isEmpty()) {
            return [];
        }
        $rotas = DB::table('priv8_flow_rotas')->whereIn('id', $shiftSlots->pluck('rota_id')->unique())->get()->keyBy('id');
        $occurrences = array_values(array_filter(
            FlowSlots::occurrences(FlowSlots::withOverrides($rows->map(fn ($s) => FlowSlots::row($s))->all()), $now->subDays(self::BEHIND_DAYS), $now->addDays(self::AHEAD_DAYS)),
            fn (array $o) => $shiftSlots->has($o['slotId']),
        ));

        $signups = DB::table('priv8_flow_shift_signups')->whereIn('slot_id', $shiftSlots->keys())->orderBy('id')->get()
            ->groupBy(fn ($s) => $s->slot_id.'@'.StoredTime::parse($s->occurrence_start)->getTimestamp());
        $names = self::names($signups->flatten()->pluck('member_id')->unique()->all());

        $out = [];
        foreach ($occurrences as $o) {
            $slot = $shiftSlots[$o['slotId']];
            $rota = $rotas[$slot->rota_id] ?? null;
            $scheduled = CarbonImmutable::parse($o['scheduledAt']);
            $list = $signups[$slot->id.'@'.$scheduled->getTimestamp()] ?? collect();
            $confirmed = $list->where('status', self::CONFIRMED)->count();
            $pending = $list->where('status', self::PENDING)->count();
            $min = (int) ($slot->min_people ?? 0);
            $short = max(0, $min - $confirmed);
            $mine = $list->firstWhere('member_id', $viewer->getKey());
            $ended = CarbonImmutable::parse($o['endsAt'])->lessThanOrEqualTo($now);
            $out[] = [
                'slotId' => (int) $slot->id,
                'scheduledAt' => $o['scheduledAt'],
                'startsAt' => $o['startsAt'],
                'endsAt' => $o['endsAt'],
                'title' => (string) $slot->title,
                'rota' => $rota === null ? null : ['id' => (int) $rota->id, 'title' => (string) $rota->title, 'weight' => (int) $rota->weight, 'needsApproval' => (bool) $rota->needs_approval, 'stewardId' => $rota->steward_member_id === null ? null : (int) $rota->steward_member_id],
                'min' => $min,
                'max' => $slot->max_people === null ? null : (int) $slot->max_people,
                'confirmed' => $confirmed,
                'pending' => $pending,
                'short' => $short,
                'started' => CarbonImmutable::parse($o['startsAt'])->lessThanOrEqualTo($now),
                'ended' => $ended,
                'mine' => $mine?->status,
                'canSteward' => self::canSteward($group, $rota, $viewer),
                'signups' => $list->map(fn ($s) => [
                    'id' => (int) $s->id,
                    'memberId' => (int) $s->member_id,
                    'name' => $names[(int) $s->member_id] ?? '',
                    'status' => (string) $s->status,
                    'assigned' => $s->assigned_by !== null,
                    'reason' => $s->reason,
                ])->values()->all(),
                'score' => $ended ? -1 : $short * max(1, (int) ($rota->weight ?? 1)),
            ];
        }
        usort($out, fn (array $a, array $b) => [$a['ended'], -$a['score'], $a['startsAt']] <=> [$b['ended'], -$b['score'], $b['startsAt']]);

        return $out;
    }

    /** その枠の、予定どおりの開始が $scheduled の回。無ければ null */
    public static function occurrence(object $slot, CarbonImmutable $scheduled): ?array
    {
        foreach (FlowSlots::ofSlot($slot, $scheduled->subDays(2), $scheduled->addDays(2)) as $o) {
            if (CarbonImmutable::parse($o['scheduledAt'])->equalTo($scheduled)) {
                return $o;
            }
        }

        return null;
    }

    /**
     * 手を挙げる（自分）・人を入れる（世話役、$assignedBy あり）。承認の要らない役目と、入れたときはすぐ確定。
     * できなければ理由の言葉（ended・taken・full・not-member）
     */
    public static function signup(object $slot, CarbonImmutable $scheduled, Member $member, Member $actor, bool $assigned, CarbonImmutable $now): ?string
    {
        $o = self::occurrence($slot, $scheduled);
        if ($o === null || CarbonImmutable::parse($o['endsAt'])->lessThanOrEqualTo($now)) {
            return 'ended';
        }
        $group = Group::query()->find($slot->group_id);
        if ($group === null || ! self::canJoin($group, $member)) {
            return 'not-member';
        }
        $key = ['slot_id' => $slot->id, 'occurrence_start' => self::at($scheduled)];

        return DB::transaction(function () use ($slot, $scheduled, $key, $member, $actor, $assigned) {
            // 同じ回への申し込みを数える間は、ほかの申し込みを待たせる
            DB::table('priv8_flow_slots')->where('id', $slot->id)->lockForUpdate()->first();
            if (DB::table('priv8_flow_shift_signups')->where($key)->where('member_id', $member->getKey())->exists()) {
                return 'taken';
            }
            $held = DB::table('priv8_flow_shift_signups')->where($key)->whereIn('status', [self::PENDING, self::CONFIRMED])->count();
            if ($slot->max_people !== null && $held >= (int) $slot->max_people) {
                return 'full';
            }
            $rota = DB::table('priv8_flow_rotas')->where('id', $slot->rota_id)->first();
            $status = ($assigned || ! (bool) ($rota->needs_approval ?? false)) ? self::CONFIRMED : self::PENDING;
            $id = DB::table('priv8_flow_shift_signups')->insertGetId($key + [
                'member_id' => $member->getKey(),
                'status' => $status,
                'assigned_by' => $assigned ? $actor->getKey() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            Audit::record($actor, $assigned ? 'shift.assign' : 'shift.signup', 'shift_signup', $id, (int) $member->getKey(), ['slot' => (int) $slot->id, 'occurrence' => $scheduled->toIso8601String(), 'status' => $status]);

            return null;
        });
    }

    /** 自分の取り消し: 申し込み中は行を消し、確定は辞退にする。ほかの状態は受け付けない */
    public static function withdraw(object $slot, CarbonImmutable $scheduled, Member $member, CarbonImmutable $now): bool
    {
        $row = DB::table('priv8_flow_shift_signups')->where(['slot_id' => $slot->id, 'occurrence_start' => self::at($scheduled), 'member_id' => $member->getKey()])->first();
        if ($row === null) {
            return false;
        }
        if ($row->status === self::PENDING) {
            DB::table('priv8_flow_shift_signups')->where('id', $row->id)->delete();
            Audit::record($member, 'shift.withdraw', 'shift_signup', (int) $row->id, (int) $member->getKey(), ['slot' => (int) $slot->id, 'occurrence' => $scheduled->toIso8601String()]);

            return true;
        }

        return self::move($row, 'decline', $member, null, $now);
    }

    /** 決めた動きだけ（MOVES）。来なかったは回が始まってから。できなければ false */
    public static function move(object $signup, string $move, Member $actor, ?string $reason, CarbonImmutable $now): bool
    {
        [$from, $to] = self::MOVES[$move] ?? [null, null];
        if ($from === null || $signup->status !== $from) {
            return false;
        }
        if ($move === 'no_show') {
            $slot = DB::table('priv8_flow_slots')->where('id', $signup->slot_id)->first();
            $o = $slot === null ? null : self::occurrence($slot, StoredTime::parse($signup->occurrence_start));
            if ($o === null || CarbonImmutable::parse($o['startsAt'])->greaterThan($now)) {
                return false;
            }
        }
        // 前の状態が変わっていないときだけ書く（同時に押されても二重に動かない）
        $changed = DB::table('priv8_flow_shift_signups')->where('id', $signup->id)->where('status', $from)
            ->update(['status' => $to, 'reason' => $reason !== null && $reason !== '' ? mb_substr($reason, 0, 200) : $signup->reason, 'updated_at' => now()]);
        if ($changed === 0) {
            return false;
        }
        Audit::record($actor, 'shift.'.$move, 'shift_signup', (int) $signup->id, (int) $signup->member_id, ['from' => $from, 'to' => $to] + ($reason ? ['reason' => mb_substr($reason, 0, 200)] : []));

        return true;
    }

    /**
     * 声かけの案（提案＋承認の型）: その役目を前にやった人（確定か、来なかったでない人）を最大 3 人挙げた短い文。出すかどうかは世話役が決める
     */
    public static function callDraft(object $slot, CarbonImmutable $scheduled, int $short): string
    {
        $w = self::words();
        $past = DB::table('priv8_flow_shift_signups')
            ->join('priv8_flow_slots', 'priv8_flow_slots.id', '=', 'priv8_flow_shift_signups.slot_id')
            ->where('priv8_flow_slots.rota_id', $slot->rota_id)
            ->where('priv8_flow_shift_signups.status', self::CONFIRMED)
            ->where('priv8_flow_shift_signups.occurrence_start', '<', self::at($scheduled))
            ->orderByDesc('priv8_flow_shift_signups.occurrence_start')
            ->pluck('priv8_flow_shift_signups.member_id')->unique()->take(3)->all();
        $names = array_values(array_filter(array_map(fn ($id) => self::names([$id])[$id] ?? null, $past)));
        $when = CarbonImmutable::parse($scheduled)->setTimezone((string) config('app.timezone'));
        $weekday = ['日', '月', '火', '水', '木', '金', '土'][$when->dayOfWeek];
        $text = "{$when->format('n/j')}（{$weekday}）{$when->format('H:i')}の「{$slot->title}」の{$w['shift']}が、あと{$short}人足りません。手を挙げてもらえると助かります。";
        if ($names !== []) {
            $text .= ' '.implode('さん、', $names).'さん、前にやってもらいましたが、今回もどうでしょう？';
        }

        return $text;
    }

    /** 自分の確定した当番を iCal にする（これから 8 日と、終わって 1 日以内） */
    public static function ical(Group $group, Member $member, CarbonImmutable $now): string
    {
        $w = self::words();
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//OpenPNE//priv8 flow shifts//JA', 'CALSCALE:GREGORIAN'];
        foreach (self::board($group, $member, $now) as $o) {
            if ($o['mine'] !== self::CONFIRMED) {
                continue;
            }
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:priv8-shift-'.$o['slotId'].'-'.CarbonImmutable::parse($o['scheduledAt'])->getTimestamp().'@'.parse_url((string) config('app.url'), PHP_URL_HOST);
            $lines[] = 'DTSTAMP:'.$now->utc()->format('Ymd\THis\Z');
            $lines[] = 'DTSTART:'.CarbonImmutable::parse($o['startsAt'])->utc()->format('Ymd\THis\Z');
            $lines[] = 'DTEND:'.CarbonImmutable::parse($o['endsAt'])->utc()->format('Ymd\THis\Z');
            $lines[] = 'SUMMARY:'.self::icalText($w['shift'].': '.$o['title'].($o['rota'] ? '（'.$o['rota']['title'].'）' : ''));
            $lines[] = 'URL:'.rtrim((string) config('app.url'), '/').'/flow/'.$group->getKey();
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines)."\r\n";
    }

    private static function icalText(string $text): string
    {
        return str_replace(['\\', ';', ',', "\n", "\r"], ['\\\\', '\;', '\,', '\n', ''], $text);
    }

    /** 表に書く回の目印（表の時刻は UTC） */
    public static function at(CarbonImmutable $scheduled): string
    {
        return StoredTime::format($scheduled);
    }

    /**
     * @param  list<int|string>  $ids
     * @return array<int, string>
     */
    private static function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Member::query()->whereIn('id', $ids)->get(['id', 'name'])->mapWithKeys(fn (Member $m) => [(int) $m->getKey() => (string) $m->name])->all();
    }
}
