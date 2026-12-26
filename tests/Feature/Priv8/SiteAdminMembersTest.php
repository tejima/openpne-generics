<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: SNS の管理者は、どのグループにもメンバーを入れたり外したりできる（App\Features\Priv8SiteAdminMembers、2026-12-19）。 */
class SiteAdminMembersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default']);
    }

    private function siteAdmin(): Member
    {
        return Member::factory()->create(['admin_granted_at' => now()]);
    }

    private function inGroup(Group $group, Member $member, GroupRole $role = GroupRole::Member): void
    {
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id, 'role' => $role]);
    }

    private function isIn(Group $group, Member $member): bool
    {
        return GroupMember::where('group_id', $group->id)->where('member_id', $member->id)->exists();
    }

    public function test_a_site_admin_opens_the_roster_of_any_group_and_sees_who_can_be_added(): void
    {
        $admin = $this->siteAdmin();
        $group = Group::factory()->create(['register_policy' => JoinPolicy::Approval]);
        $inside = Member::factory()->create();
        $outside = Member::factory()->create(['name' => 'Outside']);
        $this->inGroup($group, Member::factory()->create(), GroupRole::Admin);
        $this->inGroup($group, $inside);

        $this->actingAs($admin)->get("/groups/{$group->id}/members/manage")->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('priv8Addable', fn ($rows) => collect($rows)->pluck('id')->contains($outside->id) && ! collect($rows)->pluck('id')->contains($inside->id)));
    }

    public function test_a_site_admin_adds_a_member_past_the_approval_and_clears_their_request(): void
    {
        $admin = $this->siteAdmin();
        $group = Group::factory()->create();
        $target = Member::factory()->create();
        DB::table('group_join_requests')->insert(['group_id' => $group->id, 'member_id' => $target->id, 'created_at' => now()]);

        $this->actingAs($admin)->post("/groups/{$group->id}/members/priv8-add", ['member_id' => $target->id])
            ->assertRedirect("/groups/{$group->id}/members/manage");

        $this->assertTrue($this->isIn($group, $target));
        $this->assertSame(GroupRole::Member, GroupMember::where('group_id', $group->id)->where('member_id', $target->id)->first()->role);
        $this->assertFalse(DB::table('group_join_requests')->where('group_id', $group->id)->exists());
        $this->assertFalse($this->isIn($group, $admin));
    }

    public function test_a_site_admin_drops_a_plain_member_but_not_the_groups_admin(): void
    {
        $admin = $this->siteAdmin();
        $group = Group::factory()->create();
        $owner = Member::factory()->create();
        $target = Member::factory()->create();
        $this->inGroup($group, $owner, GroupRole::Admin);
        $this->inGroup($group, $target);

        $this->actingAs($admin)->post("/groups/{$group->id}/members/drop", ['member_id' => $target->id])->assertRedirect();
        $this->assertFalse($this->isIn($group, $target));

        $this->actingAs($admin)->post("/groups/{$group->id}/members/drop", ['member_id' => $owner->id]);
        $this->assertTrue($this->isIn($group, $owner));
    }

    public function test_a_plain_member_can_do_neither(): void
    {
        $me = Member::factory()->create();
        $group = Group::factory()->create();
        $target = Member::factory()->create();
        $this->inGroup($group, $target);

        $this->actingAs($me)->get("/groups/{$group->id}/members/manage")->assertNotFound();
        $this->actingAs($me)->post("/groups/{$group->id}/members/priv8-add", ['member_id' => $me->id])->assertNotFound();
        $this->actingAs($me)->post("/groups/{$group->id}/members/drop", ['member_id' => $target->id]);
        $this->assertFalse($this->isIn($group, $me));
        $this->assertTrue($this->isIn($group, $target));
    }

    public function test_nobody_is_dropped_from_a_fixed_group_even_by_a_site_admin(): void
    {
        $admin = $this->siteAdmin();
        $everyone = Group::factory()->create(['is_default' => true]);
        $target = Member::factory()->create();
        $this->inGroup($everyone, $target);

        $this->actingAs($admin)->post("/groups/{$everyone->id}/members/drop", ['member_id' => $target->id])->assertForbidden();
        $this->assertTrue($this->isIn($everyone, $target));
    }
}
