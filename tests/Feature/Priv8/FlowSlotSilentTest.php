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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * priv8: 誰も発言しないまま終わった時間の枠は、Flow に跡を残さない（flow-slot-silent）。
 */
class FlowSlotSilentTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.flow_time_slots' => true, 'priv8.flow_slot_scroll' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00'));
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->admin = Member::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $this->group->id, 'member_id' => $this->admin->id]);
        $this->actingAs($this->admin);
    }

    /** @return array<string, array{bool}> */
    public static function scroll(): array
    {
        return ['巻物の見せ方がオン' => [true], '巻物の見せ方がオフ' => [false]];
    }

    private function slot(string $recurrence = 'none'): int
    {
        $this->postJson($this->url(), ['title' => '話題', 'starts_at' => $this->iso('2026-12-20 13:00:00'), 'minutes' => 60, 'recurrence' => $recurrence])->assertOk();

        return (int) DB::table('priv8_flow_slots')->max('id');
    }

    private function url(string $path = ''): string
    {
        return "/flow/{$this->group->id}/slots{$path}";
    }

    private function iso(string $at): string
    {
        return CarbonImmutable::parse($at)->toIso8601String();
    }

    private function say(string $at, ?Group $group = null): GroupMessage
    {
        $message = GroupMessage::factory()->create(['group_id' => ($group ?? $this->group)->id, 'member_id' => $this->admin->id]);
        $message->forceFill(['created_at' => CarbonImmutable::parse($at)])->saveQuietly();

        return $message;
    }

    /** @return list<string> 画面に渡る回の開始（「日 時:分」）。書き込みのあった回には ! を付ける */
    private function shown(): array
    {
        return array_map(
            fn (array $o) => CarbonImmutable::parse($o['startsAt'])->format('d H:i').(($o['spoken'] ?? false) ? '!' : ''),
            $this->getJson($this->url())->assertOk()->json('occurrences'),
        );
    }

    #[DataProvider('scroll')]
    public function test_an_occurrence_nobody_spoke_in_is_gone_once_it_ends(bool $scroll): void
    {
        config(['priv8.flow_slot_scroll' => $scroll]);
        $this->slot('daily');
        // 前・終わりちょうど・よその Flow の書き込みは数えない
        $this->say('2026-12-20 12:59:59');
        $this->say('2026-12-20 14:00:00');
        $this->say('2026-12-20 13:10:00', Group::factory()->create());
        $this->say('2026-12-21 13:00:00');

        $this->travelTo(CarbonImmutable::parse('2026-12-20 13:59:59'));
        $this->assertSame(['20 13:00', '21 13:00'], array_slice($this->shown(), 0, 2));
        $this->travelTo(CarbonImmutable::parse('2026-12-20 14:00:00'));
        $this->assertSame('21 13:00', $this->shown()[0]);
        // 予定そのものと、これからの回は残る
        $this->assertCount(1, $this->getJson($this->url())->json('slots'));

        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00:00'));
        $this->assertSame(['21 13:00!', '23 13:00'], array_slice($this->shown(), 0, 2));
    }

    #[DataProvider('scroll')]
    public function test_it_is_gone_too_when_every_message_in_it_is_deleted(bool $scroll): void
    {
        config(['priv8.flow_slot_scroll' => $scroll]);
        $this->slot();
        $message = $this->say('2026-12-20 13:10:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-20 15:00:00'));
        $this->assertSame(['20 13:00!'], $this->shown());
        $message->delete();
        $this->assertSame([], $this->shown());
    }

    public function test_one_ended_early_does_not_come_back_after_the_plan_is_edited_or_the_record_is_dropped(): void
    {
        $slot = $this->slot('daily');
        $this->travelTo(CarbonImmutable::parse('2026-12-20 13:20:00'));
        $this->postJson($this->url("/{$slot}/end"), ['scheduled' => $this->iso('2026-12-20 13:00:00')])->assertOk();
        $this->assertSame('21 13:00', $this->shown()[0]);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 13:30:00'));
        $this->postJson($this->url("/{$slot}"), ['title' => '直した', 'starts_at' => $this->iso('2026-12-20 13:00:00'), 'minutes' => 60, 'recurrence' => 'daily'])->assertOk();
        $this->assertSame('21 13:00', $this->shown()[0]);

        // 空振りの巻は、2日たった朝に表からも消える
        $this->travelTo(CarbonImmutable::parse('2026-12-22 05:45:00'));
        $this->artisan('priv8:flow-keep-volumes')->assertSuccessful();
        $this->assertSame(2, DB::table('priv8_flow_slot_volumes')->count());
        $this->travelTo(CarbonImmutable::parse('2026-12-23 05:45:00'));
        $this->artisan('priv8:flow-keep-volumes')->assertSuccessful();
        $this->assertSame(['2026-12-21 04:00:00', '2026-12-22 04:00:00'], DB::table('priv8_flow_slot_volumes')->orderBy('starts_at')->pluck('starts_at')->all());
        $this->assertSame('23 13:00', $this->shown()[0]);
    }

    public function test_an_older_silent_one_is_not_read_back(): void
    {
        $this->slot('daily');
        $this->say('2026-12-20 13:10:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-21 15:00:00'));
        $this->artisan('priv8:flow-keep-volumes')->assertSuccessful();
        $this->assertSame(2, DB::table('priv8_flow_slot_volumes')->count());
        $this->getJson($this->url('/volumes?').http_build_query(['from' => $this->iso('2026-12-19'), 'to' => $this->iso('2026-12-22')]))->assertOk()
            ->assertJsonCount(1, 'occurrences')->assertJsonCount(1, 'closings')->assertJsonPath('occurrences.0.spoken', true);
    }
}
