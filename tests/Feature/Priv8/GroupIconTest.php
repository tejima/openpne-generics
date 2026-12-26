<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: グループのアイコンの絵文字（App\Features\Priv8GroupIcon）。 */
class GroupIconTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default']);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
    }

    private function payload(array $extra = []): array
    {
        return ['name' => 'キャンプ', 'register_policy' => 'open', 'topic_read_access' => 'everyone', 'topic_post_authority' => 'members'] + $extra;
    }

    private function adminOf(Group $group): Member
    {
        $m = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $m->id, 'role' => GroupRole::Admin]);

        return $m;
    }

    public function test_only_one_emoji_is_accepted(): void
    {
        foreach (['🔥', '🇯🇵', '👍🏽', '👨‍👩‍👧', '❤️', '☕'] as $ok) {
            $this->assertTrue(GroupIcon::valid($ok), $ok);
        }
        foreach (['a', 'あ', '1', '🔥🔥', '#', ''] as $ng) {
            $this->assertFalse(GroupIcon::valid($ng), $ng);
        }
    }

    public function test_a_new_group_gets_its_emoji(): void
    {
        $this->actingAs(Member::factory()->create())->post('/groups/edit', $this->payload(['priv8_icon' => '🏕️']))->assertRedirect();

        $this->assertSame('🏕️', GroupIcon::of(Group::where('name', 'キャンプ')->value('id')));
    }

    public function test_the_admin_sets_changes_and_clears_the_emoji(): void
    {
        $group = Group::factory()->create();
        $admin = $this->adminOf($group);

        $this->actingAs($admin)->get("/groups/edit?id={$group->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('priv8Icon', null));
        $this->actingAs($admin)->post("/groups/edit?id={$group->id}", $this->payload(['priv8_icon' => '🔥']))->assertRedirect();
        $this->assertSame('🔥', GroupIcon::of($group->id));
        $this->actingAs($admin)->get("/groups/edit?id={$group->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('priv8Icon', '🔥'));

        $this->actingAs($admin)->post("/groups/edit?id={$group->id}", $this->payload(['priv8_icon' => '']))->assertRedirect();
        $this->assertNull(GroupIcon::of($group->id));
    }

    public function test_text_is_refused_and_nothing_is_saved(): void
    {
        $group = Group::factory()->create(['name' => '元の名前']);
        $admin = $this->adminOf($group);

        $this->actingAs($admin)->post("/groups/edit?id={$group->id}", $this->payload(['priv8_icon' => 'ab']))->assertSessionHasErrors('priv8_icon');
        $this->assertNull(GroupIcon::of($group->id));
        $this->assertSame('元の名前', $group->fresh()->name);
    }

    public function test_others_cannot_set_it(): void
    {
        $group = Group::factory()->create();
        $this->actingAs(Member::factory()->create())->post("/groups/edit?id={$group->id}", $this->payload(['priv8_icon' => '🔥']))->assertNotFound();
        $this->assertNull(GroupIcon::of($group->id));
    }

    public function test_a_form_without_the_field_leaves_it_alone(): void
    {
        $group = Group::factory()->create();
        $admin = $this->adminOf($group);
        GroupIcon::set($group->id, '🔥');

        $this->actingAs($admin)->post("/groups/edit?id={$group->id}", $this->payload())->assertRedirect();
        $this->assertSame('🔥', GroupIcon::of($group->id));
    }

    public function test_flow_shows_the_emoji_in_place_of_the_hash(): void
    {
        $fire = Group::factory()->create(['name' => 'fire']);
        $plain = Group::factory()->create(['name' => 'plain']);
        $me = Member::factory()->create();
        foreach ([$fire, $plain] as $g) {
            GroupMember::factory()->create(['group_id' => $g->id, 'member_id' => $me->id]);
        }
        GroupIcon::set($fire->id, '🔥');

        $this->actingAs($me)->get("/flow/{$fire->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('sections.0.groups.0.emoji', '🔥')
            ->where('sections.0.groups.1.emoji', null)
            ->where('current.emoji', '🔥'));
    }

    public function test_the_emoji_goes_with_the_group(): void
    {
        $group = Group::factory()->create();
        GroupIcon::set($group->id, '🔥');
        $group->delete();

        $this->assertDatabaseCount('priv8_group_icons', 0);
    }
}
