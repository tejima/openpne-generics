<?php

namespace App\Features\Priv8Flow;

use App\Database\StoredTime;
use App\Features\Group\GroupMembership;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * priv8: Flow の時間の枠（flow-time-slots-proto、試作）。読むのはチャンネルを見られる人、足す・消すのはグループの管理者（とサイトの管理者）。
 * 設定（PRIV8_FLOW_TIME_SLOTS）がオフなら、どれも 404。
 */
class FlowSlotController
{
    public function index(Request $request, Group $group): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member), 404);

        $now = CarbonImmutable::now();
        $state = FlowSlots::state($group, $now);
        if (SlotThings::enabled()) {
            $state['occurrences'] = SlotThings::attach($group, $member, $state['occurrences'], $now, $this->canManage($group, $member));
        }

        return response()->json($state + [
            // イベントに物をまとめるか（flow-event-things）
            'events' => SlotThings::enabled(),
            'canManage' => $this->canManage($group, $member),
            // 試し（30秒後に始まり1分で終わる枠）。スマホから動きを確かめるため、管理者に出す
            'canTry' => $this->canManage($group, $member),
        ]);
    }

    /** 終わった回の締めのカードの中身（flow-slot-closing）。読めるのは枠と同じ、チャンネルを見られる人 */
    public function closings(Request $request, Group $group): JsonResponse
    {
        abort_unless(GroupTalkAccess::canView($group, $this->member($request)) && SlotClosings::enabled(), 404);

        return response()->json(['closings' => SlotClosings::of($group, CarbonImmutable::now())]);
    }

    /** 15日以上前の巻（flow-slot-archive）。画面が遡って読み込んだ分だけを聞く */
    public function volumes(Request $request, Group $group): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member) && SlotClosings::enabled(), 404);
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after:from']]);
        $volumes = SlotVolumes::between($group, CarbonImmutable::parse($data['from']), CarbonImmutable::parse($data['to']));

        $now = CarbonImmutable::now();

        return response()->json([
            'occurrences' => SlotThings::enabled() ? SlotThings::attach($group, $member, $volumes, $now, $this->canManage($group, $member), recent: false) : $volumes,
            'closings' => SlotClosings::summaries($group, $volumes, $now),
        ]);
    }

    /** その回に物を足す（flow-event-things）。scheduled はその回の予定どおりの開始、href は物のリンク */
    public function addThing(Request $request, Group $group, int $slot): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(SlotThings::enabled() && GroupTalkAccess::canView($group, $member), 404);
        $data = $request->validate(['scheduled' => ['required', 'date'], 'href' => ['required', 'string', 'max:2000']]);
        $now = CarbonImmutable::now();
        $scheduled = CarbonImmutable::parse($data['scheduled']);
        // 枠が消えていても、残した巻には足せるよう、画面に出ている回から探す
        $occurrence = collect(FlowSlots::state($group, $now)['occurrences'])
            ->first(fn (array $o): bool => $o['slotId'] === $slot && CarbonImmutable::parse($o['scheduledAt'])->equalTo($scheduled));
        abort_if($occurrence === null, 404);
        $error = SlotThings::add($group, $member, $occurrence, $data['href'], $this->canManage($group, $member), $now);

        return $error === null ? $this->index($request, $group) : response()->json(['error' => $error], 422);
    }

    /** 物を回から外す（物そのものは消えない） */
    public function removeThing(Request $request, Group $group, int $thing): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(SlotThings::enabled() && GroupTalkAccess::canView($group, $member), 404);
        SlotThings::remove($group, $member, $thing, $this->canManage($group, $member));

        return $this->index($request, $group);
    }

    public function store(Request $request, Group $group): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member) && $this->canManage($group, $member), 403);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'starts_at' => ['required', 'date'],
            'minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'recurrence' => ['nullable', 'string', 'in:'.implode(',', array_keys(FlowSlots::REPEATS))],
            'art' => ['nullable', 'string', 'in:'.implode(',', array_keys(SlotArt::BUNDLED))],
        ] + $this->shiftRules());
        $start = CarbonImmutable::parse($data['starts_at']);
        $id = $this->insert($group, $member, $data['title'], $start, $start->addMinutes((int) $data['minutes']), (string) ($data['recurrence'] ?? 'none'), SlotArt::bundled((string) ($data['art'] ?? '')));
        $this->saveShift($group, $id, $data);

        return $this->index($request, $group);
    }

    /** 試し: 30秒後に始まり1分で終わる枠を足す */
    public function try(Request $request, Group $group): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member) && $this->canManage($group, $member), 403);
        $start = CarbonImmutable::now()->addSeconds(30);
        $this->insert($group, $member, '試し', $start, $start->addMinute(), 'none', SlotArt::bundled('meeting'), trial: true);

        return $this->index($request, $group);
    }

    public function destroy(Request $request, Group $group, int $slot): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member) && $this->canManage($group, $member), 403);
        $row = DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->where('id', $slot)->first();
        if ($row !== null) {
            FlowSlots::settle($row, CarbonImmutable::now(), (int) $member->getKey());
            SlotVolumes::release($row, CarbonImmutable::now());
            DB::table('priv8_flow_slots')->where('id', $slot)->delete();
            SlotThings::forget($slot);
            SlotArt::forget($row->art);
        }

        return $this->index($request, $group);
    }

    /** 枠を直す（flow-slot-event-controls）。題名・開始・長さ・くり返し。回ごとの早始まり・早切り上げは消す（予定が変わるので） */
    public function update(Request $request, Group $group, int $slot): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member) && $this->canManage($group, $member), 403);
        $row = DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->where('id', $slot)->first();
        abort_if($row === null, 404);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'starts_at' => ['required', 'date'],
            'minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'recurrence' => ['nullable', 'string', 'in:'.implode(',', array_keys(FlowSlots::REPEATS))],
        ] + $this->shiftRules());
        $start = CarbonImmutable::parse($data['starts_at']);
        // 終わった回は、直す前の題名と時刻で残す
        FlowSlots::settle($row, CarbonImmutable::now(), (int) $member->getKey());
        SlotVolumes::keep($row, CarbonImmutable::now());
        DB::table('priv8_flow_slots')->where('id', $slot)->update([
            'title' => $data['title'],
            'starts_at' => $start->setTimezone(config('app.timezone')),
            'ends_at' => $start->addMinutes((int) $data['minutes'])->setTimezone(config('app.timezone')),
            'recurrence' => (string) ($data['recurrence'] ?? 'none'),
            'updated_at' => now(),
        ]);
        $this->saveShift($group, $slot, $data);
        DB::table('priv8_flow_slot_overrides')->where('slot_id', $slot)->delete();
        SlotThings::moved($slot, StoredTime::parse($row->starts_at), $start);

        return $this->index($request, $group);
    }

    /**
     * その回を、いま始める（「もう始めちゃおっか」）・いま終える（「もう終わりにして次の話題へ」）。
     * scheduled はその回の予定どおりの開始（回の目印）。繰り返しのほかの回は変わらない
     */
    public function startNow(Request $request, Group $group, int $slot): JsonResponse
    {
        return $this->shift($request, $group, $slot, 'start');
    }

    public function endNow(Request $request, Group $group, int $slot): JsonResponse
    {
        return $this->shift($request, $group, $slot, 'end');
    }

    /** 「終わりますか？」に「延長する」（flow-slot-ask-end）。あとは endNow で終えるまで続く */
    public function extend(Request $request, Group $group, int $slot): JsonResponse
    {
        return $this->shift($request, $group, $slot, 'extend');
    }

    private function shift(Request $request, Group $group, int $slot, string $what): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member) && $this->canManage($group, $member), 403);
        $row = DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->where('id', $slot)->first();
        abort_if($row === null, 404);
        $scheduled = CarbonImmutable::parse($request->validate(['scheduled' => ['required', 'date']])['scheduled']);
        if (! FlowSlots::shift($row, $scheduled, $what, CarbonImmutable::now(), (int) $member->getKey())) {
            return response()->json(['error' => 'not-now'], 422);
        }

        return $this->index($request, $group);
    }

    /**
     * 挿絵を変える（flow-slot-illustration）: 同梱の絵（art）・上げた画像（image）・挿絵のサーバーに頼む（server=1、設定があるときだけ）・外す（art=none）
     */
    public function art(Request $request, Group $group, int $slot): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member) && $this->canManage($group, $member), 403);
        $row = DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->where('id', $slot)->first();
        abort_if($row === null, 404);
        $data = $request->validate([
            'art' => ['nullable', 'string', 'in:none,'.implode(',', array_keys(SlotArt::BUNDLED))],
            'image' => ['nullable', 'file', 'mimetypes:image/png,image/jpeg,image/webp', 'max:'.SlotArt::MAX_KB],
            'server' => ['nullable', 'boolean'],
            'kind' => ['nullable', 'string', 'max:16'],
        ]);

        if ($request->hasFile('image')) {
            $art = SlotArt::storeUpload($request->file('image'), $slot);
        } elseif ($request->boolean('server')) {
            abort_if(SlotArt::serverUrl() === null, 404);
            $art = SlotArt::fromServer((string) $row->title, (string) ($data['kind'] ?? ''), $slot);
            if ($art === null) {
                return response()->json(['error' => 'server'], 502);
            }
        } else {
            $art = ($data['art'] ?? 'none') === 'none' ? null : SlotArt::bundled((string) $data['art']);
        }
        if ($art !== $row->art) {
            SlotVolumes::keep($row, CarbonImmutable::now());
            SlotArt::forget($row->art);
        }
        DB::table('priv8_flow_slots')->where('id', $slot)->update(['art' => $art, 'updated_at' => now()]);

        return $this->index($request, $group);
    }

    /** 上げた画像・サーバーから受け取った絵を返す（チャンネルを見られる人だけ） */
    public function artImage(Request $request, Group $group, int $slot): Response
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member), 404);
        $art = DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->where('id', $slot)->value('art');

        return $this->image(is_string($art) ? $art : null);
    }

    /** 残した巻の絵。枠の絵が替わっても、枠が消えても、その巻のときの絵を返す */
    public function volumeImage(Request $request, Group $group, int $volume): Response
    {
        abort_unless(GroupTalkAccess::canView($group, $this->member($request)) && SlotClosings::enabled(), 404);
        $art = DB::table('priv8_flow_slot_volumes')->where('group_id', $group->getKey())->where('id', $volume)->value('art');

        return $this->image(is_string($art) ? $art : null);
    }

    private function image(?string $art): Response
    {
        $path = SlotArt::storedPath($art);
        abort_if($path === null || ! Storage::disk(SlotArt::DISK)->exists($path), 404);

        return response(Storage::disk(SlotArt::DISK)->get($path), 200, [
            'Content-Type' => SlotArt::contentType($path),
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, list<string>> 当番がオンのときだけ、役目と人数を受け付ける（flow-shifts） */
    private function shiftRules(): array
    {
        return FlowShifts::enabled() ? [
            'rota_id' => ['nullable', 'integer'],
            'min_people' => ['nullable', 'integer', 'min:0', 'max:500'],
            'max_people' => ['nullable', 'integer', 'min:1', 'max:500', 'gte:min_people'],
        ] : [];
    }

    /** @param array<string, mixed> $data */
    private function saveShift(Group $group, int $slot, array $data): void
    {
        if (! FlowShifts::enabled() || ! array_key_exists('rota_id', $data)) {
            return;
        }
        $rota = $data['rota_id'] === null ? null : (int) $data['rota_id'];
        abort_if($rota !== null && ! DB::table('priv8_flow_rotas')->where('group_id', $group->getKey())->where('id', $rota)->exists(), 422);
        DB::table('priv8_flow_slots')->where('id', $slot)->update([
            'rota_id' => $rota,
            'min_people' => $rota === null ? null : ($data['min_people'] ?? null),
            'max_people' => $rota === null ? null : ($data['max_people'] ?? null),
        ]);
    }

    private function insert(Group $group, Member $member, string $title, CarbonImmutable $start, CarbonImmutable $end, string $recurrence, ?string $art = null, bool $trial = false): int
    {
        return DB::table('priv8_flow_slots')->insertGetId([
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
            'title' => $title,
            // 表に書く時刻はサイトの時間帯で（画面からは時差の付いた ISO が来る）
            'starts_at' => $start->setTimezone(config('app.timezone')),
            'ends_at' => $end->setTimezone(config('app.timezone')),
            'recurrence' => $recurrence,
            'art' => $art,
            'trial' => $trial,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function canManage(Group $group, Member $member): bool
    {
        return SiteAdmin::is($member) || GroupMembership::canManage($group, $member);
    }

    private function member(Request $request): Member
    {
        abort_unless(Feature::GroupTalk->enabled() && FlowSlots::enabled(), 404);
        $member = $request->user();
        abort_unless($member instanceof Member, 403);

        return $member;
    }
}
