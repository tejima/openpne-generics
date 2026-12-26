<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Manager\Power\ManagerPower;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: 管理人が何でもできて何でも読める形（manager-power、App\Features\Priv8Manager\Power） */
class ManagerPowerTest extends TestCase
{
    use RefreshDatabase;

    private Member $siteAdmin;

    private Member $taro;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'priv8.manager_ask' => true, 'priv8.manager_power' => true, 'priv8.ai_manager' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->siteAdmin = Member::factory()->create(['name' => '大家']);
        $this->siteAdmin->forceFill(['admin_granted_at' => now(), 'last_login_at' => now()])->save();
        $this->taro = Member::factory()->create(['name' => '佐藤 健太']);
        $this->group = Group::factory()->create(['name' => '相談']);
        GroupMember::factory()->admin()->create(['group_id' => $this->group->id, 'member_id' => $this->siteAdmin->id]);
        GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->taro->id]);
    }

    private function say(string $body, ?GroupMessage $to = null): GroupMessage
    {
        $this->actingAs($this->siteAdmin)->postJson("/groups/{$this->group->id}/talk", ['body' => $body] + ($to === null ? [] : ['reply_to_message_id' => $to->id]))->assertSuccessful();

        return $this->last();
    }

    private function last(): GroupMessage
    {
        return GroupMessage::query()->where('group_id', $this->group->id)->latest('id')->firstOrFail();
    }

    private function press(GroupMessage $message): GroupMessage
    {
        $this->actingAs($this->siteAdmin)->postJson("/flow/{$this->group->id}/choices/{$message->id}", ['index' => 0])->assertStatus(200);
        $this->assertSame($this->siteAdmin->id, auth('member')->id(), '終わったら、ログインしている人は元のまま');

        return GroupMessage::query()->where('group_id', $this->group->id)->latest('id')->first() ?? $message;
    }

    private function in(Member $m): bool
    {
        return GroupMember::query()->where('group_id', $this->group->id)->where('member_id', $m->id)->exists();
    }

    public function test_it_deletes_someone_elses_diary_only_after_saying_it_cannot_be_undone(): void
    {
        $diary = Diary::factory()->create(['member_id' => $this->taro->id, 'title' => '木工の記録']);
        $ask = $this->say('管理人さん、日記「木工の記録」を消して');
        $this->assertStringContainsString('⚠️ 日記「木工の記録」（佐藤 健太）を消す', $ask->body);
        $this->assertStringContainsString('押すと、元に戻せません。', $ask->body);
        $this->assertModelExists($diary);

        $done = $this->press($ask);
        $this->assertModelMissing($diary);
        $this->assertStringNotContainsString('元に戻す', $done->body);
    }

    public function test_it_deletes_the_message_it_was_replied_to_and_a_linked_thing(): void
    {
        $message = GroupMessage::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->taro->id, 'body' => 'まちがえた']);
        $ask = $this->say('管理人さん、これを消して', $message);
        $this->assertStringContainsString('「まちがえた」という書き込みを消す', $ask->body);
        $this->press($ask);
        $this->assertModelMissing($message);
        $this->assertNull($this->taro->refresh()->last_login_at, '本人がログインしたことにはしない');

        $diary = Diary::factory()->create(['member_id' => $this->taro->id]);
        $ask = $this->say("管理人さん、http://localhost/diary/{$diary->id} を消して");
        $this->assertStringContainsString("⚠️ 日記「{$diary->title}」", $ask->body);
        $this->press($ask);
        $this->assertModelMissing($diary);
    }

    public function test_it_takes_people_out_and_puts_them_back(): void
    {
        $done = $this->press($this->say('管理人さん、佐藤健太さんをここから外して'));
        $this->assertFalse($this->in($this->taro));
        $this->press($done);
        $this->assertTrue($this->in($this->taro));
    }

    public function test_it_does_what_the_admin_panel_does_and_takes_it_back(): void
    {
        $done = $this->press($this->say('管理人さん、佐藤 健太さんがログインできないようにして'));
        $this->assertTrue($this->taro->refresh()->is_login_rejected);
        $this->press($done);
        $this->assertFalse($this->taro->refresh()->is_login_rejected);

        $done = $this->press($this->say('管理人さん、佐藤 健太さんを SNSの管理者にして'));
        $this->assertTrue($this->taro->refresh()->isAdministrator());
        $this->press($done);
        $this->assertFalse($this->taro->refresh()->isAdministrator());

        $done = $this->press($this->say('管理人さん、タイムラインの機能を止めて'));
        $this->assertFalse(Feature::Timeline->enabled());
        $this->press($done);
        $this->assertTrue(Feature::Timeline->enabled());

        $done = $this->press($this->say('管理人さん、SNSの名前を「冬の村」にして'));
        $this->assertSame('冬の村', app(SnsSettingService::class)->get(SnsSettingKey::SnsName));
        $this->assertSame('相談', $this->group->refresh()->name, 'グループの名前とは取り違えない');
        $this->press($done);
        $this->assertNotSame('冬の村', app(SnsSettingService::class)->get(SnsSettingKey::SnsName));

        $done = $this->press($this->say('管理人さん、ここを承認制にして'));
        $this->assertSame('approval', $this->group->refresh()->register_policy->slug(), $done->body);
        $this->press($done);
        $this->assertSame('open', $this->group->refresh()->register_policy->slug());
    }

    public function test_it_writes_for_the_person_who_asked(): void
    {
        $done = $this->press($this->say('管理人さん、日記「初雪」に「朝から積もった」と書いて'));
        $diary = Diary::query()->where('title', '初雪')->sole();
        $this->assertSame([$this->siteAdmin->id, '朝から積もった'], [(int) $diary->member_id, $diary->body]);
        $this->press($done);
        $this->assertModelMissing($diary);

        $this->press($this->say('管理人さん、佐藤 健太さんに「10時に集合です」とメッセージを送って'));
        $this->assertSame('10時に集合です', DirectMessage::query()->where('sender_id', $this->siteAdmin->id)->sole()->body);
    }

    public function test_withdrawing_a_member_and_deleting_the_group_itself(): void
    {
        $this->press($this->say('管理人さん、佐藤 健太さんを退会させて'));
        $this->assertModelMissing($this->taro);

        $ask = $this->say('管理人さん、このグループを消して');
        $this->assertStringContainsString('中身ごと消す', $ask->body);
        $this->actingAs($this->siteAdmin)->postJson("/flow/{$this->group->id}/choices/{$ask->id}", ['index' => 0])->assertOk()->assertJson(['gone' => true]);
        $this->assertModelMissing($this->group);
    }

    public function test_it_reads_everything_but_changes_nothing(): void
    {
        Diary::factory()->create(['member_id' => $this->taro->id, 'title' => 'ないしょ', 'body' => '焚き火の場所', 'visibility' => 3]);
        DirectMessage::factory()->create(['sender_id' => $this->taro->id, 'subject' => '', 'body' => '焚き火は秘密の川で', 'is_draft' => false]);
        $answer = $this->say('管理人さん、「焚き火」を探して')->body;
        $this->assertStringContainsString('焚き火の場所', $answer);
        $this->assertStringContainsString('秘密の川', $answer);
        $this->assertStringContainsString('ないしょ', $this->say('管理人さん、佐藤 健太さんの日記を見せて')->body);
        $members = $this->say('管理人さん、メンバーの一覧を見せて')->body;
        $this->assertStringContainsString('佐藤 健太', $members);
        $this->assertStringNotContainsString('@', $members);
    }

    public function test_it_asks_back_instead_of_guessing(): void
    {
        $this->assertStringContainsString('だれのことか', $this->say('管理人さん、山田さんを退会させて')->body);
        $this->assertStringContainsString('どれを消すのか', $this->say('管理人さん、消して')->body);
        Diary::factory()->count(2)->create(['title' => '同じ題']);
        $this->assertStringContainsString('いくつもあります', $this->say('管理人さん、日記「同じ題」を消して')->body);
    }

    public function test_the_site_admin_cannot_be_locked_out(): void
    {
        $this->press($this->say('管理人さん、大家さんを退会させて'));
        $this->assertModelExists($this->siteAdmin);
        $this->press($this->say('管理人さん、大家さんがログインできないようにして'));
        $this->assertFalse($this->siteAdmin->refresh()->is_login_rejected);
    }

    public function test_it_stops_on_another_site_and_once_somebody_else_logs_in(): void
    {
        $this->assertTrue(ManagerPower::on());
        config(['app.url' => 'https://example.org']);
        $this->assertFalse(ManagerPower::on());
        config(['app.url' => 'http://localhost']);

        $ask = $this->say('管理人さん、佐藤 健太さんを退会させて');
        $this->taro->forceFill(['last_login_at' => now()])->save();
        $this->assertFalse(ManagerPower::on());
        $this->press($ask);
        $this->assertModelExists($this->taro);
        $this->assertStringContainsString('消すことと、人を外すこと', $this->say('管理人さん、このグループを消して')->body);

        config(['priv8.manager_power' => false]);
        $this->taro->forceFill(['last_login_at' => null])->save();
        $this->assertFalse(ManagerPower::on());
    }
}
