<?php

namespace Tests\Feature\Priv8;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * priv8: 終わった時間の枠を1巻ずつ残す（flow-slot-archive）。予定を直しても消しても、2週間たっても、開いた回は残る。
 */
class FlowSlotVolumeTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.flow_time_slots' => true, 'priv8.flow_slot_scroll' => true]);
        Storage::fake('local');
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00'));
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->admin = Member::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $this->group->id, 'member_id' => $this->admin->id]);
        $this->actingAs($this->admin);
    }

    private function slot(string $start, string $recurrence = 'none', string $title = '朝の話題'): int
    {
        $this->postJson($this->url(), ['title' => $title, 'starts_at' => $this->iso($start), 'minutes' => 60, 'recurrence' => $recurrence, 'art' => 'morning'])->assertOk();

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

    private function say(string $at): void
    {
        GroupMessage::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->admin->id])
            ->forceFill(['created_at' => CarbonImmutable::parse($at)])->saveQuietly();
    }

    /** @return list<string> いまの前後の回を「題名 開始」で */
    private function around(): array
    {
        return array_map(fn (array $o) => $o['title'].' '.CarbonImmutable::parse($o['startsAt'])->format('m-d H:i'), $this->getJson($this->url())->assertOk()->json('occurrences'));
    }

    /** @return array{occurrences: list<array<string, mixed>>, closings: list<array<string, mixed>>} */
    private function volumes(string $from, string $to): array
    {
        return $this->getJson($this->url('/volumes?').http_build_query(['from' => $this->iso($from), 'to' => $this->iso($to)]))->assertOk()->json();
    }

    public function test_a_spoken_occurrence_outlives_two_weeks_and_a_silent_one_does_not(): void
    {
        $this->slot('2026-12-20 13:00:00', 'daily');
        $this->say('2026-12-20 13:10:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-22 05:45:00'));
        $before = $this->getJson($this->url())->json('occurrences');
        $this->artisan('priv8:flow-keep-volumes')->assertSuccessful();
        // 残しても、画面に渡すものは変わらない（同じ回が2つ出たり、鍵が変わったりしない）
        $this->assertSame($before, $this->getJson($this->url())->json('occurrences'));

        $this->travelTo(CarbonImmutable::parse('2027-01-20 05:45:00'));
        $this->artisan('priv8:flow-keep-volumes')->assertSuccessful();
        $this->assertSame(['2026-12-20 04:00:00'], DB::table('priv8_flow_slot_volumes')->where('starts_at', '<', '2027-01-05')->pluck('starts_at')->all());

        $old = $this->volumes('2026-12-01', '2027-01-01');
        $this->assertCount(1, $old['occurrences']);
        $this->assertSame('/priv8/slot-art/morning.svg', $old['occurrences'][0]['artUrl']);
        $this->assertSame(1, $old['closings'][0]['messageCount']);
        $this->assertSame([], $this->volumes('2026-12-21', '2027-01-01')['occurrences']);
    }

    public function test_editing_or_deleting_the_plan_leaves_what_was_held(): void
    {
        $slot = $this->slot('2026-12-20 13:00:00', 'daily');
        $this->say('2026-12-20 13:10:00');
        $this->say('2026-12-21 13:10:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-21 15:00:00'));

        $this->postJson($this->url("/{$slot}"), ['title' => '夜の話題', 'starts_at' => $this->iso('2026-12-20 20:00:00'), 'minutes' => 60, 'recurrence' => 'daily'])->assertOk();
        // 直す前の回はそのまま、直した後の形はこれから終わる回だけ（過ぎた日に新しい時刻の回はできない）
        $this->assertSame(['朝の話題 12-20 13:00', '朝の話題 12-21 13:00', '夜の話題 12-21 20:00'], array_slice($this->around(), 0, 3));

        $this->postJson($this->url("/{$slot}/delete"))->assertOk();
        $this->assertSame(['朝の話題 12-20 13:00', '朝の話題 12-21 13:00'], $this->around());
        $this->assertCount(2, $this->getJson($this->url('/closings'))->json('closings'));
    }

    public function test_an_occurrence_ended_early_stays_ended_after_an_edit(): void
    {
        $slot = $this->slot('2026-12-20 13:00:00');
        $this->say('2026-12-20 13:10:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-20 13:20:00'));
        $this->postJson($this->url("/{$slot}/end"), ['scheduled' => $this->iso('2026-12-20 13:00:00')])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-20 13:30:00'));
        $this->postJson($this->url("/{$slot}"), ['title' => '直した', 'starts_at' => $this->iso('2026-12-20 13:00:00'), 'minutes' => 60])->assertOk();

        $occurrences = $this->getJson($this->url())->json('occurrences');
        $this->assertCount(1, $occurrences);
        $this->assertSame($this->iso('2026-12-20 13:20:00'), $occurrences[0]['endsAt']);
    }

    public function test_a_held_occurrence_keeps_the_picture_it_was_held_with(): void
    {
        $slot = $this->slot('2026-12-20 13:00:00');
        $this->post($this->url("/{$slot}/art"), ['image' => UploadedFile::fake()->image('a.png', 30, 10)], ['Accept' => 'application/json'])->assertOk();
        $this->say('2026-12-20 13:10:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-20 15:00:00'));
        $this->postJson($this->url("/{$slot}/delete"))->assertOk();

        $url = $this->getJson($this->url())->json('occurrences.0.artUrl');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs(Member::factory()->create())->get($url)->assertNotFound();
    }

    public function test_a_trial_is_not_kept(): void
    {
        $this->postJson($this->url('/try'))->assertOk();
        $this->say('2026-12-20 12:01:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:05:00'));
        $this->artisan('priv8:flow-keep-volumes')->assertSuccessful();
        $this->assertSame(0, DB::table('priv8_flow_slot_volumes')->count());
        $this->assertCount(1, $this->around());
    }

    public function test_with_the_scroll_off_the_page_reads_the_plan_as_before_and_the_volumes_are_still_kept(): void
    {
        config(['priv8.flow_slot_scroll' => false]);
        $slot = $this->slot('2026-12-20 13:00:00');
        $this->say('2026-12-20 13:10:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-20 15:00:00'));
        $this->postJson($this->url("/{$slot}/delete"))->assertOk();
        $this->assertSame([], $this->around());
        $this->assertSame(1, DB::table('priv8_flow_slot_volumes')->count());
        $this->getJson($this->url('/volumes?from=2026-12-01&to=2027-01-01'))->assertNotFound();

        config(['priv8.flow_slot_scroll' => true]);
        $this->assertSame(['朝の話題 12-20 13:00'], $this->around());
    }

    public function test_only_those_who_can_see_the_channel_read_the_volumes(): void
    {
        $this->actingAs(Member::factory()->create())->getJson($this->url('/volumes?from=2026-12-01&to=2027-01-01'))->assertNotFound();
    }
}
