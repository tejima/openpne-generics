<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Stock\StockPage;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\GroupTags;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** priv8 SNS ツールキット（App\Features\Priv8Kit、2026-12-19）: ジェネリックアプリの @・# の候補 */
class KitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.group_tags' => true, 'priv8.stock' => true]);
    }

    private function names(array $rows, string $key = 'name'): array
    {
        return array_column($rows, $key);
    }

    public function test_member_candidates_include_the_viewer_and_skip_banned_and_blocked(): void
    {
        $me = Member::factory()->create(['name' => 'Match Me']);
        Member::factory()->create(['name' => 'Match Ann']);
        Member::factory()->create(['name' => 'Match Banned', 'is_login_rejected' => true]);
        $blocked = Member::factory()->create(['name' => 'Match Blocked']);
        DB::table('member_blocks')->insert(['blocker_id' => $blocked->id, 'blocked_id' => $me->id, 'created_at' => now()]);

        $rows = $this->actingAs($me)->getJson('/kit/members?q=Match')->assertOk()->json('candidates');

        $this->assertSame(['Match Me', 'Match Ann'], $this->names($rows));
        $this->assertSame(['Match Me', 'Match Ann'], $this->names($rows, 'displayName'));
        // 何も打たなくても、自分は先頭に出る
        Member::factory()->count(10)->create();
        $this->assertSame('Match Me', $this->actingAs($me)->getJson('/kit/members')->json('candidates.0.name'));
    }

    public function test_member_candidates_narrow_to_a_group_and_carry_the_decorated_name(): void
    {
        $me = Member::factory()->create(['name' => 'Taro']);
        $other = Member::factory()->create(['name' => 'Outsider']);
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $me->id, 'role' => GroupRole::Member]);
        GroupIcon::set($group->id, '🛡️');
        GroupFlags::set($group->id, ['as_badge' => true]);

        $rows = $this->actingAs($me)->getJson("/kit/members?group={$group->id}")->assertOk()->json('candidates');

        $this->assertSame(['Taro'], $this->names($rows));
        $this->assertSame(['Taro🛡️'], $this->names($rows, 'displayName'));
        $this->actingAs($me)->getJson('/kit/members?group=999999')->assertNotFound();
        $this->assertNotContains($other->name, $this->names($rows));
    }

    public function test_tag_candidates_mix_groups_pages_and_stock_without_unlisted_groups_or_former_names(): void
    {
        $me = Member::factory()->create();
        $road = Group::factory()->create(['name' => 'Road Crew']);
        $road->forceFill(['name' => 'Road to 2027'])->save(); // 以前の名前 Road Crew
        $admins = Group::factory()->create(['name' => 'Road Admins']);
        GroupFlags::set($admins->id, ['unlisted' => true]);
        GroupIcon::set($road->id, '🛣️');
        StockPage::query()->create(['title' => 'Road Guide', 'scope' => 'members', 'content' => 'x']);

        $tags = $this->actingAs($me)->getJson('/kit/tags?q=road')->assertOk()->json('tags');

        $this->assertSame([['group', 'Road to 2027', '🛣️'], ['stock', 'Road Guide', null]], array_map(fn ($t) => [$t['kind'], $t['name'], $t['icon']], $tags));
        $this->assertSame('/stock/Road_Guide', $tags[1]['href']);
        $this->assertSame(['stock'], array_unique(array_column($this->actingAs($me)->getJson('/kit/tags?q=road&kinds=stock')->json('tags'), 'kind')));
    }

    public function test_the_page_wide_group_list_marks_unlisted_groups(): void
    {
        $open = Group::factory()->create(['name' => 'Open']);
        $admins = Group::factory()->create(['name' => 'Admins']);
        GroupFlags::set($admins->id, ['unlisted' => true]);

        $byName = collect(GroupTags::groups())->keyBy('name');
        $this->assertTrue($byName['Admins']['unlisted'] ?? false);
        $this->assertArrayNotHasKey('unlisted', $byName['Open']);
        $this->assertSame($open->id, $byName['Open']['id']);
    }

    public function test_guests_get_nothing(): void
    {
        $this->getJson('/kit/members?q=a')->assertUnauthorized();
        $this->getJson('/kit/tags?q=a')->assertUnauthorized();
    }
}
