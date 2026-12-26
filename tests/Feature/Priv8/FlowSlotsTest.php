<?php

namespace Tests\Feature\Priv8;

use App\Database\StoredTime;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Priv8Flow\FlowSlots;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * priv8: Flow の時間の枠（flow-time-slots-proto）。設定 PRIV8_FLOW_TIME_SLOTS がオンのときだけ出る。
 */
class FlowSlotsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.flow_time_slots' => true]);
    }

    /** @return array{Group, Member, Member, Member} グループ・管理者・メンバー・入っていない人 */
    private function room(): array
    {
        $group = Group::factory()->create();
        [$admin, $member, $outsider] = Member::factory()->count(3)->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->id, 'member_id' => $admin->id]);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id]);

        return [$group, $admin, $member, $outsider];
    }

    private function slot(string $start, string $end, string $recurrence = 'none'): array
    {
        return ['id' => 1, 'title' => '定例', 'startsAt' => $start, 'endsAt' => $end, 'recurrence' => $recurrence];
    }

    public function test_a_one_off_slot_appears_once_inside_the_window(): void
    {
        $from = CarbonImmutable::parse('2026-12-20 00:00:00');
        $to = CarbonImmutable::parse('2026-12-31 00:00:00');
        $got = FlowSlots::occurrences([$this->slot('2026-12-24 22:00:00', '2026-12-24 23:00:00')], $from, $to);
        $this->assertCount(1, $got);
        $this->assertSame(CarbonImmutable::parse('2026-12-24 22:00:00')->toIso8601String(), $got[0]['startsAt']);

        $this->assertSame([], FlowSlots::occurrences([$this->slot('2026-12-01 22:00:00', '2026-12-01 23:00:00')], $from, $to));
    }

    public function test_weekly_and_daily_slots_repeat_from_their_first_time(): void
    {
        $from = CarbonImmutable::parse('2026-12-20 00:00:00');
        $to = CarbonImmutable::parse('2026-12-27 00:00:00');
        // 11/26（木）から毎週 → 12/24（木）だけが窓に入る
        $weekly = FlowSlots::occurrences([$this->slot('2026-11-26 22:00:00', '2026-11-26 23:00:00', 'weekly')], $from, $to);
        $this->assertSame([CarbonImmutable::parse('2026-12-24 22:00:00')->toIso8601String()], array_column($weekly, 'startsAt'));

        // 毎日 07:30 → 12/20〜12/26 の7回
        $daily = FlowSlots::occurrences([$this->slot('2026-12-01 07:30:00', '2026-12-01 08:00:00', 'daily')], $from, $to);
        $this->assertCount(7, $daily);
        $this->assertSame(CarbonImmutable::parse('2026-12-20 07:30:00')->toIso8601String(), $daily[0]['startsAt']);
        $this->assertSame(CarbonImmutable::parse('2026-12-26 07:30:00')->toIso8601String(), $daily[6]['startsAt']);
    }

    public function test_an_occurrence_still_running_at_the_window_start_is_kept(): void
    {
        $from = CarbonImmutable::parse('2026-12-24 22:30:00');
        $got = FlowSlots::occurrences([$this->slot('2026-12-17 22:00:00', '2026-12-17 23:00:00', 'weekly')], $from, $from->addDay());
        $this->assertSame(CarbonImmutable::parse('2026-12-24 22:00:00')->toIso8601String(), $got[0]['startsAt']);
    }

    public function test_an_admin_adds_and_removes_a_slot_and_members_read_it(): void
    {
        [$group, $admin, $member] = $this->room();

        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots", [
            'title' => '朝の話題', 'starts_at' => now()->addHour()->toIso8601String(), 'minutes' => 30, 'recurrence' => 'daily',
        ])->assertOk()->assertJsonPath('slots.0.title', '朝の話題')->assertJsonPath('slots.0.recurrence', 'daily');

        $this->actingAs($member)->getJson("/flow/{$group->id}/slots")->assertOk()
            ->assertJsonPath('canManage', false)->assertJsonPath('canTry', false)
            ->assertJsonPath('occurrences.0.title', '朝の話題');

        $id = DB::table('priv8_flow_slots')->value('id');
        $this->actingAs($member)->postJson("/flow/{$group->id}/slots/{$id}/delete")->assertForbidden();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/delete")->assertOk()->assertJsonPath('slots', []);
    }

    public function test_members_cannot_add_and_outsiders_cannot_read(): void
    {
        [$group, , $member, $outsider] = $this->room();
        // メンバーだけが読めるグループでは、入っていない人には無い
        $group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->actingAs($member)->postJson("/flow/{$group->id}/slots", ['title' => 'x', 'starts_at' => now()->toIso8601String(), 'minutes' => 10])->assertForbidden();
        $this->actingAs($member)->postJson("/flow/{$group->id}/slots/try")->assertForbidden();
        $this->actingAs($outsider)->getJson("/flow/{$group->id}/slots")->assertNotFound();
    }

    public function test_the_trial_slot_starts_in_thirty_seconds_for_one_minute(): void
    {
        [$group, $admin] = $this->room();
        $this->freezeTime();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/try")->assertOk()->assertJsonPath('canTry', true);
        $row = DB::table('priv8_flow_slots')->first();
        $this->assertSame(now()->addSeconds(30)->format('Y-m-d H:i:s'), StoredTime::parse($row->starts_at)->format('Y-m-d H:i:s'));
        $this->assertSame(now()->addSeconds(90)->format('Y-m-d H:i:s'), StoredTime::parse($row->ends_at)->format('Y-m-d H:i:s'));
    }

    public function test_it_is_hidden_when_the_setting_is_off(): void
    {
        config(['priv8.flow_time_slots' => false]);
        [$group, $admin] = $this->room();
        $this->actingAs($admin)->getJson("/flow/{$group->id}/slots")->assertNotFound();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/try")->assertNotFound();
        $this->actingAs($admin)->get("/flow/{$group->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('timeSlots', false));
    }

    public function test_the_flow_page_says_when_the_setting_is_on(): void
    {
        [$group, $admin] = $this->room();
        $this->actingAs($admin)->get("/flow/{$group->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('timeSlots', true));
    }
}
