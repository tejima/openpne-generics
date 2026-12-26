<?php

namespace Tests\Feature\Priv8;

use App\Admin\Groups\GroupList;
use App\Features\Group\GroupRole;
use App\Features\GroupTalk\Queries\CountGroupsWithUnreadTalk;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Priv8PrivateChannel\KeepReceipt;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListTalkRoomsTool;
use App\Mcp\Tools\PostTalkMessageTool;
use App\Mcp\Tools\ReadTalkMessagesTool;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\Diary\DiaryCommentedNotification;
use App\Notifications\DirectMessage\DirectMessageReceivedNotification;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: 自分だけのチャンネル（flow-private-channel、App\Features\Priv8PrivateChannel） */
class PrivateChannelTest extends TestCase
{
    use RefreshDatabase;

    private Member $hanako;

    private Member $taro;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.private_channel' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->setSnsSetting(SnsSettingKey::FeatureReactionsEnabled, true);
        // 1番目のメンバー（最初の管理者）は退会できないので、別に置く
        Member::factory()->create();
        [$this->hanako, $this->taro] = Member::factory()->count(2)->create();
    }

    private function channelOf(Member $member): Group
    {
        $group = PrivateChannels::ensure($member);
        $this->assertNotNull($group);

        return $group;
    }

    private function comment(Member $from, Member $to): Diary
    {
        $diary = Diary::factory()->create(['member_id' => $to->id]);
        $this->actingAs($from)->post("/diary/{$diary->id}/comment/create", ['body' => 'いいですね、ひみつの感想です'])->assertSessionHasNoErrors();

        return $diary;
    }

    /** @return list<GroupMessage> */
    private function messages(Group $group): array
    {
        return GroupMessage::query()->where('group_id', $group->id)->orderBy('id')->get()->all();
    }

    private function mcp(Member $member): void
    {
        $this->app['auth']->forgetGuards();
        $member->withAccessToken($member->createToken('t', ['*'])->accessToken);
        $this->actingAs($member, 'sanctum');
    }

    public function test_off_makes_nothing_and_keeps_no_receipt(): void
    {
        config(['priv8.private_channel' => false]);
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $this->hanako->id]);

        $this->actingAs($this->hanako)->get("/flow/{$group->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('privateChannel', null));
        $this->comment($this->taro, $this->hanako);

        $this->assertSame(1, $this->hanako->notifications()->count());
        $this->assertSame(0, DB::table('priv8_private_channels')->count());
        $this->assertSame(0, GroupMessage::query()->count());
    }

    public function test_opening_flow_makes_one_channel_and_never_a_second(): void
    {
        $this->actingAs($this->hanako)->get('/flow')->assertRedirect();
        $channel = PrivateChannels::of($this->hanako);
        $this->assertNotNull($channel);

        $this->get("/flow/{$channel->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('privateChannel.id', $channel->id)
            ->where('privateChannel.name', 'プライベートチャンネル')
            ->where('current.name', 'プライベートチャンネル')
            ->where('current.canPost', true)
            ->where('current.private.ais', [])
            ->where('sections', []));
        $this->get('/flow')->assertRedirect("/flow/{$channel->id}");
        $this->assertSame(1, DB::table('priv8_private_channels')->count());
        $this->assertTrue($channel->is($this->channelOf($this->hanako)));

        $this->postJson("/groups/{$channel->id}/talk", ['body' => 'メモ'])->assertCreated();
        $this->assertSame('メモ', $this->messages($channel)[0]->body);
        // ほかの人にも、それぞれの1つ
        $this->assertNotSame($channel->id, $this->channelOf($this->taro)->id);
    }

    public function test_flow_opens_an_ordinary_channel_first(): void
    {
        $this->channelOf($this->hanako);
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $this->hanako->id]);

        $this->actingAs($this->hanako)->get('/flow')->assertRedirect("/flow/{$group->id}");
    }

    public function test_nobody_else_can_read_write_or_learn_of_it(): void
    {
        $channel = $this->channelOf($this->hanako);
        $this->actingAs($this->hanako)->postJson("/groups/{$channel->id}/talk", ['body' => 'ひみつのメモ'])->assertCreated();
        $message = $this->messages($channel)[0];
        $stored = DB::table('groups')->where('id', $channel->id)->value('name');

        foreach ([$this->taro, Member::factory()->administrator()->create()] as $other) {
            $this->actingAs($other);
            foreach (["/flow/{$channel->id}", "/groups/{$channel->id}", "/g{$channel->id}", "/groups/{$channel->id}/talk", "/groups/{$channel->id}/talk/messages", "/groups/{$channel->id}/members", "/groups/{$channel->id}/join", "/kit/members?group={$channel->id}"] as $path) {
                $this->getJson($path)->assertNotFound();
            }
            $this->postJson("/groups/{$channel->id}/talk", ['body' => 'x'])->assertNotFound();
            $this->postJson("/groups/{$channel->id}/join")->assertNotFound();
            $this->postJson("/groups/{$channel->id}/members/priv8-add", ['member_id' => $other->id])->assertNotFound();
            $this->postJson("/groups/{$channel->id}/talk/messages/{$message->id}/delete")->assertNotFound();

            $this->getJson('/flow/search?q='.urlencode('ひみつ'))->assertOk()->assertJsonCount(0, 'results');
            foreach (['/groups?search_query='.urlencode('プライベート'), "/member/{$this->hanako->id}", '/flow', '/map', '/'] as $path) {
                $body = $this->followingRedirects()->get($path)->assertOk()->getContent();
                $this->assertStringNotContainsString($stored, (string) $body, $path);
                $this->assertStringNotContainsString('ひみつのメモ', (string) $body, $path);
            }
            $this->assertNull(Group::find($channel->id));
        }

        // ログインの無い所（コマンドなど）からも、管理画面からも出ない。本人が管理者でも管理画面には出ない
        $this->app['auth']->forgetGuards();
        $this->assertNull(Group::find($channel->id));
        $this->artisan('priv8:group:list')->doesntExpectOutputToContain('プライベートチャンネル')->assertSuccessful();
        $this->actingAs($this->hanako);
        $this->assertNotNull(Group::find($channel->id));
        $this->assertStringNotContainsString($stored, (string) json_encode((new GroupList)->toProps(request()), JSON_UNESCAPED_UNICODE));
    }

    public function test_the_owner_uses_it_in_flow_only_and_cannot_open_it_up(): void
    {
        $channel = $this->channelOf($this->hanako);
        $this->actingAs($this->hanako);

        $this->get("/groups/{$channel->id}")->assertRedirect("/flow/{$channel->id}");
        $this->get("/groups/{$channel->id}/talk?m=5")->assertRedirect("/flow/{$channel->id}?m=5");
        foreach (['quit', 'delete', 'members/transfer', 'members/appoint', 'join', 'members/priv8-add'] as $action) {
            $this->post("/groups/{$channel->id}/{$action}", ['member_id' => $this->taro->id])->assertNotFound();
        }
        $this->get("/groups/edit?id={$channel->id}")->assertNotFound();
        $this->post('/groups/edit', ['id' => $channel->id, 'name' => 'x', 'topic_read_access' => 'everyone'])->assertNotFound();

        // 画面を通らない所でも
        GroupMember::query()->create(['group_id' => $channel->id, 'member_id' => $this->taro->id, 'role' => GroupRole::Member]);
        $channel->update(['is_default' => true]);
        $this->assertSame([$this->hanako->id], GroupMember::query()->where('group_id', $channel->id)->pluck('member_id')->all());
        $this->assertFalse((bool) DB::table('groups')->where('id', $channel->id)->value('is_default'));
    }

    public function test_a_notification_stays_and_leaves_a_receipt_without_the_body(): void
    {
        $diary = $this->comment($this->taro, $this->hanako);

        $this->assertSame(1, $this->hanako->notifications()->where('type', DiaryCommentedNotification::class)->whereNull('read_at')->count());
        $channel = PrivateChannels::of($this->hanako);
        $this->assertNotNull($channel);
        $messages = $this->messages($channel);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString($this->taro->name, $messages[0]->body);
        $this->assertStringNotContainsString('ひみつの感想', $messages[0]->body);
        $this->assertStringContainsString("/diary/{$diary->id}", $messages[0]->body);

        $this->actingAs($this->hanako)->getJson("/groups/{$channel->id}/talk/messages")->assertOk()
            ->assertJsonPath('messages.0.receipt.url', "/diary/{$diary->id}#comment-{$diary->comments()->sole()->id}")
            ->assertJsonPath('messages.0.author', null)
            ->assertJsonPath('messages.0.canDelete', true);
        // 太郎の控えにはならない
        $this->assertNull(PrivateChannels::of($this->taro));
    }

    public function test_a_direct_message_receipt_carries_what_it_says(): void
    {
        $this->actingAs($this->taro)->post("/messages/{$this->hanako->id}", ['body' => 'ひみつの本文'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->hanako->notifications()->where('type', DirectMessageReceivedNotification::class)->count());

        $messages = $this->messages($this->channelOf($this->hanako));
        $this->assertCount(1, $messages);
        $this->assertStringContainsString($this->taro->name, $messages[0]->body);
        $this->assertStringContainsString('ひみつの本文', $messages[0]->body);
        $this->actingAs($this->hanako)->getJson("/groups/{$messages[0]->group_id}/talk/messages")->assertOk()
            ->assertJsonPath('messages.0.receipt.text', 'ひみつの本文');
        // 送った側にも、ほかの人・管理者にも出ない
        $this->assertNull(PrivateChannels::of($this->taro));
        $admin = Member::factory()->administrator()->create();
        $this->actingAs($admin)->getJson("/groups/{$messages[0]->group_id}/talk/messages")->assertNotFound();
    }

    public function test_a_very_long_direct_message_is_cut(): void
    {
        $dm = DirectMessage::create(['sender_id' => $this->taro->id, 'subject' => '件名', 'body' => str_repeat('あ', KeepReceipt::TEXT_MAX + 5), 'is_draft' => false]);
        $dm->recipients()->create(['recipient_id' => $this->hanako->id]);
        $this->hanako->notify(new DirectMessageReceivedNotification($this->taro, $dm));

        $body = $this->messages($this->channelOf($this->hanako))[0]->body;
        $this->assertStringContainsString("件名\nあ", $body);
        $this->assertSame(KeepReceipt::TEXT_MAX - mb_strlen("件名\n"), mb_substr_count(str_replace($this->taro->name, '', $body), 'あ')); // 名前はでたらめなので、「あ」が入ることがある
        $this->assertStringEndsWith('…', $body);
    }

    public function test_a_reaction_leaves_a_receipt(): void
    {
        $group = Group::factory()->create();
        foreach ([$this->hanako, $this->taro] as $m) {
            GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $m->id]);
        }
        $mine = GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $this->hanako->id]);
        $this->actingAs($this->taro)->postJson("/groups/{$group->id}/talk/messages/{$mine->id}/reactions", ['emoji' => '👍'])->assertSuccessful();

        $this->assertSame(1, $this->hanako->notifications()->count());
        $this->assertCount(1, $this->messages($this->channelOf($this->hanako)));
    }

    public function test_it_never_shows_as_unread_and_never_notifies(): void
    {
        $ai = Member::factory()->aiAccount($this->hanako)->create();
        $channel = $this->channelOf($this->hanako);
        $this->actingAs($this->hanako)->postJson("/flow/private/ais/{$ai->id}", ['invited' => true])->assertOk()->assertJsonPath('ais.0.invited', true);
        $memo = $this->postJson("/groups/{$channel->id}/talk", ['body' => 'メモ'])->assertCreated()->json('message.id') ?? $this->messages($channel)[0]->id;
        DB::table('member_notification_settings')->delete();

        $this->comment($this->taro, $this->hanako);
        $handle = "@{$this->hanako->name}";
        $this->actingAs($ai)->postJson("/groups/{$channel->id}/talk", [
            'body' => "{$handle} できました", 'reply_to_message_id' => $memo,
            'mentions' => [['member_id' => $this->hanako->id, 'offset' => 0, 'length' => mb_strlen($handle)]],
        ])->assertCreated();
        $this->postJson("/groups/{$channel->id}/talk/messages/{$memo}/reactions", ['emoji' => '👍'])->assertSuccessful();

        // ベルにあるのは日記のコメントの1件だけ。控えも1件だけ（控えが控えを生まない）
        $this->assertSame(1, $this->hanako->notifications()->count());
        $this->assertCount(3, $this->messages($channel));
        $this->assertSame(0, app(CountGroupsWithUnreadTalk::class)($this->hanako));
        $this->actingAs($this->hanako)->get("/flow/{$channel->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('channelUnread', [])
            ->where('unreadSnapshot', fn ($s) => $s === null || $s['count'] === 0));
    }

    public function test_only_ones_own_ai_can_be_invited_and_it_reads_and_writes(): void
    {
        $channel = $this->channelOf($this->hanako);
        $this->comment($this->taro, $this->hanako);
        $ai = Member::factory()->aiAccount($this->hanako)->create();
        $theirs = Member::factory()->aiAccount($this->taro)->create();

        $this->actingAs($this->hanako);
        $this->postJson("/flow/private/ais/{$theirs->id}", ['invited' => true])->assertNotFound();
        $this->postJson("/flow/private/ais/{$this->taro->id}", ['invited' => true])->assertNotFound();

        $this->mcp($ai);
        OpenPneServer::tool(ReadTalkMessagesTool::class, ['group_id' => $channel->id])->assertHasErrors();

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->hanako, 'member')->postJson("/flow/private/ais/{$ai->id}", ['invited' => true])->assertOk();

        $this->mcp($ai);
        OpenPneServer::tool(ListTalkRoomsTool::class)->assertOk()->assertSee('プライベートチャンネル');
        OpenPneServer::tool(ReadTalkMessagesTool::class, ['group_id' => $channel->id])->assertOk()->assertSee('receipt');
        OpenPneServer::tool(PostTalkMessageTool::class, ['group_id' => $channel->id, 'body' => 'まとめました'])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->hanako, 'member')->postJson("/flow/private/ais/{$ai->id}", ['invited' => false])->assertOk()->assertJsonPath('ais.0.invited', false);
        $this->mcp($ai);
        OpenPneServer::tool(ReadTalkMessagesTool::class, ['group_id' => $channel->id])->assertHasErrors();
    }

    public function test_a_memo_naming_a_group_tells_nobody(): void
    {
        $group = Group::factory()->create(['name' => 'DBK']);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $this->hanako->id, 'role' => GroupRole::Admin]);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $this->taro->id]);
        $channel = $this->channelOf($this->hanako);

        $this->actingAs($this->hanako)->postJson("/groups/{$channel->id}/talk", ['body' => '@DBK に出す文の下書き'])->assertCreated();
        $this->assertSame(0, $this->taro->notifications()->count());
    }

    public function test_withdrawing_removes_the_channel_whoever_does_it(): void
    {
        $admin = Member::factory()->administrator()->create();
        foreach ([[$this->hanako, null], [$this->taro, $admin]] as [$member, $actor]) {
            $ai = Member::factory()->aiAccount($member)->create();
            $channel = $this->channelOf($member);
            $this->actingAs($member);
            PrivateChannels::setAi($member, $ai, true);
            $this->actingAs($actor ?? $member);

            app(WithdrawMember::class)($member, $actor);

            $this->assertSame(0, DB::table('groups')->where('id', $channel->id)->count());
            $this->assertSame(0, DB::table('group_messages')->where('group_id', $channel->id)->count());
            $this->assertNull(Member::find($member->id));
            $this->assertSame(0, DB::table('members')->where('id', $ai->id)->count());
        }
    }

    public function test_deleting_an_invited_ai_leaves_the_channel(): void
    {
        $ai = Member::factory()->aiAccount($this->hanako)->create();
        $channel = $this->channelOf($this->hanako);
        $this->actingAs($this->hanako);
        PrivateChannels::setAi($this->hanako, $ai, true);

        app(WithdrawMember::class)($ai);

        $this->assertTrue($channel->is(PrivateChannels::of($this->hanako)));
        $this->assertSame([$this->hanako->id], GroupMember::query()->where('group_id', $channel->id)->pluck('member_id')->all());
    }
}
