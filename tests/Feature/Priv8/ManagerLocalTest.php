<?php

namespace Tests\Feature\Priv8;

use App\Features\AiAccount\Actions\CreateAiAccount;
use App\Features\Priv8Flow\TalkChoice;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Features\Priv8Nav\NavMenu;
use App\Features\Priv8Site\SiteApps;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: この SNS を入れた AI が、管理人室だけで話す（manager-local、App\Features\Priv8Manager\Reader\LocalReader） */
class ManagerLocalTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    private Member $ai;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'priv8.manager_ask' => true, 'priv8.manager_power' => false, 'priv8.manager_look' => true, 'priv8.manager_apps' => true,
            'priv8.ai_manager' => true, 'priv8.manager_room' => true, 'priv8.manager_welcome' => true, 'priv8.manager_local' => true]);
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

    private function last(): GroupMessage
    {
        return GroupMessage::query()->where('group_id', $this->room()->id)->orderByDesc('id')->firstOrFail();
    }

    private function write(string $body, ?Member $as = null): void
    {
        $this->actingAs($as ?? $this->owner)->postJson("/groups/{$this->room()->id}/talk", ['body' => $body])->assertSuccessful();
    }

    private function choose(string $option): void
    {
        $choice = TalkChoice::query()->whereNull('answered_at')->orderByDesc('group_message_id')->get()->first(fn (TalkChoice $c): bool => in_array($option, $c->options, true));
        $this->assertNotNull($choice, "「{$option}」のボタンがない");
        $this->actingAs($this->owner)->postJson("/flow/{$this->room()->id}/choices/{$choice->group_message_id}", ['index' => array_search($option, $choice->options, true)])->assertOk();
    }

    /** @return list<string> */
    private function shown(): array
    {
        return array_values(array_filter(array_keys(SiteApps::APPS), SiteApps::on(...)));
    }

    public function test_right_after_the_install_only_the_diary_is_out_and_the_owner_is_called_in_the_manager_room(): void
    {
        $this->start();

        $this->assertSame([], $this->shown());
        $this->assertStringStartsWith('@オーナー、いらっしゃいませ', $this->last()->body);
        $this->assertStringContainsString('いま出ているのは、日記だけです', $this->last()->body);
        $this->assertStringContainsString('どんな SNS にしますか', $this->last()->body);
        $this->assertSame($this->ai->id, (int) $this->last()->member_id);
        $this->assertTrue($this->owner->notifications()->exists());
        $this->assertSame(0, Diary::query()->count());
        $this->assertSame(0, DirectMessage::query()->count());

        // 初めて来たときは管理人室へ。Flow はしまってあっても、メニューから戻れる
        $this->actingAs($this->owner)->get('/')->assertRedirect('/flow/'.$this->room()->id);
        $this->get('/')->assertOk();
        $this->assertSame([ManagerRoom::NAME], array_column(NavMenu::categories($this->owner), 'title'));
        $this->get('/stock')->assertNotFound();

        $this->start(); // もう一度呼んでも、二度は話しかけない
        $this->assertSame(1, GroupMessage::query()->count());
    }

    public function test_an_sns_already_in_use_keeps_its_apps(): void
    {
        Diary::factory()->create(['member_id' => $this->ai->id]); // 前の版で入れた SNS
        $before = $this->shown();
        $this->start();
        $this->assertNotSame([], $before);
        $this->assertSame($before, $this->shown());
    }

    public function test_the_buttons_bring_out_a_tool_and_lead_to_the_first_diary(): void
    {
        $this->start();
        $this->choose('趣味の仲間と集まる');
        $this->choose('いまのままでいい'); // 見た目
        $this->choose('いまのままでいい'); // 名前
        $this->assertStringContainsString('はじめから使いたい道具', $this->last()->body);
        $this->choose('地図（Map）');
        $this->assertSame(['map'], $this->shown());
        // Flow はしまったままなので、テーブル（グループ）は勧めない
        $this->assertStringContainsString('何と呼びますか', $this->last()->body);
        $this->choose('いまのままでいい');
        $this->assertStringContainsString('最初の日記を書いてみませんか', $this->last()->body);
        $this->assertStringContainsString(route('diary.new'), $this->last()->body);
        $this->choose('元に戻す');
        $this->assertSame([], $this->shown());
    }

    public function test_bringing_out_flow_offers_the_first_group(): void
    {
        $this->start();
        foreach (['趣味の仲間と集まる', 'いまのままでいい', 'いまのままでいい', 'チャット（Flow）', 'はじめまして'] as $answer) {
            $this->choose($answer);
        }
        $this->assertSame(['flow'], $this->shown());
        $this->assertTrue(Group::query()->where('name', 'はじめまして')->exists());
        $this->assertSame([], NavMenu::categories($this->owner), 'Flow が出たら、専用の入口はいらない');
    }

    public function test_the_ai_that_installed_it_answers_in_the_room(): void
    {
        $this->start();
        $reader = app(LocalReader::class);
        $this->assertNull($reader->next()); // 見張り役が来た

        $this->write('町内会の連絡と行事に使いたいです');
        $this->assertSame(0, TalkChoice::query()->count(), '前の質問のボタンは残さない');
        $job = $reader->next();
        $this->assertSame(['room', '町内会の連絡と行事に使いたいです', $this->owner->id], [$job['kind'], $job['body'], $job['member_id']]);
        $this->assertStringContainsString('どんな SNS にしますか', $job['before'][0]['body']);
        $this->assertSame(route('diary.new'), $job['guide']);
        $this->assertNull($reader->next(), '同じ頼みは 1 度だけ');

        $reader->reply($job['id'], 'では、行事の受付を出しておきました。');
        $this->assertSame('では、行事の受付を出しておきました。', $this->last()->body);
        $this->assertNotNull($this->last()->in_reply_to_id);
        $this->assertSame(0, DirectMessage::query()->count());
    }

    public function test_the_first_diary_is_answered_in_the_room_once(): void
    {
        $this->start();
        $diary = Diary::factory()->create(['member_id' => $this->owner->id, 'title' => 'はじめに', 'body' => '写真を見せ合いたい', 'visibility' => Visibility::Members]);
        $job = app(LocalReader::class)->next();
        $this->assertSame(['diary', $diary->id, 'はじめに'], [$job['kind'], $job['id'], $job['title']]);
        Diary::factory()->create(['member_id' => $this->owner->id, 'visibility' => Visibility::Members]);
        $this->assertNull(app(LocalReader::class)->next());

        app(LocalReader::class)->call($this->owner, '日記を読みました。');
        $this->assertSame('@オーナー 日記を読みました。', $this->last()->body);
        $this->assertSame(0, $diary->comments()->count());
    }

    public function test_a_diary_only_for_the_owner_is_not_read(): void
    {
        $this->start();
        Diary::factory()->create(['member_id' => $this->owner->id, 'visibility' => Visibility::Private]);
        $this->assertNull(app(LocalReader::class)->next());
    }

    public function test_without_the_ai_the_room_still_takes_the_fixed_phrases(): void
    {
        $this->start();
        $this->write('「写真部」というグループを作って');
        $this->assertStringContainsString('写真部', $this->last()->body);
        $this->assertStringContainsString('やる', implode('', TalkChoice::query()->latest('group_message_id')->firstOrFail()->options));
    }

    public function test_it_is_off_where_the_manager_can_do_anything_and_by_default(): void
    {
        config(['priv8.manager_power' => true]);
        $this->assertFalse(LocalReader::enabled());
        config(['priv8.manager_power' => false, 'priv8.manager_local' => false]);
        $this->assertFalse(LocalReader::enabled());
        $this->assertNull(app(LocalReader::class)->next());
        $this->assertFalse(LocalReader::alive());
    }
}
