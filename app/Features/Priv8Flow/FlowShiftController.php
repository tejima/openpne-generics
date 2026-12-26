<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Priv8Audit\Audit;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 当番（flow-shifts）。見るのと手を挙げるのはチャンネルを見られる人、
 * 申し込みを決めるのは世話役と管理者、役目を作るのは管理者。設定（PRIV8_FLOW_SHIFTS）がオフなら、どれも 404。
 */
class FlowShiftController
{
    public function index(Request $request, Group $group): JsonResponse
    {
        $member = $this->viewer($request, $group);
        $rotas = FlowShifts::rotas($group);
        $canManage = FlowShifts::canManage($group, $member);
        $stewards = $canManage || collect($rotas)->contains('stewardId', (int) $member->getKey());

        return response()->json([
            'words' => FlowShifts::words(),
            'canManage' => $canManage,
            'rotas' => $rotas,
            'board' => FlowShifts::board($group, $member, CarbonImmutable::now()),
            // 人を入れる・世話役を選ぶための名簿（決められる人にだけ）
            'members' => $stewards ? $this->roster($group) : [],
        ]);
    }

    /** 自分の確定した当番の iCal */
    public function calendar(Request $request, Group $group): Response
    {
        $member = $this->viewer($request, $group);

        return response(FlowShifts::ical($group, $member, CarbonImmutable::now()), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="shifts-'.$group->getKey().'.ics"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function storeRota(Request $request, Group $group): JsonResponse
    {
        $member = $this->viewer($request, $group);
        abort_unless(FlowShifts::canManage($group, $member), 403);
        $data = $this->rotaData($request, $group);
        $id = DB::table('priv8_flow_rotas')->insertGetId($data + ['group_id' => $group->getKey(), 'created_at' => now(), 'updated_at' => now()]);
        Audit::record($member, 'rota.create', 'rota', $id, $data['steward_member_id'], ['title' => $data['title']]);

        return $this->index($request, $group);
    }

    public function updateRota(Request $request, Group $group, int $rota): JsonResponse
    {
        $member = $this->viewer($request, $group);
        abort_unless(FlowShifts::canManage($group, $member), 403);
        abort_unless(DB::table('priv8_flow_rotas')->where('group_id', $group->getKey())->where('id', $rota)->exists(), 404);
        $data = $this->rotaData($request, $group);
        DB::table('priv8_flow_rotas')->where('id', $rota)->update($data + ['updated_at' => now()]);
        Audit::record($member, 'rota.update', 'rota', $rota, $data['steward_member_id'], ['title' => $data['title']]);

        return $this->index($request, $group);
    }

    /** 役目を消す。付いていた枠はふつうの枠に戻り（rota_id は空に）、申し込みの記録は残る */
    public function destroyRota(Request $request, Group $group, int $rota): JsonResponse
    {
        $member = $this->viewer($request, $group);
        abort_unless(FlowShifts::canManage($group, $member), 403);
        $row = DB::table('priv8_flow_rotas')->where('group_id', $group->getKey())->where('id', $rota)->first();
        if ($row !== null) {
            DB::table('priv8_flow_slots')->where('rota_id', $rota)->update(['rota_id' => null]);
            DB::table('priv8_flow_rotas')->where('id', $rota)->delete();
            Audit::record($member, 'rota.delete', 'rota', $rota, null, ['title' => (string) $row->title]);
        }

        return $this->index($request, $group);
    }

    /** 手を挙げる（自分） */
    public function signup(Request $request, Group $group, int $slot): JsonResponse
    {
        $member = $this->viewer($request, $group);
        $row = $this->shiftSlot($group, $slot);
        $error = FlowShifts::signup($row, $this->scheduled($request), $member, $member, false, CarbonImmutable::now());

        return $error === null ? $this->index($request, $group) : response()->json(['error' => $error], 422);
    }

    /** 取り消す（自分）。申し込み中は消え、確定は辞退になる */
    public function withdraw(Request $request, Group $group, int $slot): JsonResponse
    {
        $member = $this->viewer($request, $group);
        $row = $this->shiftSlot($group, $slot);
        if (! FlowShifts::withdraw($row, $this->scheduled($request), $member, CarbonImmutable::now())) {
            return response()->json(['error' => 'not-allowed'], 422);
        }

        return $this->index($request, $group);
    }

    /** 人を入れる（世話役・管理者）。入れた人はすぐ確定 */
    public function assign(Request $request, Group $group, int $slot): JsonResponse
    {
        $actor = $this->viewer($request, $group);
        $row = $this->shiftSlot($group, $slot);
        abort_unless(FlowShifts::canSteward($group, $this->rotaOf($row), $actor), 403);
        $target = Member::query()->find((int) $request->validate(['member_id' => ['required', 'integer']])['member_id']);
        if ($target === null) {
            return response()->json(['error' => 'not-member'], 422);
        }
        $error = FlowShifts::signup($row, $this->scheduled($request), $target, $actor, true, CarbonImmutable::now());

        return $error === null ? $this->index($request, $group) : response()->json(['error' => $error], 422);
    }

    /** 申し込みを動かす（世話役・管理者）: 確定・断る・来なかった。決めた動きのほかは 422 */
    public function move(Request $request, Group $group, int $signup): JsonResponse
    {
        $actor = $this->viewer($request, $group);
        $row = DB::table('priv8_flow_shift_signups')->where('id', $signup)->first();
        $slot = $row === null ? null : DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->where('id', $row->slot_id)->first();
        abort_if($slot === null, 404);
        abort_unless(FlowShifts::canSteward($group, $this->rotaOf($slot), $actor), 403);
        $data = $request->validate([
            'move' => ['required', 'string', 'in:confirm,refuse,no_show'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        if (! FlowShifts::move($row, $data['move'], $actor, $data['reason'] ?? null, CarbonImmutable::now())) {
            return response()->json(['error' => 'not-allowed'], 422);
        }

        return $this->index($request, $group);
    }

    /** 声かけの案（世話役・管理者）。文を返すだけで、出すのは世話役 */
    public function draft(Request $request, Group $group, int $slot): JsonResponse
    {
        $actor = $this->viewer($request, $group);
        $row = $this->shiftSlot($group, $slot);
        abort_unless(FlowShifts::canSteward($group, $this->rotaOf($row), $actor), 403);
        $scheduled = $this->scheduled($request);
        $o = collect(FlowShifts::board($group, $actor, CarbonImmutable::now()))
            ->first(fn (array $x) => $x['slotId'] === $slot && CarbonImmutable::parse($x['scheduledAt'])->equalTo($scheduled));
        abort_if($o === null, 404);

        return response()->json(['text' => FlowShifts::callDraft($row, $scheduled, max(1, (int) $o['short']))]);
    }

    private function viewer(Request $request, Group $group): Member
    {
        abort_unless(Feature::GroupTalk->enabled() && FlowShifts::enabled(), 404);
        $member = $request->user();
        abort_unless($member instanceof Member, 403);
        abort_unless(GroupTalkAccess::canView($group, $member), 404);

        return $member;
    }

    /** 役目の付いた枠だけ */
    private function shiftSlot(Group $group, int $slot): object
    {
        $row = DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->where('id', $slot)->whereNotNull('rota_id')->first();
        abort_if($row === null, 404);

        return $row;
    }

    private function rotaOf(object $slot): ?object
    {
        return DB::table('priv8_flow_rotas')->where('id', $slot->rota_id)->first();
    }

    private function scheduled(Request $request): CarbonImmutable
    {
        return CarbonImmutable::parse($request->validate(['scheduled' => ['required', 'date']])['scheduled']);
    }

    /** @return array{title: string, description: ?string, phase: ?string, needs_approval: bool, steward_member_id: ?int, weight: int} */
    private function rotaData(Request $request, Group $group): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'phase' => ['nullable', 'string', 'in:'.implode(',', FlowShifts::PHASES)],
            'needs_approval' => ['nullable', 'boolean'],
            'steward_member_id' => ['nullable', 'integer'],
            'weight' => ['nullable', 'integer', 'in:'.implode(',', FlowShifts::WEIGHTS)],
        ]);
        $steward = isset($data['steward_member_id']) ? Member::query()->find((int) $data['steward_member_id']) : null;
        // 世話役はグループのメンバーだけ
        abort_if(isset($data['steward_member_id']) && ($steward === null || ! FlowShifts::canJoin($group, $steward)), 422);

        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'phase' => $data['phase'] ?? null,
            'needs_approval' => (bool) ($data['needs_approval'] ?? false),
            'steward_member_id' => $steward?->getKey(),
            'weight' => (int) ($data['weight'] ?? 1),
        ];
    }

    /** @return list<array{id: int, name: string}> */
    private function roster(Group $group): array
    {
        return Member::query()
            ->whereIn('id', $group->members()->select('member_id'))
            ->orderBy('id')->limit(500)->get(['id', 'name'])
            ->filter(fn (Member $m) => FlowShifts::canJoin($group, $m))
            ->map(fn (Member $m) => ['id' => (int) $m->getKey(), 'name' => (string) $m->name])->values()->all();
    }
}
