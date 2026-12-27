<?php

namespace Tests\Feature\Priv8;

use App\Features\AiAccount\Actions\CreateAiAccount;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Features\Priv8Manager\Welcome\ManagerTopic;
use App\Features\Priv8Nav\NavMenu;
use App\Features\Priv8Site\SiteApps;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: この SNS を入れた AI が、管理人室のトピックだけで話す（manager-local、App\Features\Priv8Manager\Reader\LocalReader） */
class ManagerLocalTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    private Member $ai;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'openpne.surface_mode' => 'modern_default', 'priv8.manager_ask' => true, 'priv8.manager_power' => false, 'priv8.manager_look' => true, 'priv8.manager_apps' => true,
            'priv8.ai_manager' => true, 'priv8.manager_room' => true, 'priv8.manager_local' => true]);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->owner = Member::factory()->create(['name' => 'オーナー']);
        $this->owner->forceFill(['admin_granted_at' => now()])->save();
        $this->ai = app(CreateAiAccount::class)($this->owner, ManagerDesk::NAME);
    }

    private function start(): void
    {
        $this->artisan('priv8:manager:room', ['step' => 'start', '--member' => $this->owner->id, '--ai' => $this->ai->id])->assertSuccessful();
    }

    private function room(): Group
    {
        return Group::query()->findOrFail(ManagerRoom::id());
    }

    private function topic(): GroupTopic
    {
        return ManagerTopic::topic() ?? $this->fail('管理人と話すトピックがない');
    }

    private function last(): GroupTopicComment
    {
        return GroupTopicComment::query()->orderByDesc('id')->firstOrFail();
    }

    private function write(string $body, ?Member $as = null): void
    {
        $this->actingAs($as ?? $this->owner)->post("/topics/{$this->topic()->id}/comments", ['body' => $body])->assertRedirect();
    }

    /** @return list<string> */
    private function shown(): array
    {
        return array_values(array_filter(array_keys(SiteApps::APPS), SiteApps::on(...)));
    }

    public function test_right_after_the_install_the_owner_is_called_in_a_topic_and_no_app_is_out(): void
    {
        $this->start();

        $this->assertSame([], $this->shown());
        $topic = $this->topic();
        $this->assertSame([$this->room()->id, $this->ai->id, 'どんな SNS にしますか'], [(int) $topic->group_id, (int) $topic->member_id, $topic->name]);
        $this->assertStringStartsWith('オーナー、ようこそ', $topic->body);
        $this->assertStringContainsString('何のコミュニティとして使いますか', $topic->body);
        $this->assertTrue($this->owner->notifications()->exists());
        $this->assertSame([0, 0, 0], [Diary::query()->count(), DirectMessage::query()->count(), GroupMessage::query()->count()]);

        // 初めて来たときは、そのトピックへ。メニューからも戻れる
        $this->actingAs($this->owner)->get('/')->assertRedirect("/topics/{$topic->id}");
        $this->get("/topics/{$topic->id}")->assertInertia(fn (AssertableInertia $page) => $page->component('group/topic/show')->where('priv8ManagerMood', 'idle'));
        $this->get('/')->assertOk();
        $this->assertSame(["/topics/{$topic->id}"], array_column(NavMenu::categories($this->owner)[0]['links'], 'url'));
        $this->get('/stock')->assertNotFound();

        $this->start(); // もう一度呼んでも、二度は話しかけない
        $this->assertSame(1, GroupTopic::query()->count());
    }

    public function test_an_sns_already_in_use_keeps_its_apps_and_only_gets_the_topic(): void
    {
        GroupMessage::factory()->create(['member_id' => $this->owner->id]);
        $before = $this->shown();
        $this->start();
        $this->assertNotSame([], $before);
        $this->assertSame($before, $this->shown());
        $this->assertSame('管理人への頼みごと', $this->topic()->name);
        $this->actingAs($this->owner)->get('/')->assertOk();
    }

    public function test_an_sns_whose_manager_wrote_a_diary_keeps_its_apps(): void
    {
        Diary::factory()->create(['member_id' => $this->ai->id]); // 前の版で入れた SNS
        $before = $this->shown();
        $this->start();
        $this->assertSame($before, $this->shown());
    }

    public function test_the_ai_that_installed_it_answers_in_the_topic(): void
    {
        $this->start();
        $reader = app(LocalReader::class);
        $this->assertNull($reader->next()); // 見張り役が来た

        $this->write('町内会の連絡と行事に使いたいです');
        $this->assertSame('reading', ManagerTopic::mood($this->topic()->id));
        $job = $reader->next();
        $this->assertSame(['room', '町内会の連絡と行事に使いたいです', $this->owner->id, 'topic-comment:'.$this->last()->id], [$job['kind'], $job['body'], $job['member_id'], $job['via']]);
        $this->assertStringContainsString('何のコミュニティとして使いますか', $job['before'][0]['body']);
        $this->assertSame(route('diary.new'), $job['guide']);
        $this->assertNull($reader->next(), '同じ頼みは 1 度だけ');

        $told = $this->owner->notifications()->count();
        $reader->reply($job['id'], '名前を「さくら町内会」にしておきました。');
        $this->assertSame(["名前を「さくら町内会」にしておきました。\n\n@オーナー", $this->ai->id], [$this->last()->body, (int) $this->last()->member_id]);
        $this->assertGreaterThan($told, $this->owner->notifications()->count());
        $this->assertSame('idle', ManagerTopic::mood($this->topic()->id));
        $this->assertSame([0, 0], [DirectMessage::query()->count(), GroupMessage::query()->count()]);
        $this->assertNull($reader->next(), '管理人自身のコメントは頼みではない');

        $this->write('色は緑で');
        $reader->reply($reader->next()['id'], '緑にしました。最初の日記を書いてみませんか。 '.route('diary.new'));
        $this->write('ありがとう');
        $this->assertNull($reader->next()['guide'], '日記を勧めるのは一度だけ');
    }

    public function test_others_can_ask_too_and_talk_to_each_other(): void
    {
        $this->start();
        $reader = app(LocalReader::class);
        $hanako = Member::factory()->create(['name' => '花子']);
        app(ManagerRoom::class)->ensure($hanako);
        $this->write('よろしく');
        $reader->reply($reader->next()['id'], 'こちらこそ。');
        $this->write('@オーナー こんにちは', $hanako);
        $this->assertNull($reader->next());
        $this->write('釣り部を作って', $hanako);
        $reader->reply($reader->next()['id'], '確認します。');
        $this->assertSame("確認します。\n\n@花子", $this->last()->body);
        // 新しいトピックで頼んでもよい
        $this->actingAs($this->owner)->post("/groups/{$this->room()->id}/topics", ['name' => '色のこと', 'body' => '緑にして'])->assertRedirect();
        $job = $reader->next();
        $this->assertSame("色のこと\n緑にして", $job['body']);
        $reader->reply($job['id'], 'しました。');
        $this->assertSame('色のこと', $this->last()->topic->name);
    }

    public function test_the_first_diary_is_answered_in_the_topic_once(): void
    {
        $this->start();
        $diary = Diary::factory()->create(['member_id' => $this->owner->id, 'title' => 'はじめに', 'body' => '写真を見せ合いたい', 'visibility' => Visibility::Members]);
        $job = app(LocalReader::class)->next();
        $this->assertSame(['diary', $diary->id, 'はじめに'], [$job['kind'], $job['id'], $job['title']]);
        Diary::factory()->create(['member_id' => $this->owner->id, 'visibility' => Visibility::Members]);
        $this->assertNull(app(LocalReader::class)->next());

        $told = $this->owner->notifications()->count();
        app(LocalReader::class)->call($this->owner, '日記を読みました。');
        $this->assertSame("日記を読みました。\n\n@オーナー", $this->last()->body);
        $this->assertGreaterThan($told, $this->owner->notifications()->count(), 'まだコメントしていないオーナーにも知らせが届く');
        $this->assertSame(0, $diary->comments()->count());
    }

    public function test_a_diary_only_for_the_owner_is_not_read(): void
    {
        $this->start();
        Diary::factory()->create(['member_id' => $this->owner->id, 'visibility' => Visibility::Private]);
        $this->assertNull(app(LocalReader::class)->next());
    }

    public function test_without_the_ai_the_topic_says_so_and_keeps_what_was_asked(): void
    {
        $this->artisan('priv8:manager:room', ['step' => 'start', '--member' => $this->owner->id, '--ai' => $this->ai->id, '--no-words' => true])->assertSuccessful();
        $this->assertStringContainsString('ここに書かれても返事ができません', $this->topic()->body);
        $this->write('緑にして');
        $this->assertSame('asleep', ManagerTopic::mood($this->topic()->id));
        $this->assertSame('緑にして', app(LocalReader::class)->next()['body']);
    }

    public function test_a_deleted_topic_is_opened_again_when_the_manager_speaks(): void
    {
        $this->start();
        $this->topic()->delete();
        app(LocalReader::class)->call($this->owner, 'お知らせです。');
        $this->assertSame(['管理人への頼みごと', "お知らせです。\n\n@オーナー"], [$this->topic()->name, $this->last()->body]);
    }

    public function test_what_is_written_in_the_room_on_flow_is_answered_there(): void
    {
        $this->start();
        app(LocalReader::class)->next();
        $this->actingAs($this->owner)->postJson("/groups/{$this->room()->id}/talk", ['body' => '地図も使いたい'])->assertSuccessful();
        $job = app(LocalReader::class)->next();
        app(LocalReader::class)->reply($job['id'], '出しました。');
        $this->assertSame('出しました。', GroupMessage::query()->orderByDesc('id')->firstOrFail()->body);
        $this->assertSame(0, GroupTopicComment::query()->count());
    }

    public function test_it_is_off_where_the_manager_can_do_anything_and_by_default(): void
    {
        $this->start();
        foreach ([['priv8.manager_power' => true], ['priv8.manager_power' => false, 'priv8.manager_local' => false]] as $config) {
            config($config);
            $this->assertFalse(LocalReader::enabled());
            $this->assertNull(app(LocalReader::class)->next());
            $this->assertFalse(LocalReader::alive());
            $this->assertNull(ManagerTopic::mood(1));
        }
    }
}
