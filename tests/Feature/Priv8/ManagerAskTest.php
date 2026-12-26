<?php

namespace Tests\Feature\Priv8;

use App\Database\StoredTime;
use App\Features\Priv8Flow\AnswerTalkChoice;
use App\Features\Priv8Flow\TalkChoice;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Manager\AskReader;
use App\Features\Priv8Manager\ManagerAsk;
use App\Features\Priv8Manager\Mcp\ProposeChangeTool;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** priv8: 管理人へのお願い（manager-ask、App\Features\Priv8Manager\ManagerDesk） */
class ManagerAskTest extends TestCase
{
    use RefreshDatabase;

    private Member $siteAdmin;

    private Member $leader;

    private Member $member;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'priv8.manager_ask' => true, 'priv8.ai_manager' => true, 'priv8.flow_time_slots' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'Asia/Tokyo')); // 水曜
        [$this->siteAdmin, $this->leader, $this->member] = Member::factory()->count(3)->create();
        $this->siteAdmin->forceFill(['admin_granted_at' => now()])->save();
        $this->group = Group::factory()->create(['name' => '相談', 'description' => null]);
        GroupMember::factory()->admin()->create(['group_id' => $this->group->id, 'member_id' => $this->leader->id]);
        GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->member->id]);
    }

    private function say(Member $who, string $body): GroupMessage
    {
        $this->actingAs($who)->postJson("/groups/{$this->group->id}/talk", ['body' => $body])->assertSuccessful();

        return $this->last();
    }

    private function last(): GroupMessage
    {
        return GroupMessage::query()->where('group_id', $this->group->id)->latest('id')->firstOrFail();
    }

    private function press(Member $who, GroupMessage $message, int $index, int $status = 200): GroupMessage
    {
        $this->actingAs($who)->postJson("/flow/{$this->group->id}/choices/{$message->id}", ['index' => $index])->assertStatus($status);

        return $this->last();
    }

    public function test_it_shows_the_change_first_then_makes_it_then_takes_it_back(): void
    {
        $proposal = $this->say($this->leader, '管理人さん、ここの名前を「冬の合宿」にして、アイコンを⛺にして');
        $this->assertStringContainsString('名前：相談 → 冬の合宿', $proposal->body);
        $this->assertStringContainsString('アイコン：なし → ⛺', $proposal->body);
        $this->assertSame('コミュニティ管理人', $proposal->author?->name);
        $this->assertSame('相談', $this->group->refresh()->name, '見せただけでは変わらない');

        $result = $this->press($this->leader, $proposal, 0);
        $this->assertSame('冬の合宿', $this->group->refresh()->name);
        $this->assertSame('⛺', GroupIcon::of($this->group->id));

        $this->press($this->leader, $result, 0);
        $this->assertSame('相談', $this->group->refresh()->name);
        $this->assertNull(GroupIcon::of($this->group->id));
        $this->assertSame(ManagerAsk::UNDONE, ManagerAsk::query()->sole()->status);
    }

    public function test_a_member_who_could_not_change_it_waits_for_someone_who_can(): void
    {
        $proposal = $this->say($this->member, '管理人さん、名前を「冬の合宿」にして');
        $this->assertStringContainsString('@'.$this->leader->name, $proposal->body);
        $this->assertSame([$this->leader->id], TalkChoice::query()->where('group_message_id', $proposal->id)->sole()->allowed_member_ids);
        $this->press($this->member, $proposal, 0, 409);
        $this->assertSame('相談', $this->group->refresh()->name);

        $this->press($this->leader, $proposal, 0);
        $this->assertSame('冬の合宿', $this->group->refresh()->name);
    }

    public function test_someone_who_lost_the_role_after_the_proposal_cannot_decide(): void
    {
        $proposal = $this->say($this->leader, '管理人さん、名前を「冬の合宿」にして');
        GroupMember::query()->where('group_id', $this->group->id)->where('member_id', $this->leader->id)->update(['role' => GroupMember::query()->where('member_id', $this->member->id)->value('role')]);
        $this->press($this->leader, $proposal, 0);
        $this->assertSame('相談', $this->group->refresh()->name);
    }

    public function test_when_no_more_ai_accounts_fit_an_existing_one_answers(): void
    {
        $this->setSnsSetting(SnsSettingKey::AiAccountLimit, 1);
        $bot = Member::factory()->create(['name' => 'HQ bot', 'email' => null, 'password' => null, 'owner_member_id' => $this->siteAdmin->id]);
        $proposal = $this->say($this->leader, '管理人さん、名前を「冬の合宿」にして');
        $this->assertSame($bot->id, $proposal->author?->getKey());
        $this->press($this->leader, $proposal, 0);
        $this->assertSame('冬の合宿', $this->group->refresh()->name);
    }

    public function test_saying_no_changes_nothing(): void
    {
        $this->press($this->leader, $this->say($this->leader, '管理人さん、名前を「冬の合宿」にして'), 1);
        $this->assertSame('相談', $this->group->refresh()->name);
        $this->assertSame(ManagerAsk::DECLINED, ManagerAsk::query()->sole()->status);
    }

    public function test_undo_leaves_what_someone_changed_afterwards(): void
    {
        $result = $this->press($this->leader, $this->say($this->leader, '管理人さん、名前を「冬の合宿」にして、アイコンを⛺にして'), 0);
        $this->group->refresh()->update(['name' => '春の合宿']);
        $after = $this->press($this->leader, $result, 0);
        $this->assertSame('春の合宿', $this->group->refresh()->name);
        $this->assertNull(GroupIcon::of($this->group->id));
        $this->assertStringContainsString('名前は、あとから変わっていた', $after->body);
    }

    public function test_one_part_that_fails_leaves_everything_as_it_was(): void
    {
        $proposal = $this->say($this->leader, '管理人さん、アイコンを⛺にして、「写真部」というグループを作って');
        Group::factory()->create(['name' => '写真部']);
        $this->press($this->leader, $proposal, 0);
        $this->assertNull(GroupIcon::of($this->group->id));
        $this->assertSame(ManagerAsk::FAILED, ManagerAsk::query()->sole()->status);
    }

    public function test_an_event_a_category_and_a_group_are_made_and_taken_back(): void
    {
        $result = $this->press($this->leader, $this->say($this->leader, '管理人さん、土曜の20時に飲み会を入れて'), 0);
        $slot = DB::table('priv8_flow_slots')->sole();
        $this->assertSame('飲み会', $slot->title);
        $this->assertTrue(StoredTime::parse($slot->starts_at)->equalTo('2026-12-26T20:00:00+09:00'));
        $this->press($this->leader, $result, 0);
        $this->assertSame(0, DB::table('priv8_flow_slots')->count());

        GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->siteAdmin->id]);
        $result = $this->press($this->siteAdmin, $this->say($this->member, '管理人さん、ここを「イベント」のカテゴリーに入れて'), 0);
        $this->assertSame('イベント', DB::table('priv8_flow_categories')->sole()->name);
        $this->press($this->siteAdmin, $result, 0);
        $this->assertSame(0, DB::table('priv8_flow_categories')->count());

        // 新しいグループは、頼んだ人が管理者になり、使われていなければ戻せる
        $result = $this->press($this->member, $this->say($this->member, '管理人さん、「写真部」というグループを作って'), 0);
        $made = Group::query()->where('name', '写真部')->sole();
        $this->press($this->member, $result, 0);
        $this->assertModelMissing($made);
    }

    public function test_a_name_with_an_emoji_is_refused_before_it_is_shown(): void
    {
        GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->siteAdmin->id]);
        $this->assertStringContainsString('絵文字は使えません', $this->say($this->siteAdmin, '管理人さん、ここを「Fire🔥」のカテゴリーに入れて')->body);
        $this->assertSame(0, DB::table('priv8_flow_categories')->count());
    }

    public function test_deleting_and_removing_people_are_refused(): void
    {
        foreach (['このグループを消して', 'アリスさんを追い出して', 'Bさんを外して'] as $ask) {
            $this->assertStringContainsString('元に戻せない', $this->say($this->leader, '管理人さん、'.$ask)->body);
        }
        $this->assertSame(0, ManagerAsk::query()->count());
    }

    public function test_ordinary_talk_and_an_unclear_request_change_nothing(): void
    {
        $this->assertSame($this->leader->id, $this->say($this->leader, '管理人がいないと困るね')->member_id);
        $this->assertStringContainsString('読み取れませんでした', $this->say($this->leader, '管理人さん、いい感じにして')->body);
        $this->assertSame(0, ManagerAsk::query()->count());
        config(['priv8.manager_ask' => false]);
        $this->assertSame($this->leader->id, $this->say($this->leader, '管理人さん、名前を「冬」にして')->member_id);
    }

    public function test_an_ai_can_propose_through_mcp_but_a_person_decides(): void
    {
        $ai = Member::factory()->create();
        $ai->forceFill(['owner_member_id' => $this->siteAdmin->id, 'email' => null, 'password' => null])->save();
        GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $ai->id]);
        $asked = $this->say($this->leader, 'もっと冬っぽい名前にできる？');
        $args = ['group_id' => $this->group->id, 'request_message_id' => $asked->id, 'changes' => [['kind' => 'name', 'value' => '雪の相談室']]];

        Sanctum::actingAs($ai, [McpAbilities::READ]);
        OpenPneServer::tool(ProposeChangeTool::class, $args)->assertHasErrors(['may only read']);
        Sanctum::actingAs($ai, [McpAbilities::READ, McpAbilities::WRITE]);
        OpenPneServer::tool(ProposeChangeTool::class, $args)->assertOk();
        $this->assertSame('相談', $this->group->refresh()->name);

        app(AnswerTalkChoice::class)($this->leader, $this->group, $this->last(), 0);
        $this->assertSame('雪の相談室', $this->group->refresh()->name);
    }

    /** @return array<string, array{string, list<array<string, mixed>>}> */
    public static function requests(): array
    {
        $event = fn (string $title, string $at): array => ['kind' => 'event', 'value' => $title, 'at' => $at, 'minutes' => 60];

        return [
            'かぎ無しの名前' => ['ここの名前を冬の合宿に変えて', [['kind' => 'name', 'value' => '冬の合宿']]],
            '説明' => ['説明を「持ち物と集合の相談」にして', [['kind' => 'description', 'value' => '持ち物と集合の相談']]],
            '日付' => ['12月30日の19時半から「忘年会」をやりたい', [$event('忘年会', '2026-12-30T19:30:00+09:00')]],
            '夜' => ['明日の夜8時に作戦会議を入れてください', [$event('作戦会議', '2026-12-24T20:00:00+09:00')]],
            '来週' => ['来週の月曜 10:00 に定例を追加して', [$event('定例', '2026-12-28T10:00:00+09:00')]],
            'グループの名前は変えない' => ['「写真部」というグループを作って', [['kind' => 'create', 'value' => '写真部']]],
            '読めない' => ['もっとにぎやかにして', []],
        ];
    }

    /** @param  list<array<string, mixed>>  $expected */
    #[DataProvider('requests')]
    public function test_it_reads_plain_requests(string $text, array $expected): void
    {
        $this->assertSame($expected, AskReader::read($text, CarbonImmutable::parse('2026-12-23 12:00:00', 'Asia/Tokyo')));
    }
}
