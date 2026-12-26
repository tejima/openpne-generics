<?php

namespace Tests\Feature\Priv8;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: イベントは SNS 全体のもの（イベント用のグループ）だけ（App\Features\Priv8SiteEvents）。 */
class SiteEventsTest extends TestCase
{
    use RefreshDatabase;

    private Group $events;

    private Group $other;

    private Member $me;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_only', 'priv8.basic_pages' => false]);
        $this->events = Group::factory()->create(['name' => 'イベント']);
        $this->other = Group::factory()->create(['name' => 'ほか']);
        $this->me = Member::factory()->create();
        foreach ([$this->events, $this->other] as $g) {
            GroupMember::factory()->create(['group_id' => $g->id, 'member_id' => $this->me->id]);
        }
    }

    public function test_without_the_setting_any_group_takes_events(): void
    {
        $this->actingAs($this->me)->get("/groups/{$this->other->id}/events/new")->assertOk();
    }

    public function test_only_the_events_group_takes_new_events(): void
    {
        config(['priv8.site_events_group' => $this->events->id]);

        $this->actingAs($this->me)->get("/groups/{$this->events->id}/events/new")->assertOk();
        $this->actingAs($this->me)->get("/groups/{$this->other->id}/events/new")->assertNotFound();
        $this->actingAs($this->me)->post("/groups/{$this->other->id}/events", ['name' => 'x', 'body' => 'y', 'area' => 'z', 'open_date' => '2030-01-01'])->assertNotFound();
        $this->assertDatabaseCount('group_events', 0);
    }

    public function test_other_groups_show_no_way_into_events(): void
    {
        config(['priv8.site_events_group' => $this->events->id]);

        $this->actingAs($this->me)->get("/groups/{$this->other->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('recentEvents', null)
            ->where('canPostEvent', false));
        $this->actingAs($this->me)->get("/groups/{$this->events->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('recentEvents', [])
            ->where('canPostEvent', true));
        $this->actingAs($this->me)->get("/groups/{$this->other->id}/events")->assertInertia(fn (AssertableInertia $p) => $p->where('canPost', false));
        $this->actingAs($this->me)->get("/groups/{$this->events->id}/events")->assertInertia(fn (AssertableInertia $p) => $p->where('canPost', true));
    }
}
