<?php

namespace Tests\Feature\Priv8;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * priv8: 時間の枠の締めのカード（flow-slot-closing）。終わった回の書き込みの数・話した人・写真。
 */
class FlowSlotClosingTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $admin;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.flow_time_slots' => true, 'priv8.flow_slot_scroll' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-24 23:30:00'));
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        [$this->admin, $this->member] = Member::factory()->count(2)->create();
        GroupMember::factory()->admin()->create(['group_id' => $this->group->id, 'member_id' => $this->admin->id]);
        GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->member->id]);
    }

    private function slot(string $start, int $minutes = 60, string $recurrence = 'none'): void
    {
        $this->actingAs($this->admin)->postJson("/flow/{$this->group->id}/slots", [
            'title' => '定例', 'starts_at' => CarbonImmutable::parse($start)->toIso8601String(), 'minutes' => $minutes, 'recurrence' => $recurrence,
        ])->assertOk();
    }

    private function message(string $at, Member $who): GroupMessage
    {
        $message = GroupMessage::factory()->create(['group_id' => $this->group->id, 'member_id' => $who->id]);
        $message->forceFill(['created_at' => CarbonImmutable::parse($at)])->saveQuietly();

        return $message;
    }

    /** @return list<array<string, mixed>> */
    private function closings(): array
    {
        return $this->actingAs($this->member)->getJson("/flow/{$this->group->id}/slots/closings")->assertOk()->json('closings');
    }

    public function test_the_closing_counts_only_what_was_said_between_start_and_end(): void
    {
        $this->slot('2026-12-24 22:00:00');
        $this->message('2026-12-24 21:59:59', $this->admin);
        $first = $this->message('2026-12-24 22:00:00', $this->admin);
        $this->message('2026-12-24 22:10:00', $this->member);
        $last = $this->message('2026-12-24 22:59:59', $this->member);
        $this->message('2026-12-24 23:00:00', $this->admin);

        $photo = GroupMessageImage::factory()->create(['group_message_id' => $last->id, 'file_id' => File::factory()->create(['type' => 'image/png'])->id]);
        GroupMessageImage::factory()->create(['group_message_id' => $last->id, 'number' => 2, 'file_id' => File::factory()->create(['type' => 'application/pdf'])->id]);

        $closings = $this->closings();
        $this->assertCount(1, $closings);
        $this->assertSame(3, $closings[0]['messageCount']);
        $this->assertSame($first->id, $closings[0]['first']['id']);
        $this->assertSame(2, $closings[0]['memberCount']);
        // 書き込みの多い人が先
        $this->assertSame([$this->member->id, $this->admin->id], array_column($closings[0]['members'], 'id'));
        // PDF は写真に数えない
        $this->assertSame(1, $closings[0]['photoCount']);
        $this->assertSame([$photo->id], array_column($closings[0]['photos'], 'id'));
    }

    public function test_running_and_silent_occurrences_have_no_closing(): void
    {
        // 23:00〜24:00 はまだ続いている。毎日 08:00 の回には書き込みが無い
        $this->slot('2026-12-24 23:00:00');
        $this->slot('2026-12-20 08:00:00', 30, 'daily');
        $this->message('2026-12-24 23:05:00', $this->admin);
        $this->assertSame([], $this->closings());

        $this->travelTo(CarbonImmutable::parse('2026-12-25 00:00:00'));
        $this->assertSame([1], array_column($this->closings(), 'messageCount'));
    }

    public function test_only_viewers_can_read_it_and_only_while_the_setting_is_on(): void
    {
        $this->actingAs(Member::factory()->create())->getJson("/flow/{$this->group->id}/slots/closings")->assertNotFound();

        $this->actingAs($this->member)->getJson("/flow/{$this->group->id}/slots")->assertOk()->assertJsonPath('scroll', true);

        // 巻物だけオフ: 時間の枠はそのまま、まとめは読めない
        config(['priv8.flow_slot_scroll' => false]);
        $this->getJson("/flow/{$this->group->id}/slots")->assertOk()->assertJsonPath('scroll', false);
        $this->getJson("/flow/{$this->group->id}/slots/closings")->assertNotFound();

        config(['priv8.flow_time_slots' => false, 'priv8.flow_slot_scroll' => true]);
        $this->actingAs($this->member)->getJson("/flow/{$this->group->id}/slots/closings")->assertNotFound();
    }
}
