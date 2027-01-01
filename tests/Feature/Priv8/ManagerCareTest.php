<?php

namespace Tests\Feature\Priv8;

use App\Features\AiAccount\Actions\CreateAiAccount;
use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Priv8Manager\Care\ManagerCare;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\Welcome\ManagerTopic;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: 管理人が、新しい人を出迎え、頼まれたら毎日見回る（manager-care、App\Features\Priv8Manager\Care\ManagerCare） */
class ManagerCareTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    private Member $ai;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'openpne.surface_mode' => 'modern_default', 'priv8.manager_ask' => true, 'priv8.manager_power' => false, 'priv8.ai_manager' => true,
            'priv8.manager_room' => true, 'priv8.manager_local' => true, 'priv8.manager_care' => true]);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->owner = Member::factory()->create(['name' => 'さくら']);
        $this->owner->forceFill(['admin_granted_at' => now()])->save();
        $this->ai = app(CreateAiAccount::class)($this->owner, ManagerDesk::NAME);
        $this->artisan('priv8:manager:room', ['step' => 'start', '--member' => $this->owner->id, '--ai' => $this->ai->id])->assertSuccessful();
    }

    private function care(): ManagerCare
    {
        return app(ManagerCare::class);
    }

    /** @return list<string> */
    private function said(): array
    {
        return GroupTopicComment::query()->where('group_topic_id', ManagerTopic::topic()?->getKey())->orderBy('id')->pluck('body')->all();
    }

    public function test_only_people_who_join_later_are_welcomed_and_only_once(): void
    {
        $this->assertSame([], $this->care()->greet());
        Group::factory()->create(['name' => '写真好き']);
        $new = Member::factory()->create(['name' => 'はる']);
        Group::factory()->create(['name' => '全員の部屋'])->members()->create(['member_id' => $new->getKey(), 'role' => GroupRole::Member]);
        app(CreateAiAccount::class)($new, 'はるのAI');
        Member::factory()->create(['is_login_rejected' => true]);

        $this->assertSame([$new->id], $this->care()->greet());
        $this->assertSame([], $this->care()->greet());
        [$welcome, $offer] = $this->said();
        $this->assertStringStartsWith('ようこそ', $welcome);
        $this->assertStringContainsString('「写真好き」', $welcome);
        $this->assertStringNotContainsString('「全員の部屋」', $welcome); // もう入っているグループには誘わない
        $this->assertStringStartsWith('仲間が増えてきましたね', $offer);
        $this->assertStringEndsWith("\n\n@はる", $welcome);
        $this->assertStringEndsWith("\n\n@さくら", $offer);
        $this->assertTrue($new->notifications()->exists());
        $this->assertSame([0, 0], [Diary::query()->count(), DirectMessage::query()->count()]);

        // 見回りの話は一度だけ
        Member::factory()->create();
        $this->care()->greet();
        $this->assertCount(3, $this->said());
    }

    /** 2027-01-01: 12 人が続けて入ったら、出迎えのたびに、前からいる全員に知らせが届いた */
    public function test_a_welcome_is_notified_only_to_the_one_who_joined(): void
    {
        $this->care()->greet();
        $first = Member::factory()->create();
        $this->care()->greet();
        $before = $this->owner->notifications()->count();
        $second = Member::factory()->create();
        $this->care()->greet();
        $this->assertSame([1, 1, $before], [$first->notifications()->count(), $second->notifications()->count(), $this->owner->notifications()->count()]);
        $this->assertSame('group', $second->notifications()->sole()->data['reason']);
    }

    public function test_people_who_joined_while_greeting_was_off_are_not_called_afterwards(): void
    {
        $this->care()->greet();
        $this->artisan('priv8:manager:care', ['step' => 'switch', 'what' => 'greet', 'value' => 'off'])->assertSuccessful();
        Member::factory()->create();
        $this->assertSame([], $this->care()->greet());
        $this->care()->put('greet', true);
        $this->assertSame([], $this->care()->greet());
        $this->assertSame([], $this->said());
    }

    public function test_a_round_waits_to_be_asked_and_reads_only_what_every_member_may_see(): void
    {
        $friend = Member::factory()->create();
        DB::table('friendships')->insert([['member_id' => $this->ai->id, 'friend_id' => $friend->id, 'created_at' => now()], ['member_id' => $friend->id, 'friend_id' => $this->ai->id, 'created_at' => now()]]);
        $blocker = Member::factory()->create();
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->id, 'blocked_id' => $this->ai->id, 'created_at' => now()]);
        $closed = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        DB::table('group_members')->insert(['group_id' => $closed->id, 'member_id' => $this->ai->id, 'role' => GroupRole::Member->value, 'created_at' => now(), 'updated_at' => now()]);
        Diary::factory()->create(['member_id' => $friend->id, 'body' => 'みんなへ', 'visibility' => Visibility::Members]);
        Diary::factory()->create(['member_id' => $friend->id, 'body' => 'フレンドへ', 'visibility' => Visibility::Friends]);
        Diary::factory()->create(['member_id' => $blocker->id, 'body' => '拒んだ人', 'visibility' => Visibility::Members]);
        TimelinePost::factory()->create(['member_id' => $friend->id, 'body' => 'ひとこと', 'visibility' => Visibility::Members]);
        TimelinePost::factory()->create(['member_id' => $friend->id, 'body' => 'ないしょ', 'visibility' => Visibility::Private]);
        GroupTopic::factory()->create(['member_id' => $friend->id, 'body' => 'だれでも読める']);
        GroupTopic::factory()->create(['group_id' => $closed->id, 'member_id' => $friend->id, 'body' => '参加者だけ']);

        $this->assertNull($this->care()->rounds());
        $this->care()->put('rounds', true);
        $prompt = (string) $this->care()->rounds();
        foreach (['みんなへ', 'ひとこと', 'だれでも読める'] as $open) {
            $this->assertStringContainsString($open, $prompt);
        }
        foreach (['フレンドへ', '拒んだ人', 'ないしょ', '参加者だけ', '管理人への頼みごと', 'どんな SNS にしますか'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $prompt);
        }
    }

    public function test_what_a_round_finds_is_told_to_the_owner_alone_and_nothing_is_deleted(): void
    {
        $by = Member::factory()->create(['name' => 'ゆうと']);
        Diary::factory()->create(['member_id' => $by->id, 'body' => 'ふつうの日記', 'visibility' => Visibility::Members]);
        $bad = Diary::factory()->create(['member_id' => $by->id, 'body' => '必ずもうかる話', 'visibility' => Visibility::Members]);
        $this->care()->put('rounds', true);
        $this->care()->rounds();
        $this->assertSame(1, $this->care()->report('{"found":[{"n":2,"why":"もうけ話の宣伝"},{"n":99,"why":"無い番号"}]}'));

        $said = $this->said();
        $this->assertCount(1, $said);
        $this->assertStringStartsWith('見回りをしました', $said[0]);
        $this->assertStringNotContainsString('ゆうと', $said[0]);
        $this->assertStringNotContainsString("/diary/{$bad->id}", $said[0]);
        $this->assertSame(2, Diary::query()->count());

        $this->actingAs($by)->get('/priv8/manager/rounds')->assertNotFound();
        $this->actingAs($this->owner)->get('/priv8/manager/rounds')->assertInertia(fn (AssertableInertia $page) => $page->component('priv8/manager-rounds')
            ->has('found', 1)->where('found.0.why', 'もうけ話の宣伝')->where('found.0.author', 'ゆうと'));

        // 同じものは二度見ない。その日はもう見ない。狭めた書き込みは結果からも消える
        $this->assertNull($this->care()->rounds());
        Diary::factory()->create(['member_id' => $by->id, 'visibility' => Visibility::Members]);
        $this->assertNull($this->care()->rounds());
        $this->travel(1)->days();
        $this->assertNotNull($this->care()->rounds());
        $bad->update(['visibility' => Visibility::Friends]);
        $this->assertSame([], $this->care()->found());
    }

    public function test_an_answer_that_cannot_be_read_does_not_skip_the_posts(): void
    {
        Diary::factory()->create(['body' => '読まれるまで残る', 'visibility' => Visibility::Members]);
        $this->care()->put('rounds', true);
        foreach (range(1, 3) as $_) {
            $this->assertStringContainsString('読まれるまで残る', (string) $this->care()->rounds());
            $this->assertNull($this->care()->report(''));
        }
        $this->assertNull($this->care()->rounds()); // 三度しくじったら、その日はやめる
        $this->travel(1)->days();
        $this->assertStringContainsString('読まれるまで残る', (string) $this->care()->rounds());
        $this->assertSame(0, $this->care()->report('{"found": []}'));
        $this->assertSame([], $this->said());
    }

    public function test_when_off_nobody_is_called_and_the_page_is_not_there(): void
    {
        $this->care()->greet();
        config(['priv8.manager_care' => false]);
        Member::factory()->create();
        $this->assertSame([], $this->care()->greet());
        $this->artisan('priv8:manager:care', ['step' => 'rounds'])->assertFailed();
        $this->actingAs($this->owner)->get('/priv8/manager/rounds')->assertNotFound();
    }
}
