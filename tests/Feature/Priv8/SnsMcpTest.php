<?php

declare(strict_types=1);

namespace Tests\Feature\Priv8;

use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8SnsMcp\SnsTools;
use App\Features\Priv8SnsMcp\Tools\DeleteDiaryTool;
use App\Features\Priv8SnsMcp\Tools\JoinGroupTool;
use App\Features\Priv8SnsMcp\Tools\LeaveGroupTool;
use App\Features\Priv8SnsMcp\Tools\ListFriendsTool;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListGroupsTool;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\Visibility;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Mcp\McpTestCase;
use Tests\Feature\Priv8\Support\PriorToOutputSchemas;

/** priv8-mcp: SNS 本体の、上流の MCP にまだ無い操作の道具（App\Features\Priv8SnsMcp）。 */
class SnsMcpTest extends McpTestCase
{
    use PriorToOutputSchemas;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.sns_mcp' => true]);
    }

    private function actAs(Member $member, bool $write = true): void
    {
        Sanctum::actingAs($member, $write ? [McpAbilities::READ, McpAbilities::WRITE, McpAbilities::MEMBER] : [McpAbilities::READ]);
    }

    public function test_the_tools_are_hidden_until_the_setting_is_on(): void
    {
        $headers = ['Authorization' => 'Bearer '.$this->token(Member::factory()->create())];
        $names = fn () => collect($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers)->assertOk()->json('result.tools'))->pluck('name');

        config(['priv8.sns_mcp' => false]);
        $off = $names();
        $this->assertFalse($off->contains('join-group'));

        config(['priv8.sns_mcp' => true]);
        $on = $names();
        $this->assertCount($off->count() + count(SnsTools::ALL), $on);
        $this->assertSame($on->count(), $on->unique()->count());
    }

    public function test_every_writing_tool_refuses_a_read_only_token(): void
    {
        $me = Member::factory()->create();
        $group = Group::factory()->create();
        $this->actAs($me, write: false);

        OpenPneServer::tool(JoinGroupTool::class, ['group_id' => $group->id])->assertHasErrors(['may only read']);
        OpenPneServer::tool(LeaveGroupTool::class, ['group_id' => $group->id])->assertHasErrors(['may only read']);
        $this->assertSame(0, GroupMember::query()->count());
    }

    public function test_groups_are_joined_and_left(): void
    {
        $me = Member::factory()->create();
        $open = Group::factory()->create(['name' => '登山部']);
        $approval = Group::factory()->approval()->create(['name' => '写真部']);
        GroupMember::factory()->admin()->create(['group_id' => $approval->id]);
        $hidden = Group::factory()->create(['name' => '内緒の部']);
        GroupFlags::set($hidden->id, ['unlisted' => true]);
        $this->actAs($me);

        // 一覧に出さないグループは、上流の道具でも一覧に出ない（番号を知っていれば開けるのは、画面と同じ）
        OpenPneServer::tool(ListGroupsTool::class, [])->assertOk()->assertSee('登山部')->assertDontSee('内緒の部');

        OpenPneServer::tool(JoinGroupTool::class, ['group_id' => $open->id])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->where('requested', false)->where('group.joined', true)->where('group.myRole', 'member')->etc());
        OpenPneServer::tool(JoinGroupTool::class, ['group_id' => $approval->id, 'note' => 'よろしく'])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->where('requested', true)->where('group.requested', true)->etc());
        $this->assertTrue(DB::table('group_join_requests')->where('group_id', $approval->id)->where('member_id', $me->id)->exists());
        OpenPneServer::tool(JoinGroupTool::class, ['group_id' => $open->id])->assertHasErrors(['already belong']);

        OpenPneServer::tool(LeaveGroupTool::class, ['group_id' => $open->id])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->where('group.joined', false)->etc());
        OpenPneServer::tool(LeaveGroupTool::class, ['group_id' => $open->id])->assertHasErrors(['do not belong']);
    }

    public function test_an_ai_account_does_not_join_or_leave_groups_itself(): void
    {
        $owner = Member::factory()->create();
        $ai = Member::factory()->aiAccount($owner)->create();
        $group = Group::factory()->create();
        $this->actAs($ai);

        OpenPneServer::tool(JoinGroupTool::class, ['group_id' => $group->id])->assertHasErrors(['AI account cannot join']);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $ai->id]);
        OpenPneServer::tool(LeaveGroupTool::class, ['group_id' => $group->id])->assertHasErrors(['AI account cannot leave']);
        $this->assertSame(1, GroupMember::query()->count());
    }

    public function test_friends_are_listed(): void
    {
        $me = Member::factory()->create(['name' => 'たろう']);
        $friend = Member::factory()->create(['name' => 'はなこ']);
        $me->friendships()->attach($friend->id);
        $friend->friendships()->attach($me->id);
        $this->actAs($me);

        OpenPneServer::tool(ListFriendsTool::class, [])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->where('count', 1)->where('friends.0.name', 'はなこ')->etc());
    }

    public function test_your_own_diary_is_deleted_but_not_someone_elses(): void
    {
        $me = Member::factory()->create();
        $mine = Diary::factory()->create(['member_id' => $me->id, 'title' => '山行記', 'body' => '晴れ', 'visibility' => Visibility::Members]);
        $theirs = Diary::factory()->create(['visibility' => Visibility::Members]);
        $this->actAs($me);

        OpenPneServer::tool(DeleteDiaryTool::class, ['diary_id' => $mine->id])->assertHasErrors(['confirm']);
        OpenPneServer::tool(DeleteDiaryTool::class, ['diary_id' => $theirs->id, 'confirm' => true])->assertHasErrors(['not yours to delete']);
        OpenPneServer::tool(DeleteDiaryTool::class, ['diary_id' => $mine->id, 'confirm' => true])->assertOk();
        $this->assertSame([$theirs->id], Diary::query()->pluck('id')->all());
    }
}
