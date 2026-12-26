<?php

namespace Tests\Feature\Priv8;

use App\Features\Notifications\NotificationKindLabel;
use App\Features\Priv8Flow\FlowReplyNotification;
use App\Features\Priv8Flow\FlowSearch;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: Discord に近い見た目のフロー（/flow、App\Features\Priv8Flow\FlowController）。 */
class FlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
    }

    public function test_a_member_sees_their_groups_and_the_open_groups_members(): void
    {
        $fishing = Group::factory()->create(['name' => '釣りクラブ']);
        $camp = Group::factory()->create(['name' => 'キャンプ']);
        Group::factory()->create(['name' => '入っていない']);
        $me = Member::factory()->create(['name' => '太郎']);
        $hanako = Member::factory()->create(['name' => '花子']);
        foreach ([[$fishing, $me], [$camp, $me], [$fishing, $hanako]] as [$g, $m]) {
            GroupMember::factory()->create(['group_id' => $g->id, 'member_id' => $m->id]);
        }

        $this->actingAs($me)->get('/flow')->assertRedirect("/flow/{$fishing->id}");

        $this->actingAs($me)->get("/flow/{$fishing->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('priv8/flow')
            ->where('sections', fn ($sections) => collect($sections)->pluck('groups.*.name')->all() === [['釣りクラブ', 'キャンプ']])
            ->where('canArrange', false)
            ->missing('arrangeable')
            ->where('current.name', '釣りクラブ')
            ->where('current.canPost', true)
            ->has('members', 2)
            ->has('reactionVocabulary'));
    }

    public function test_the_members_start_with_the_viewer_then_go_by_name(): void
    {
        // 左のペインのメンバーの丸（priv8-flow-left-pane）。ログイン中の人が先頭、あとは名前の順
        $group = Group::factory()->create();
        $me = Member::factory()->create(['name' => '山田']);
        foreach ([Member::factory()->create(['name' => '高橋']), $me, Member::factory()->create(['name' => '佐藤'])] as $m) {
            GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $m->id]);
        }
        Member::factory()->create(['name' => '入っていない']);

        $this->actingAs($me)->get("/flow/{$group->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('members', fn ($members) => collect($members)->pluck('name')->all() === ['山田', '佐藤', '高橋']));
    }

    public function test_every_page_knows_which_groups_open_in_flow(): void
    {
        $joined = Group::factory()->create();
        Group::factory()->create();
        $me = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $joined->id, 'member_id' => $me->id]);

        // #グループ名 のリンクとメニュー（components/group-tag-text）が使う
        config(['openpne.surface_mode' => 'modern_default']);
        $this->actingAs($me)->get('/')->assertInertia(fn (AssertableInertia $p) => $p->where('priv8FlowGroupIds', [$joined->id]));

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->actingAs($me)->get('/')->assertInertia(fn (AssertableInertia $p) => $p->where('priv8FlowGroupIds', []));
    }

    public function test_a_missing_group_is_not_found_and_guests_must_sign_in(): void
    {
        $this->actingAs(Member::factory()->create())->get('/flow/999999')->assertNotFound();
        auth()->logout();
        $group = Group::factory()->create();
        $this->get("/flow/{$group->id}")->assertRedirect();
    }

    public function test_the_screen_is_off_with_group_talk(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->actingAs(Member::factory()->create())->get('/flow')->assertNotFound();
    }

    public function test_members_see_their_channels_in_the_administrators_categories(): void
    {
        [$a, $b, $c, $hidden] = Group::factory()->count(4)->sequence(['name' => 'A'], ['name' => 'B'], ['name' => 'C'], ['name' => '入っていない'])->create();
        $me = Member::factory()->create();
        foreach ([$a, $b, $c] as $g) {
            GroupMember::factory()->create(['group_id' => $g->id, 'member_id' => $me->id]);
        }
        $admin = Member::factory()->administrator()->create();

        $this->actingAs($admin)->post('/flow/layout', [
            'uncategorized' => [$c->id],
            'categories' => [
                ['id' => null, 'name' => '  趣味  ', 'groupIds' => [$hidden->id, $b->id]],
                ['id' => null, 'name' => '空', 'groupIds' => []],
            ],
        ])->assertRedirect();

        $this->actingAs($me)->get('/flow')->assertRedirect("/flow/{$c->id}");
        $this->actingAs($me)->get("/flow/{$a->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('sections', fn ($sections) => collect($sections)->map(fn ($s) => [$s['name'], collect($s['groups'])->pluck('name')->all()])->all() === [
                // 置き場所のない A は、カテゴリーの外の最後。空のカテゴリーと見えないグループは出さない
                ['', ['C', 'A']],
                ['趣味', ['B']],
            ]));

        // 管理者には、並べ替えを開いたときだけ、空のカテゴリーも含めたサイトのすべてのグループが届く
        $this->actingAs($admin)->get("/flow/{$a->id}", [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) Inertia::getVersion(),
            'X-Inertia-Partial-Component' => 'priv8/flow',
            'X-Inertia-Partial-Data' => 'arrangeable',
        ])->assertJsonPath('props.arrangeable.1.name', '趣味')
            ->assertJsonPath('props.arrangeable.1.groups.0.name', '入っていない')
            ->assertJsonPath('props.arrangeable.2.groups', []);
    }

    public function test_saving_again_renames_keeps_and_removes_categories(): void
    {
        [$a, $b] = Group::factory()->count(2)->create();
        $admin = Member::factory()->administrator()->create();
        $this->actingAs($admin)->post('/flow/layout', ['uncategorized' => [], 'categories' => [
            ['id' => null, 'name' => '一', 'groupIds' => [$a->id]],
            ['id' => null, 'name' => '二', 'groupIds' => [$b->id]],
        ]]);
        $one = DB::table('priv8_flow_categories')->where('name', '一')->value('id');

        $this->actingAs($admin)->post('/flow/layout', ['uncategorized' => [$a->id], 'categories' => [
            ['id' => $one, 'name' => 'いち', 'groupIds' => [$b->id, 999999]],
        ]])->assertRedirect();

        $this->assertSame(['いち'], DB::table('priv8_flow_categories')->pluck('name')->all());
        $this->assertSame($one, DB::table('priv8_flow_categories')->value('id'));
        $this->assertSame([[$a->id, null], [$b->id, $one]], DB::table('priv8_flow_channels')->orderBy('group_id')->get()->map(fn ($r) => [$r->group_id, $r->category_id])->all());
    }

    public function test_category_names_are_kept_as_typed_and_only_emoji_are_refused(): void
    {
        $admin = Member::factory()->administrator()->create();
        $save = fn (array $categories) => $this->actingAs($admin)->post('/flow/layout', ['uncategorized' => [], 'categories' => $categories]);
        $names = ['camp', 'Camp', 'CAMP', 'Art & Music / 2027 ★', str_repeat('長', 60)];

        $save(array_map(fn (string $n) => ['id' => null, 'name' => $n, 'groupIds' => []], $names))->assertSessionHasNoErrors();
        $this->assertSame($names, DB::table('priv8_flow_categories')->orderBy('position')->pluck('name')->all());

        $save([['id' => null, 'name' => 'Camp 🔥', 'groupIds' => []]])->assertSessionHasErrors(['categories.0.name' => '名前に絵文字は使えません。']);
        $this->assertSame(5, DB::table('priv8_flow_categories')->count());
    }

    public function test_a_category_that_already_has_an_emoji_does_not_block_arranging(): void
    {
        $admin = Member::factory()->administrator()->create();
        $old = DB::table('priv8_flow_categories')->insertGetId(['name' => '🔥 Fire', 'position' => 0]);
        $save = fn (?int $id, string $name) => $this->actingAs($admin)->post('/flow/layout', ['uncategorized' => [], 'categories' => [
            ['id' => null, 'name' => 'Camp', 'groupIds' => []], ['id' => $id, 'name' => $name, 'groupIds' => []],
        ]]);

        $save($old, '🔥 Fire')->assertSessionHasNoErrors();
        $this->assertSame(['Camp', '🔥 Fire'], DB::table('priv8_flow_categories')->orderBy('position')->pluck('name')->all());
        $save($old, '🔥 Fires')->assertSessionHasErrors('categories.1.name');
        $save(null, '🔥 Fire')->assertSessionHasErrors('categories.1.name');
    }

    public function test_only_administrators_may_arrange(): void
    {
        $this->actingAs(Member::factory()->create())
            ->post('/flow/layout', ['uncategorized' => [], 'categories' => []])
            ->assertForbidden();
        $this->assertSame(0, DB::table('priv8_flow_categories')->count());
    }

    public function test_channels_carry_the_talk_unread_and_mentions_and_reading_clears_them(): void
    {
        [$quiet, $busy, $muted] = Group::factory()->count(3)->create();
        $me = Member::factory()->create();
        $hanako = Member::factory()->create();
        foreach ([$quiet, $busy, $muted] as $g) {
            GroupMember::factory()->create([
                'group_id' => $g->id, 'member_id' => $me->id,
                'talk_read_at' => now()->subDay(), 'talk_read_message_id' => 0,
                'talk_notify_level' => $g->is($muted) ? 'mentions' : null,
            ]);
        }
        $mine = GroupMessage::factory()->create(['group_id' => $busy->id, 'member_id' => $me->id, 'created_at' => now()->subMinutes(5)]);
        GroupMessage::factory()->create(['group_id' => $busy->id, 'member_id' => $hanako->id, 'created_at' => now()->subMinutes(2)]);
        // 自分への返信はメンションと同じに数える（JoinedTalkRooms）
        GroupMessage::factory()->create(['group_id' => $busy->id, 'member_id' => $hanako->id, 'in_reply_to_id' => $mine->id, 'created_at' => now()->subMinute()]);
        GroupMessage::factory()->create(['group_id' => $muted->id, 'member_id' => $hanako->id, 'created_at' => now()->subMinute()]);

        $this->actingAs($me)->get("/flow/{$quiet->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('channelUnread', fn ($rows) => collect($rows)->sortBy('id')->values()->all() === [
                ['id' => $busy->id, 'unread' => 2, 'mentions' => 1, 'muted' => false],
                ['id' => $muted->id, 'unread' => 1, 'mentions' => 0, 'muted' => true],
            ]));

        // 画面は既存のトークの既読（POST /groups/{id}/talk/read）を送る
        $this->actingAs($me)->postJson("/groups/{$busy->id}/talk/read")->assertNoContent();
        $this->actingAs($me)->get("/flow/{$quiet->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('channelUnread', [['id' => $muted->id, 'unread' => 1, 'mentions' => 0, 'muted' => true]]));
    }

    public function test_muting_a_channel_from_flow_is_the_talk_mute(): void
    {
        [$a, $b] = Group::factory()->count(2)->create();
        $me = Member::factory()->create();
        foreach ([$a, $b] as $g) {
            GroupMember::factory()->create(['group_id' => $g->id, 'member_id' => $me->id]);
        }

        $this->actingAs($me)->get("/flow/{$a->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('mutedChannels', []));

        // 中身は上流のトークのグループごとの通知の設定。トークの画面・通知にそのまま効く
        $this->actingAs($me)->postJson("/groups/{$b->id}/talk/notify", ['level' => 'mentions'])->assertNoContent();
        $this->actingAs($me)->get("/flow/{$a->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('mutedChannels', [$b->id]));
        $this->assertSame('mentions', GroupMember::query()->where('group_id', $b->id)->where('member_id', $me->id)->toBase()->value('talk_notify_level'));

        $this->actingAs($me)->postJson("/groups/{$b->id}/talk/notify", ['level' => null])->assertNoContent();
        $this->actingAs($me)->get("/flow/{$a->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('mutedChannels', []));
    }

    public function test_a_reply_notifies_the_author_of_the_message_it_answers(): void
    {
        Notification::fake();
        $group = Group::factory()->create();
        [$hanako, $taro, $jiro] = Member::factory()->count(3)->create();
        foreach ([$hanako, $taro, $jiro] as $m) {
            GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $m->id, 'talk_notify_level' => $m->is($hanako) ? 'mentions' : null]);
        }
        $parent = GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $hanako->id]);

        // 花子はミュートしていても、返信は届く（メンションと同じ）
        $this->actingAs($taro)->postJson("/groups/{$group->id}/talk", ['body' => 'それいいね', 'reply_to_message_id' => $parent->id])->assertCreated();
        Notification::assertSentTo($hanako, FlowReplyNotification::class, function (FlowReplyNotification $n) use ($hanako, $taro) {
            $data = $n->toArray($hanako);

            return $n->author->is($taro) && $data['kind'] === 'group_talk_mention' && $data['reason'] === 'reply'
                && $n->databaseType($hanako) === GroupTalkMentionedNotification::class;
        });
        Notification::assertNotSentTo($jiro, FlowReplyNotification::class);

        // 通知を押すと Flow のそのメッセージが開く
        $reply = GroupMessage::query()->where('in_reply_to_id', $parent->id)->sole();
        $row = $hanako->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => GroupTalkMentionedNotification::class,
            'data' => (new FlowReplyNotification($taro, $reply))->toArray($hanako),
        ]);
        $this->actingAs($hanako)->post("/notifications/{$row->id}/open")->assertRedirect("/flow/{$group->id}?m={$reply->id}");
        $this->assertStringContainsString('replied', NotificationKindLabel::for('group_talk_mention', 'reply', '太郎'));
        $this->assertStringContainsString('mentioned', NotificationKindLabel::for('group_talk_mention', null, '太郎'));
    }

    public function test_a_reply_to_yourself_or_with_a_mention_sends_no_second_notification(): void
    {
        Notification::fake();
        $group = Group::factory()->create();
        [$hanako, $taro] = Member::factory()->count(2)->create();
        foreach ([$hanako, $taro] as $m) {
            GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $m->id]);
        }
        $own = GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $taro->id]);
        $hers = GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $hanako->id]);

        $this->actingAs($taro)->postJson("/groups/{$group->id}/talk", ['body' => '追記', 'reply_to_message_id' => $own->id])->assertCreated();
        $body = "@{$hanako->name} 了解";
        $this->actingAs($taro)->postJson("/groups/{$group->id}/talk", [
            'body' => $body, 'reply_to_message_id' => $hers->id,
            'mentions' => [['member_id' => $hanako->id, 'offset' => 0, 'length' => mb_strlen("@{$hanako->name}")]],
        ])->assertCreated();

        Notification::assertNotSentTo($taro, FlowReplyNotification::class);
        Notification::assertNotSentTo($hanako, FlowReplyNotification::class);
        Notification::assertSentTo($hanako, GroupTalkMentionedNotification::class);
    }

    public function test_the_channel_carries_the_read_position_it_opened_on_and_a_message_to_open_at(): void
    {
        $group = Group::factory()->create();
        $other = Group::factory()->create();
        $me = Member::factory()->create();
        $hanako = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $me->id, 'talk_read_at' => now()->subDay(), 'talk_read_message_id' => 0]);
        $first = GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $hanako->id, 'created_at' => now()->subMinutes(2)]);
        GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $hanako->id, 'created_at' => now()->subMinute()]);
        $elsewhere = GroupMessage::factory()->create(['group_id' => $other->id, 'member_id' => $hanako->id]);

        $this->actingAs($me)->get("/flow/{$group->id}?m={$first->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('unreadSnapshot.count', 2)
            ->has('unreadSnapshot.cursor')
            ->where('focus.id', $first->id));

        // ほかのチャンネルのメッセージは開く位置にならない
        $this->actingAs($me)->get("/flow/{$group->id}?m={$elsewhere->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('focus', null));
    }

    public function test_search_finds_words_only_in_channels_the_member_can_see(): void
    {
        [$mine, $theirs] = Group::factory()->count(2)->sequence(['name' => '釣り'], ['name' => '秘密'])->create();
        $me = Member::factory()->create();
        $hanako = Member::factory()->create(['name' => '花子']);
        $jiro = Member::factory()->create(['name' => '次郎']);
        GroupMember::factory()->create(['group_id' => $mine->id, 'member_id' => $me->id]);
        $hit = GroupMessage::factory()->create(['group_id' => $mine->id, 'member_id' => $hanako->id, 'body' => '明日は海で釣りをします']);
        GroupMessage::factory()->create(['group_id' => $mine->id, 'member_id' => $jiro->id, 'body' => '海はいいね']);
        GroupMessage::factory()->create(['group_id' => $mine->id, 'member_id' => $hanako->id, 'body' => '山へ行く']);
        GroupMessage::factory()->create(['group_id' => $theirs->id, 'member_id' => $hanako->id, 'body' => '海の秘密']);

        $this->actingAs($me)->getJson('/flow/search?q='.urlencode('海'))->assertOk()
            ->assertJsonCount(2, 'results')
            ->assertJsonPath('hasMore', false);

        $this->actingAs($me)->getJson('/flow/search?q='.urlencode('海　from:花'))->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $hit->id)
            ->assertJsonPath('results.0.groupName', '釣り')
            ->assertJsonPath('results.0.author.name', '花子');

        // チャンネルを絞る・見られないチャンネルを指しても漏れない
        $this->actingAs($me)->getJson("/flow/search?group={$theirs->id}&q=".urlencode('海'))->assertJsonCount(0, 'results');
        // % や _ は字として探す。空の検索は何も返さない
        $this->actingAs($me)->getJson('/flow/search?q=%25')->assertJsonCount(0, 'results');
        $this->actingAs($me)->getJson('/flow/search?q=')->assertJsonCount(0, 'results');
    }

    public function test_search_goes_on_to_older_results_without_gaps(): void
    {
        [$group, $theirs] = Group::factory()->count(2)->create();
        $me = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $me->id]);
        // 同じ時刻の書き込みがページの境目をまたぐ
        $ids = GroupMessage::factory()->count(60)->create(['group_id' => $group->id, 'member_id' => $me->id, 'body' => '海', 'created_at' => '2026-11-01 12:00:00'])->modelKeys();
        GroupMessage::factory()->count(5)->create(['group_id' => $group->id, 'member_id' => $me->id, 'body' => '山', 'created_at' => '2026-10-01 12:00:00']);
        GroupMessage::factory()->create(['group_id' => $theirs->id, 'body' => '海の秘密', 'created_at' => '2026-10-01 12:00:00']);

        $seen = [];
        $next = null;
        foreach ([true, true, false] as $hasMore) {
            $page = $this->actingAs($me)->getJson('/flow/search?'.http_build_query(['q' => '海', 'before' => $next]))->assertOk()->assertJsonPath('hasMore', $hasMore);
            $seen = [...$seen, ...$page->json('results.*.id')];
            $next = $page->json('next');
            // 見ている間に届いても、続きはずれない
            GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $me->id, 'body' => '海', 'created_at' => '2026-12-01 12:00:00']);
        }

        $this->assertNull($next);
        $this->assertSame(array_reverse($ids), $seen);
    }

    public function test_search_shows_the_part_of_the_body_around_the_word(): void
    {
        $this->assertSame('明日は海へ行く', FlowSearch::excerpt('明日は海へ行く', ['海']));
        $this->assertSame('…'.str_repeat('あ', FlowSearch::LEAD).'海へ', FlowSearch::excerpt(str_repeat('あ', 900).'海へ', ['海']));
        $this->assertSame("…b\nc\nd\n海", FlowSearch::excerpt("\nb\nc\nd\n海", ['海']));
        // 語で探していないときは頭から
        $this->assertSame(str_repeat('あ', FlowSearch::EXCERPT), FlowSearch::excerpt(str_repeat('あ', 900), []));
        $this->assertStringStartsWith('🔔 …', FlowSearch::excerpt('🔔 '.str_repeat('あ', 900).'海', ['海']));
    }

    public function test_search_by_date(): void
    {
        $group = Group::factory()->create();
        $me = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $me->id]);
        GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $me->id, 'body' => '古い', 'created_at' => '2026-11-01 12:00:00']);
        $new = GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $me->id, 'body' => '新しい', 'created_at' => '2026-12-02 12:00:00']);

        $this->actingAs($me)->getJson('/flow/search?q='.urlencode('after:2026-12-01'))
            ->assertJsonCount(1, 'results')->assertJsonPath('results.0.id', $new->id);
        $this->actingAs($me)->getJson('/flow/search?q='.urlencode('before:2026-12-01'))
            ->assertJsonCount(1, 'results')->assertJsonPath('results.0.body', '古い');
    }
}
