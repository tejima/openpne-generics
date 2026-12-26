<?php

namespace Tests\Feature\Priv8;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * priv8: 予定の終わりに「終わりますか？」と聞く（flow-slot-ask-end）。終了する・延長する・誰も答えない。
 */
class FlowSlotAskEndTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $admin;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.flow_time_slots' => true, 'priv8.flow_slot_scroll' => true, 'priv8.flow_slot_ask_end' => 15]);
        $this->at('12:00');
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        [$this->admin, $this->member] = Member::factory()->count(2)->create();
        GroupMember::factory()->admin()->create(['group_id' => $this->group->id, 'member_id' => $this->admin->id]);
        GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->member->id]);
        $this->actingAs($this->admin);
    }

    private function at(string $time): void
    {
        $this->travelTo($this->time($time));
    }

    private function time(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse(strlen($time) > 5 ? "2026-12-{$time}:00" : "2026-12-24 {$time}:00");
    }

    private function slot(string $start, string $recurrence = 'none'): int
    {
        $this->postJson("/flow/{$this->group->id}/slots", ['title' => '話題', 'starts_at' => $this->time($start)->toIso8601String(), 'minutes' => 60, 'recurrence' => $recurrence])->assertOk();

        return (int) DB::table('priv8_flow_slots')->max('id');
    }

    /** 書き込みが無いと、終わった回は画面に出ない（flow-slot-silent） */
    private function say(string $time): void
    {
        GroupMessage::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->member->id])->forceFill(['created_at' => $this->time($time)])->saveQuietly();
    }

    private function answer(int $slot, string $what, string $scheduled = '13:00'): int
    {
        return $this->postJson("/flow/{$this->group->id}/slots/{$slot}/{$what}", ['scheduled' => $this->time($scheduled)->toIso8601String()])->status();
    }

    /** @return array<string, mixed> */
    private function first(): array
    {
        return $this->getJson("/flow/{$this->group->id}/slots")->assertOk()->json('occurrences.0');
    }

    private function assertEnds(string $time): void
    {
        $this->assertSame($this->time($time)->toIso8601String(), $this->first()['endsAt']);
    }

    public function test_nobody_answers_and_it_ends_after_the_wait(): void
    {
        $slot = $this->slot('13:00');
        $this->say('13:05');
        $this->at('13:30');
        $this->assertSame(422, $this->answer($slot, 'extend'));
        $this->assertSame($this->time('14:00')->toIso8601String(), $this->first()['plannedEnd']);
        $this->assertEnds('14:15');
        $this->at('14:20');
        $this->assertSame(422, $this->answer($slot, 'extend'));
        $this->assertEnds('14:15');
    }

    public function test_ending_closes_it_at_that_moment(): void
    {
        $slot = $this->slot('13:00');
        $this->say('13:05');
        $this->at('14:05');
        $this->assertSame(200, $this->answer($slot, 'end'));
        $this->assertEnds('14:05');
        $this->assertArrayNotHasKey('plannedEnd', $this->first());
    }

    public function test_extending_runs_until_it_is_ended_by_hand(): void
    {
        $slot = $this->slot('13:00');
        $this->say('13:05');
        $this->at('14:05');
        $this->actingAs($this->member);
        $this->assertSame(403, $this->answer($slot, 'extend'));
        $this->actingAs($this->admin);
        $this->assertSame(200, $this->answer($slot, 'extend'));
        $this->at('18:00');
        $this->assertTrue($this->first()['extended']);
        $this->assertEnds('25 14:00');
        $this->assertSame(200, $this->answer($slot, 'end'));
        $this->assertEnds('18:00');
    }

    public function test_the_next_occurrence_ends_an_extended_one(): void
    {
        $slot = $this->slot('13:00');
        $this->say('13:05');
        $this->slot('15:00');
        $this->at('14:05');
        $this->answer($slot, 'extend');
        $this->assertEnds('15:00');
        // 続けて次が始まる枠では、聞かずに予定どおり終わる
        $this->slot('14:00');
        $this->assertEnds('14:00');
    }

    public function test_an_extended_occurrence_is_kept_with_its_real_end_even_when_the_plan_is_deleted(): void
    {
        $slot = $this->slot('13:00', 'daily');
        $this->say('16:00');
        $this->at('14:05');
        $this->answer($slot, 'extend');
        $this->at('17:00');
        $this->artisan('priv8:flow-keep-volumes')->assertSuccessful();
        $this->assertSame(0, DB::table('priv8_flow_slot_volumes')->count());
        $this->postJson("/flow/{$this->group->id}/slots/{$slot}/delete")->assertOk();
        $this->assertEnds('17:00');
    }

    public function test_starting_early_still_asks_at_the_planned_end(): void
    {
        $slot = $this->slot('13:00');
        $this->at('12:30');
        $this->assertSame(200, $this->answer($slot, 'start'));
        $this->assertSame($this->time('14:00')->toIso8601String(), $this->first()['plannedEnd']);
        $this->assertEnds('14:15');
    }

    public function test_without_the_setting_it_ends_as_planned(): void
    {
        config(['priv8.flow_slot_ask_end' => 0]);
        $slot = $this->slot('13:00');
        $this->say('13:05');
        $this->at('14:05');
        $this->assertEnds('14:00');
        $this->assertArrayNotHasKey('plannedEnd', $this->first());
        $this->assertSame(422, $this->answer($slot, 'extend'));
    }
}
