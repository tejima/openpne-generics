<?php

namespace Tests\Feature\Priv8;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * priv8: 時間の枠をイベントとして操作する（flow-slot-event-controls）。直す・その回だけ早く始める・早く終える。
 */
class FlowSlotEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.flow_time_slots' => true]);
    }

    /** @return array{Group, Member, Member, int} */
    private function weekly(string $start): array
    {
        $group = Group::factory()->create();
        [$admin, $member] = Member::factory()->count(2)->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->id, 'member_id' => $admin->id]);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id]);
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots", [
            'title' => '定例', 'starts_at' => CarbonImmutable::parse($start)->toIso8601String(), 'minutes' => 60, 'recurrence' => 'weekly',
        ])->assertOk();

        return [$group, $admin, $member, (int) DB::table('priv8_flow_slots')->value('id')];
    }

    /** @return list<array<string, mixed>> */
    private function occurrences(Group $group, Member $who): array
    {
        return $this->actingAs($who)->getJson("/flow/{$group->id}/slots")->assertOk()->json('occurrences');
    }

    public function test_starting_early_moves_only_that_occurrence(): void
    {
        // 予定は毎週 22:00〜23:00。21:40 に「もう始めちゃおっか」
        $this->travelTo(CarbonImmutable::parse('2026-12-24 21:40:00'));
        [$group, $admin, $member, $id] = $this->weekly('2026-12-24 22:00:00');
        $scheduled = CarbonImmutable::parse('2026-12-24 22:00:00')->toIso8601String();

        $this->actingAs($member)->postJson("/flow/{$group->id}/slots/{$id}/start", ['scheduled' => $scheduled])->assertForbidden();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/start", ['scheduled' => $scheduled])->assertOk();

        $occ = collect($this->occurrences($group, $member))->keyBy('scheduledAt');
        $this->assertSame(CarbonImmutable::parse('2026-12-24 21:40:00')->toIso8601String(), $occ[$scheduled]['startsAt']);
        $this->assertSame(CarbonImmutable::parse('2026-12-24 23:00:00')->toIso8601String(), $occ[$scheduled]['endsAt']);
        // 次の週の回はそのまま
        $next = CarbonImmutable::parse('2026-12-31 22:00:00')->toIso8601String();
        $this->assertSame($next, $occ[$next]['startsAt']);

        // 始まった回をもう一度「始める」ことはできない
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/start", ['scheduled' => $scheduled])->assertStatus(422);
    }

    public function test_ending_early_cuts_only_the_running_occurrence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 22:25:00'));
        [$group, $admin, $member, $id] = $this->weekly('2026-12-17 22:00:00');
        $scheduled = CarbonImmutable::parse('2026-12-24 22:00:00')->toIso8601String();
        // 書き込みの無い回は、終わると画面に出ない（flow-slot-silent）
        foreach (['2026-12-17 22:10:00', '2026-12-24 22:10:00'] as $at) {
            GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $member->id])->forceFill(['created_at' => CarbonImmutable::parse($at)])->saveQuietly();
        }

        // 続いていない回（先週・来週）は終えられない
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/end", ['scheduled' => CarbonImmutable::parse('2026-12-31 22:00:00')->toIso8601String()])->assertStatus(422);
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/end", ['scheduled' => $scheduled])->assertOk();

        $occ = collect($this->occurrences($group, $member))->keyBy('scheduledAt');
        $this->assertSame(CarbonImmutable::parse('2026-12-24 22:25:00')->toIso8601String(), $occ[$scheduled]['endsAt']);
        $this->assertSame(CarbonImmutable::parse('2026-12-17 23:00:00')->toIso8601String(), $occ[CarbonImmutable::parse('2026-12-17 22:00:00')->toIso8601String()]['endsAt']);
    }

    public function test_an_admin_edits_a_slot_and_the_one_off_changes_are_cleared(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 21:40:00'));
        [$group, $admin, $member, $id] = $this->weekly('2026-12-24 22:00:00');
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/start", ['scheduled' => CarbonImmutable::parse('2026-12-24 22:00:00')->toIso8601String()])->assertOk();

        $body = ['title' => '夜の定例', 'starts_at' => CarbonImmutable::parse('2026-12-25 21:00:00')->toIso8601String(), 'minutes' => 30, 'recurrence' => 'daily'];
        $this->actingAs($member)->postJson("/flow/{$group->id}/slots/{$id}", $body)->assertForbidden();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}", $body)->assertOk()
            ->assertJsonPath('slots.0.title', '夜の定例')
            ->assertJsonPath('slots.0.recurrence', 'daily')
            ->assertJsonPath('slots.0.endsAt', CarbonImmutable::parse('2026-12-25 21:30:00')->toIso8601String());
        $this->assertSame(0, DB::table('priv8_flow_slot_overrides')->count());
    }
}
