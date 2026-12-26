<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: グループの表示の属性（App\Features\Priv8GroupFlags、2026-12-19）。 */
class GroupFlagsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default', 'priv8.basic_pages' => true]);
    }

    private function join(Group $group, Member $member, GroupRole $role = GroupRole::Member): void
    {
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id, 'role' => $role]);
    }

    public function test_an_unlisted_group_stays_out_of_the_search(): void
    {
        $me = Member::factory()->create();
        $open = Group::factory()->create(['name' => 'Center Camp']);
        $admins = Group::factory()->create(['name' => 'Admins']);
        GroupFlags::set($admins->id, ['unlisted' => true]);

        $this->actingAs($me)->get('/groups')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('groups.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$open->id]));
    }

    public function test_the_profile_lists_and_badges_the_groups_by_their_flags(): void
    {
        $owner = Member::factory()->create();
        $listed = Group::factory()->create(['name' => 'DBK']);
        $admins = Group::factory()->create(['name' => 'Admins']);
        $both = Group::factory()->create(['name' => 'Fire Team']);
        foreach ([$listed, $admins, $both] as $g) {
            $this->join($g, $owner);
        }
        GroupFlags::set($admins->id, ['unlisted' => true, 'on_profile' => false, 'as_badge' => true]);
        GroupFlags::set($both->id, ['as_badge' => true]);
        GroupIcon::set($admins->id, '🛡️');
        GroupIcon::set($both->id, '🔥');

        $this->actingAs(Member::factory()->create())->get("/member/{$owner->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('groups', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$listed->id, $both->id])->sort()->values()->all())
            ->where('priv8Badges', fn ($badges) => collect($badges)->pluck('emoji')->sort()->values()->all() === ['🔥', '🛡️']));
    }

    public function test_the_group_admin_sets_the_flags_and_a_form_without_them_leaves_them_alone(): void
    {
        $admin = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'Admins']);
        $this->join($group, $admin, GroupRole::Admin);
        $payload = ['name' => 'Admins', 'register_policy' => 'approval', 'topic_read_access' => 'everyone', 'topic_post_authority' => 'members'];

        $this->actingAs($admin)->get("/groups/edit?id={$group->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('priv8Flags', GroupFlags::DEFAULTS));

        $this->actingAs($admin)->post("/groups/edit?id={$group->id}", $payload + [
            'priv8_unlisted' => '1', 'priv8_on_top' => '0', 'priv8_on_profile' => '0', 'priv8_as_badge' => '1',
        ])->assertRedirect();
        $this->assertSame(['unlisted' => true, 'on_top' => false, 'on_profile' => false, 'as_badge' => true], GroupFlags::of($group->id));

        $this->actingAs($admin)->post("/groups/edit?id={$group->id}", $payload)->assertRedirect();
        $this->assertTrue(GroupFlags::of($group->id)['unlisted']);
    }
}
