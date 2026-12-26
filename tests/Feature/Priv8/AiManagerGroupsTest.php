<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\Events\GroupJoined;
use App\Features\Group\GroupMembership;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\Priv8AiManager\GroupOperation;
use App\Models\Group;
use App\Models\GroupCategory;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * priv8: サーバーの中の管理人（AI 管理人）が、オーナーに頼まれてコマンドでグループを操作する
 * （App\Features\Priv8AiManager、priv8:group:*、2026-12-23）。何度実行しても安全で、断ったものも含めて記録が残る。
 */
class AiManagerGroupsTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    private Member $ai;

    private Member $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = Member::factory()->create(['name' => 'オーナー', 'email' => 'owner@example.com']);
        $this->ai = Member::factory()->aiAccount($this->owner)->create(['name' => 'コミュニティ管理人']);
        $this->alice = Member::factory()->create(['name' => 'アリス']);
    }

    private function role(Group $group, Member $member): ?GroupRole
    {
        return GroupMembership::roleOf($group->fresh(), $member);
    }

    /** @param array<int, array{0: Member, 1: GroupRole}> $members */
    private function group(string $name, array $members, bool $approval = false): Group
    {
        $group = ($approval ? Group::factory()->approval() : Group::factory())->create(['name' => $name]);
        foreach ($members as [$member, $role]) {
            GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id, 'role' => $role]);
        }

        return $group;
    }

    public function test_it_creates_a_group_with_the_requester_as_admin_and_the_ai_as_a_member(): void
    {
        $this->artisan('priv8:group:create', ['name' => '写真部', '--by' => 'owner@example.com', '--member' => [$this->ai->id],
            '--description' => '写真を見せ合う', '--via' => 'diary-comment:5', '--actor' => 'ai-manager'])
            ->expectsOutputToContain('グループ「写真部」を作り、オーナーさんを管理者にしました。')
            ->assertSuccessful();

        $group = Group::where('name', '写真部')->sole();
        $this->assertSame(GroupRole::Admin, $this->role($group, $this->owner));
        $this->assertSame(GroupRole::Member, $this->role($group, $this->ai));
        $this->assertSame(JoinPolicy::Open, $group->register_policy);
        $this->assertSame('写真を見せ合う', $group->description);

        $ops = GroupOperation::orderBy('id')->get();
        $this->assertSame(['create', 'add'], $ops->pluck('operation')->all());
        $this->assertSame([$this->owner->id], $ops->pluck('requested_by')->unique()->values()->all());
        $this->assertSame('ai-manager', $ops[0]->actor);
        $this->assertSame('diary-comment:5', $ops[0]->via);
        $this->assertSame('done', $ops[0]->outcome);
    }

    public function test_creating_refuses_a_duplicate_name_an_ai_admin_and_a_missing_requester(): void
    {
        $this->group('写真部', [[$this->alice, GroupRole::Admin]]);

        $this->artisan('priv8:group:create', ['name' => '写真部', '--by' => $this->owner->id])
            ->expectsOutputToContain('もうあります')->assertFailed();
        $this->artisan('priv8:group:create', ['name' => '登山部', '--by' => $this->owner->id, '--admin' => $this->ai->id])
            ->expectsOutputToContain('AI アカウントなので')->assertFailed();
        $this->artisan('priv8:group:create', ['name' => '登山部'])->expectsOutputToContain('--by')->assertFailed();

        $this->assertSame(1, Group::count());
        $this->assertSame(['refused', 'refused'], GroupOperation::pluck('outcome')->all());
    }

    public function test_adding_is_idempotent_and_skips_the_approval(): void
    {
        Event::fake([GroupJoined::class]);
        $group = $this->group('登山部', [[$this->owner, GroupRole::Admin]], approval: true);
        DB::table('group_join_requests')->insert(['group_id' => $group->id, 'member_id' => $this->alice->id, 'created_at' => now()]);

        $this->artisan('priv8:group:add', ['group' => '登山部', 'members' => ['アリス', $this->ai->id], '--by' => $this->owner->id])
            ->expectsOutputToContain('アリスさんを「登山部」のメンバーにしました。（参加の申請は承認したことになります）')
            ->assertSuccessful();
        $this->artisan('priv8:group:add', ['group' => $group->id, 'members' => ['アリス'], '--by' => $this->owner->id, '--json' => true])
            ->expectsOutputToContain('"outcome":"unchanged"')
            ->assertSuccessful();

        $this->assertSame(1, GroupMember::where('group_id', $group->id)->where('member_id', $this->alice->id)->count());
        $this->assertSame(GroupRole::Member, $this->role($group, $this->ai));
        $this->assertFalse(DB::table('group_join_requests')->exists());
        Event::assertDispatchedTimes(GroupJoined::class, 2);
    }

    public function test_a_name_with_an_honorific_still_finds_the_member(): void
    {
        $group = $this->group('登山部', [[$this->owner, GroupRole::Admin]]);

        $this->artisan('priv8:group:add', ['group' => '登山部', 'members' => ['アリスさん'], '--by' => $this->owner->id])->assertSuccessful();
        $this->assertSame(GroupRole::Member, $this->role($group, $this->alice));
    }

    public function test_an_unknown_or_ambiguous_name_is_refused_and_recorded(): void
    {
        $this->group('登山部', [[$this->owner, GroupRole::Admin]]);
        Member::factory()->create(['name' => 'ボブ']);
        Member::factory()->create(['name' => 'ボブ']);

        $this->artisan('priv8:group:add', ['group' => '登山部', 'members' => ['ボブ'], '--by' => $this->owner->id])
            ->expectsOutputToContain('複数います')->assertFailed();
        $this->artisan('priv8:group:add', ['group' => '釣り部', 'members' => ['アリス'], '--by' => $this->owner->id])
            ->expectsOutputToContain('「釣り部」というグループはありません。')->assertFailed();

        $this->assertSame(['refused', 'refused'], GroupOperation::pluck('outcome')->all());
    }

    public function test_removing_keeps_the_admin_and_fixed_groups(): void
    {
        $group = $this->group('登山部', [[$this->owner, GroupRole::Admin], [$this->alice, GroupRole::SubAdmin], [$this->ai, GroupRole::Member]]);
        $everyone = Group::factory()->create(['name' => 'みんな', 'is_default' => true]);
        GroupMember::factory()->create(['group_id' => $everyone->id, 'member_id' => $this->alice->id, 'role' => GroupRole::Member]);

        $this->artisan('priv8:group:remove', ['group' => '登山部', 'members' => ['アリス', $this->ai->id], '--by' => $this->owner->id])
            ->assertSuccessful();
        $this->assertNull($this->role($group, $this->alice));
        $this->assertNull($this->role($group, $this->ai));

        $this->artisan('priv8:group:remove', ['group' => '登山部', 'members' => ['アリス'], '--by' => $this->owner->id, '--json' => true])
            ->expectsOutputToContain('"outcome":"unchanged"')->assertSuccessful();
        $this->artisan('priv8:group:remove', ['group' => '登山部', 'members' => [$this->owner->id], '--by' => $this->owner->id])
            ->expectsOutputToContain('管理者なので外せません')->assertFailed();
        $this->artisan('priv8:group:remove', ['group' => 'みんな', 'members' => ['アリス'], '--by' => $this->owner->id])
            ->expectsOutputToContain('固定のグループ')->assertFailed();

        $this->assertSame(GroupRole::Admin, $this->role($group, $this->owner));
        $this->assertSame(GroupRole::Member, $this->role($everyone, $this->alice));
    }

    public function test_roles_keep_one_admin_and_never_go_to_the_ai(): void
    {
        $group = $this->group('登山部', [[$this->owner, GroupRole::Admin], [$this->alice, GroupRole::Member], [$this->ai, GroupRole::Member]]);
        $group->forceFill(['pending_admin_member_id' => $this->ai->id])->save();
        $by = ['--by' => $this->owner->id];

        $this->artisan('priv8:group:role', ['group' => '登山部', 'member' => 'アリス', 'role' => 'sub_admin', ...$by])->assertSuccessful();
        $this->assertSame(GroupRole::SubAdmin, $this->role($group, $this->alice));
        $this->artisan('priv8:group:role', ['group' => '登山部', 'member' => 'アリス', 'role' => 'sub_admin', '--json' => true, ...$by])
            ->expectsOutputToContain('"outcome":"unchanged"')->assertSuccessful();

        $this->artisan('priv8:group:role', ['group' => '登山部', 'member' => 'アリス', 'role' => 'admin', ...$by])
            ->expectsOutputToContain('前の管理者のオーナーさんは、ただのメンバーになりました。')->assertSuccessful();
        $this->assertSame(GroupRole::Admin, $this->role($group, $this->alice));
        $this->assertSame(GroupRole::Member, $this->role($group, $this->owner));
        $this->assertSame(1, GroupMember::where('group_id', $group->id)->where('role', GroupRole::Admin->value)->count());
        $this->assertNull($group->fresh()->pending_admin_member_id);

        $this->artisan('priv8:group:role', ['group' => '登山部', 'member' => 'アリス', 'role' => 'member', ...$by])
            ->expectsOutputToContain('先に別の人を管理者に')->assertFailed();
        $this->artisan('priv8:group:role', ['group' => '登山部', 'member' => $this->ai->id, 'role' => 'sub_admin', ...$by])
            ->expectsOutputToContain('AI アカウントなので')->assertFailed();
        $this->artisan('priv8:group:role', ['group' => '登山部', 'member' => $this->ai->id, 'role' => 'admin', ...$by])->assertFailed();
        $this->artisan('priv8:group:role', ['group' => '登山部', 'member' => 'アリス', 'role' => 'owner', ...$by])->assertFailed();

        $this->assertSame(GroupRole::Member, $this->role($group, $this->ai));
        $this->assertSame(GroupRole::Admin, $this->role($group, $this->alice));
    }

    public function test_a_role_for_someone_outside_the_group_needs_join(): void
    {
        $this->group('登山部', [[$this->owner, GroupRole::Admin]]);

        $this->artisan('priv8:group:role', ['group' => '登山部', 'member' => 'アリス', 'role' => 'sub_admin', '--by' => $this->owner->id])
            ->expectsOutputToContain('先にメンバーに入れてください')->assertFailed();

        $this->artisan('priv8:group:role', ['group' => '登山部', 'member' => 'アリス', 'role' => 'admin', '--join' => true, '--by' => $this->owner->id])
            ->expectsOutputToContain('アリスさんを「登山部」のメンバーにしました。')
            ->expectsOutputToContain('アリスさんを「登山部」の管理者にしました。')
            ->assertSuccessful();
        $this->assertSame(['refused', 'done', 'done'], GroupOperation::orderBy('id')->pluck('outcome')->all());
    }

    public function test_list_show_and_log_read_the_state(): void
    {
        $group = $this->group('登山部', [[$this->owner, GroupRole::Admin], [$this->alice, GroupRole::SubAdmin], [$this->ai, GroupRole::Member]]);
        $this->artisan('priv8:group:add', ['group' => '登山部', 'members' => ['アリス'], '--by' => $this->owner->id, '--via' => 'dm:3'])->assertSuccessful();

        $this->artisan('priv8:group:list', ['--json' => true])
            ->expectsOutputToContain('"name":"登山部","members":3,"admin":{"id":'.$this->owner->id.',"name":"オーナー"},"sub_admins":[{"id":'.$this->alice->id.',"name":"アリス"}]')
            ->assertSuccessful();
        $this->artisan('priv8:group:show', ['group' => $group->id, '--json' => true])
            ->expectsOutputToContain('{"id":'.$this->ai->id.',"name":"コミュニティ管理人","role":"member","ai_account":true}')
            ->assertSuccessful();
        $this->artisan('priv8:group:log', ['--group' => '登山部', '--json' => true])
            ->expectsOutputToContain('"requested_by":"オーナー","actor":"cli","via":"dm:3","outcome":"unchanged"')
            ->assertSuccessful();
    }

    public function test_join_requests_are_approved_or_declined(): void
    {
        Event::fake([GroupJoined::class]);
        $group = $this->group('登山部', [[$this->owner, GroupRole::Admin]], approval: true);
        $bob = Member::factory()->create(['name' => 'ボブ']);
        foreach ([$this->alice, $bob] as $m) {
            DB::table('group_join_requests')->insert(['group_id' => $group->id, 'member_id' => $m->id, 'created_at' => now()]);
        }
        $by = ['--by' => $this->owner->id];

        $this->artisan('priv8:group:approve', ['group' => '登山部', 'members' => ['アリス'], ...$by])
            ->expectsOutputToContain('アリスさんの「登山部」への参加の申請を承認しました。')->assertSuccessful();
        $this->artisan('priv8:group:decline', ['group' => '登山部', 'members' => ['ボブ'], ...$by])
            ->expectsOutputToContain('ボブさんの「登山部」への参加の申請をお断りしました。')->assertSuccessful();
        $this->artisan('priv8:group:approve', ['group' => '登山部', 'members' => ['ボブ'], ...$by])
            ->expectsOutputToContain('申請していません')->assertFailed();
        $this->artisan('priv8:group:decline', ['group' => '登山部', 'members' => ['ボブ'], '--json' => true, ...$by])
            ->expectsOutputToContain('"outcome":"unchanged"')->assertSuccessful();

        $this->assertSame(GroupRole::Member, $this->role($group, $this->alice));
        $this->assertNull($this->role($group, $bob));
        $this->assertFalse(DB::table('group_join_requests')->exists());
        Event::assertDispatchedTimes(GroupJoined::class, 1);
    }

    public function test_name_description_and_category_are_updated(): void
    {
        $group = $this->group('登山部', [[$this->owner, GroupRole::Admin]]);
        $this->group('写真部', [[$this->owner, GroupRole::Admin]]);
        $outdoors = GroupCategory::factory()->create(['name' => 'アウトドア', 'is_allow_member_group' => false]);
        $by = ['--by' => $this->owner->id];

        $this->artisan('priv8:group:update', ['group' => '登山部', '--name' => '山の会', '--description' => '山に行く', '--category' => 'アウトドア', ...$by])
            ->expectsOutputToContain('「登山部」の名前を「山の会」にしました。説明を変えました。カテゴリを「アウトドア」にしました。')
            ->assertSuccessful();
        $group->refresh();
        $this->assertSame(['山の会', '山に行く', $outdoors->id], [$group->name, $group->description, $group->group_category_id]);
        $this->assertTrue(DB::table('priv8_group_former_names')->where('group_id', $group->id)->where('name', '登山部')->exists());

        $this->artisan('priv8:group:update', ['group' => '山の会', '--name' => '写真部', ...$by])->expectsOutputToContain('もうあります')->assertFailed();
        $this->artisan('priv8:group:update', ['group' => '山の会', '--name' => '山の会', '--json' => true, ...$by])
            ->expectsOutputToContain('"outcome":"unchanged"')->assertSuccessful();
        $this->artisan('priv8:group:update', ['group' => '山の会', '--category' => 'none', '--description' => '', ...$by])->assertSuccessful();
        $group->refresh();
        $this->assertNull($group->group_category_id);
        $this->assertNull($group->description);
        $this->artisan('priv8:group:update', ['group' => '山の会', ...$by])->assertFailed();

        $op = GroupOperation::where('operation', 'update')->where('outcome', 'done')->orderBy('id')->first();
        $this->assertSame('登山部', $op->detail['before']['name']);
        $this->assertSame('山の会', $op->detail['after']['name']);
    }

    public function test_a_request_approved_by_the_owner_records_both(): void
    {
        $group = $this->group('登山部', [[$this->owner, GroupRole::Admin]]);

        $this->artisan('priv8:group:add', ['group' => '登山部', 'members' => ['アリス'], '--by' => $this->alice->id,
            '--approved-by' => $this->owner->id, '--actor' => 'ai-manager', '--via' => 'dm:3'])->assertSuccessful();

        $op = GroupOperation::sole();
        $this->assertSame([$this->alice->id, $this->owner->id], [$op->requested_by, $op->approved_by]);
        $this->assertSame(GroupRole::Member, $this->role($group, $this->alice));
    }

    public function test_stale_lists_quiet_groups_but_not_fixed_or_active_ones(): void
    {
        $this->travelTo(now()->subDays(60));
        $quiet = $this->group('静かな部', [[$this->owner, GroupRole::Admin]]);
        $talky = $this->group('にぎやか部', [[$this->owner, GroupRole::Admin]]);
        Group::factory()->create(['name' => 'みんな', 'is_default' => true]);
        $this->travelBack();
        DB::table('group_messages')->insert(['group_id' => $talky->id, 'member_id' => $this->owner->id, 'body' => 'やあ',
            'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);

        $this->artisan('priv8:group:stale', ['--days' => 30, '--json' => true])
            ->expectsOutputToContain('"groups":[{"id":'.$quiet->id.',"name":"静かな部","members":1,')
            ->doesntExpectOutputToContain('にぎやか部')
            ->doesntExpectOutputToContain('みんな')
            ->assertSuccessful();
        $this->assertSame(0, Group::where('name', '静かな部')->count() - 1);
    }

    public function test_the_log_page_is_for_site_admins_and_ai_owners_only(): void
    {
        $this->group('登山部', [[$this->owner, GroupRole::Admin]]);
        $this->artisan('priv8:group:add', ['group' => '登山部', 'members' => ['アリス'], '--by' => $this->owner->id])->assertSuccessful();
        $this->artisan('priv8:group:add', ['group' => '登山部', 'members' => [$this->ai->id], '--by' => $this->owner->id])->assertSuccessful();
        $admin = Member::factory()->administrator()->create();

        $this->actingAs($this->owner)->get('/priv8/ai-manager/log')->assertOk()
            ->assertInertia(fn ($page) => $page->component('priv8/ai-manager-log')
                ->where('page.total', 2)
                ->where('operations.0.target.name', 'コミュニティ管理人')
                ->where('operations.1.target.name', 'アリス')
                ->where('operations.1.requester.name', 'オーナー'));
        $this->actingAs($admin)->get('/priv8/ai-manager/log')->assertOk();
        $this->actingAs($this->alice)->get('/priv8/ai-manager/log')->assertNotFound();
        $this->actingAs($this->ai)->get('/priv8/ai-manager/log')->assertNotFound();
        auth()->logout();
        $this->get('/priv8/ai-manager/log')->assertRedirect();
    }

    public function test_a_site_can_turn_the_ai_manager_off(): void
    {
        config(['priv8.ai_manager' => false]);
        $this->group('登山部', [[$this->owner, GroupRole::Admin]]);

        $this->artisan('priv8:group:add', ['group' => '登山部', 'members' => ['アリス'], '--by' => $this->owner->id])
            ->expectsOutputToContain('AI 管理人を切っています')
            ->assertFailed();
        $this->assertFalse(Group::where('name', '登山部')->first()->members()->whereKey($this->alice->id)->exists());
        $this->artisan('priv8:group:list')->assertSuccessful();
        $this->actingAs(Member::factory()->administrator()->create())->get('/priv8/ai-manager/log')->assertNotFound();
    }
}
