<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: 基本3ページ（/home・/member/{id}・/groups/{id}、App\Features\Priv8Pages\BasicPageExtras）。 */
class BasicPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // priv8 は Modern だけを使う
        config(['openpne.surface_mode' => 'modern_default', 'priv8.basic_pages' => true]);
    }

    private function befriend(Member $a, Member $b): void
    {
        $a->friendships()->attach($b->id, ['created_at' => now()]);
        $b->friendships()->attach($a->id, ['created_at' => now()]);
    }

    public function test_home_is_my_page_with_the_extras(): void
    {
        $me = Member::factory()->create();
        $this->befriend($me, Member::factory()->create());

        $this->actingAs($me)->get('/home')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('member/show')
            ->where('profile.id', $me->id)
            ->where('priv8Page.isSelf', true)
            ->where('priv8Page.friendCount', 1)
            ->where('priv8BasicPages', true));
    }

    public function test_a_member_page_carries_mutual_friends_and_shared_groups(): void
    {
        [$me, $hanako, $both, $onlyHers] = Member::factory()->count(4)->create();
        $this->befriend($me, $hanako);
        $this->befriend($me, $both);
        $this->befriend($hanako, $both);
        $this->befriend($hanako, $onlyHers);
        $club = Group::factory()->create();
        foreach ([$me, $hanako] as $m) {
            GroupMember::factory()->create(['group_id' => $club->id, 'member_id' => $m->id]);
        }

        $this->actingAs($me)->get("/member/{$hanako->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('priv8Page.isSelf', false)
            ->where('priv8Page.mutualFriendIds', [$both->id])
            ->where('priv8Page.sharedGroupIds', [$club->id]));
    }

    public function test_a_group_page_carries_roles_and_friends_inside(): void
    {
        [$me, $admin, $friend] = Member::factory()->count(3)->create();
        $this->befriend($me, $friend);
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $admin->id, 'role' => GroupRole::Admin]);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $friend->id]);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $me->id]);

        $this->actingAs($me)->get("/groups/{$group->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('group/show')
            ->where('priv8Page.adminIds', [$admin->id])
            ->where('priv8Page.friendIdsInGroup', [$friend->id])
            ->where('priv8Page.pendingCount', 0));
    }

    public function test_switched_off_the_pages_are_upstreams_and_home_goes_to_the_top(): void
    {
        config(['priv8.basic_pages' => false]);
        $me = Member::factory()->create();

        $this->actingAs($me)->get('/home')->assertRedirect('/');
        $this->actingAs($me)->get("/member/{$me->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->missing('priv8Page')
            ->where('priv8BasicPages', false));
    }

    public function test_guests_must_sign_in_for_my_page(): void
    {
        $this->get('/home')->assertRedirect();
    }

    public function test_short_urls_open_the_member_and_group_pages(): void
    {
        $me = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $me->id]);

        $this->actingAs($me)->get("/m{$me->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('member/show')->where('priv8Page.isSelf', true));
        $this->actingAs($me)->get("/g{$group->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('group/show')->where('priv8Page.kind', 'group'));
        $this->actingAs($me)->get('/m999999')->assertNotFound();
    }
}
