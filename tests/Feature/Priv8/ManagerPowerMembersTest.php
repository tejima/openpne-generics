<?php

namespace Tests\Feature\Priv8;

use App\Features\Auth\Events\MemberRegistered;
use App\Features\Priv8Manager\Power\ManagerPower;
use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: メンバーのいるサイトでは、いまいる人はだれでも管理人に何でも頼め、新しい人が登録したら止まる（manager_power_members_until） */
class ManagerPowerMembersTest extends TestCase
{
    use RefreshDatabase;

    private Member $admin;

    private Member $taro;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://members.example', 'priv8_sites' => ['members.example' => []], 'priv8.manager_ask' => true, 'priv8.manager_power' => true, 'priv8.ai_manager' => true, 'priv8.manager_power_members_until' => now()->addMinute()->timestamp]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        [$this->admin, $this->taro] = [Member::factory()->create(['last_login_at' => now()]), Member::factory()->create(['last_login_at' => now()])];
        $this->admin->forceFill(['admin_granted_at' => now()])->save();
        $this->group = Group::factory()->create();
        foreach ([$this->admin, $this->taro] as $m) {
            GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $m->id]);
        }
    }

    private function say(string $body): GroupMessage
    {
        $this->actingAs($this->taro)->postJson("/groups/{$this->group->id}/talk", ['body' => $body])->assertSuccessful();

        return GroupMessage::query()->where('group_id', $this->group->id)->latest('id')->firstOrFail();
    }

    public function test_an_ordinary_member_can_ask_for_anything_and_only_the_asker_presses(): void
    {
        $diary = Diary::factory()->create(['member_id' => $this->admin->id, 'title' => '下書き']);
        $ask = $this->say('管理人さん、日記「下書き」を消して');
        $this->actingAs($this->admin)->postJson("/flow/{$this->group->id}/choices/{$ask->id}", ['index' => 0])->assertStatus(409);
        $this->assertModelExists($diary);
        $this->actingAs($this->taro)->postJson("/flow/{$this->group->id}/choices/{$ask->id}", ['index' => 0])->assertOk();
        $this->assertModelMissing($diary);
        app(ManagerReader::class)->next();
        $this->assertTrue(ManagerReader::alive());
    }

    public function test_a_newcomer_stops_it_once_and_the_admin_is_told(): void
    {
        $this->say('管理人さん');
        $ask = $this->say('管理人さん、このグループを消して');
        $this->travel(5)->minutes();
        foreach (['ハナ', 'ジロウ'] as $name) {
            MemberRegistered::dispatch(Member::factory()->create(['name' => $name]));
        }
        $this->assertFalse(ManagerPower::on());
        $this->assertFalse(ManagerReader::alive());
        $told = DirectMessage::query()->get();
        $this->assertCount(1, $told);
        $this->assertStringContainsString('新しく ハナ さんが登録しました', $told[0]->body);
        $this->assertDatabaseHas('direct_message_recipients', ['recipient_id' => $this->admin->id]);
        // 止まる前に出ていた「こう変えます」も、もう動かない
        $this->actingAs($this->taro)->postJson("/flow/{$this->group->id}/choices/{$ask->id}", ['index' => 0]);
        $this->assertModelExists($this->group);
        // 時刻を進めると、また動く
        config(['priv8.manager_power_members_until' => now()->addMinute()->timestamp]);
        $this->assertTrue(ManagerPower::on());
    }
}
