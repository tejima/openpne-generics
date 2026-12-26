<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Reader\ManagerRead;
use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: 管理人室（manager-room、App\Features\Priv8Manager\ManagerRoom）。頼みを受けるのはここだけ */
class ManagerRoomTest extends TestCase
{
    use RefreshDatabase;

    private Member $admin;

    private Member $taro;

    private Group $gohan;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'priv8.flow' => true, 'priv8.manager_ask' => true, 'priv8.manager_power' => true, 'priv8.manager_look' => true,
            'priv8.manager_image' => true, 'priv8.manager_apps' => true, 'priv8.ai_manager' => true, 'priv8.manager_room' => true, 'priv8.flow_time_slots' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->admin = Member::factory()->create(['name' => '大家']);
        $this->admin->forceFill(['admin_granted_at' => now(), 'last_login_at' => now()])->save();
        $this->taro = Member::factory()->create(['name' => '佐藤 健太']);
        $this->gohan = Group::factory()->create(['name' => 'ごはん']);
        GroupMember::factory()->admin()->create(['group_id' => $this->gohan->id, 'member_id' => $this->admin->id]);
        GroupMember::factory()->create(['group_id' => $this->gohan->id, 'member_id' => $this->taro->id]);
    }

    private function room(): Group
    {
        return app(ManagerRoom::class)->ensure() ?? $this->fail('管理人室がない');
    }

    private function say(string $body, ?Group $in = null, ?GroupMessage $to = null, ?Member $by = null): GroupMessage
    {
        $in ??= $this->room();
        $this->actingAs($by ?? $this->admin)->postJson("/groups/{$in->id}/talk", ['body' => $body] + ($to === null ? [] : ['reply_to_message_id' => $to->id]))->assertSuccessful();

        return $this->last($in);
    }

    private function last(Group $in): GroupMessage
    {
        return GroupMessage::query()->where('group_id', $in->id)->latest('id')->firstOrFail();
    }

    /**
     * 書いて、AI が答える
     *
     * @param  array<string, mixed>  $answer
     */
    private function think(string $body, array $answer): GroupMessage
    {
        $reader = app(ManagerReader::class);
        $reader->next(); // 係が来ている
        $this->say($body);
        $job = $reader->next();
        $this->assertSame($body, $job['request']['body'] ?? null);
        $reader->answer($job['id'], $answer);

        return $this->last($this->room());
    }

    private function press(GroupMessage $message): void
    {
        $this->actingAs($this->admin)->postJson("/flow/{$message->group_id}/choices/{$message->id}", ['index' => 0])->assertOk();
    }

    public function test_one_room_is_made_with_everyone_in_it_and_pinned_above_the_list(): void
    {
        Notification::fake();
        $this->actingAs($this->taro)->get("/flow/{$this->gohan->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('managerRoom.name', '管理人室')->where('managerRoom.emoji', '🛎️')
            ->where('sections', fn ($sections): bool => ! str_contains((string) json_encode($sections, JSON_UNESCAPED_UNICODE), '管理人室')));
        $room = $this->room();
        $this->assertSame(1, Group::query()->where('name', '管理人室')->count());
        $this->assertStringContainsString('AI が読んで考え', $this->last($room)->body);
        foreach ([$this->admin, $this->taro] as $m) {
            $this->assertTrue(GroupMember::query()->where(['group_id' => $room->id, 'member_id' => $m->id])->exists());
        }
        Notification::assertNothingSent();

        // あとから来た人は、Flow を開いたときに入る。部屋が消えたら作り直す
        $new = Member::factory()->create();
        $this->actingAs($new)->get("/flow/{$room->id}")->assertOk();
        $this->assertTrue(GroupMember::query()->where(['group_id' => $room->id, 'member_id' => $new->id])->exists());
        $room->delete();
        $this->assertNotSame($room->id, $this->room()->id);
    }

    public function test_the_manager_is_there_even_where_members_may_not_make_ai_accounts(): void
    {
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, false);
        $this->actingAs($this->admin)->get("/flow/{$this->gohan->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('managerRoom.name', '管理人室'));
        $this->press($this->think('ごはんの名前、夜ごはんに', ['changes' => [['kind' => 'name', 'value' => '夜ごはん', 'group' => $this->gohan->id]]]));
        $this->assertSame('夜ごはん', $this->gohan->refresh()->name);
    }

    public function test_everything_written_there_is_read_by_the_ai_even_plain_words(): void
    {
        app(ManagerReader::class)->next();
        foreach (['ごはんグループのアイコンを🍜にして', '背景を青にして', 'ありがとう', '何ができる？', 'Map を外して'] as $text) {
            $this->assertSame($text, $this->say($text)->body, 'サーバーは、決まった言い方では答えない');
        }
        $this->assertSame(5, ManagerRead::query()->count());

        // ほかの人への話は、頼みではない
        $talk = $this->say('@佐藤 健太 これどう思う？');
        $this->say('いいね', to: $talk, by: $this->taro);
        $this->assertSame(5, ManagerRead::query()->count());
    }

    public function test_the_ai_gets_the_groups_and_changes_the_one_it_chose(): void
    {
        $ask = $this->think('ごはんのとこ、もっとおいしそうな感じにならない？', ['say' => '湯気の立つ器はどうでしょう。', 'changes' => [['kind' => 'icon', 'value' => '🍜', 'group' => $this->gohan->id]]]);
        $this->assertStringContainsString('湯気の立つ器', $ask->body);
        $this->press($ask);
        $this->assertSame('🍜', GroupIcon::of($this->gohan->id));

        app(ManagerReader::class)->next();
        $this->say('どんなグループがある？');
        $job = app(ManagerReader::class)->next();
        $this->assertSame(['id' => $this->gohan->id, 'name' => 'ごはん', 'icon' => '🍜', 'admin' => $this->admin->id], array_slice(collect($job['groups'])->firstWhere('name', 'ごはん'), 0, 4));
        $this->expectExceptionMessage(ManagerRoom::WHICH); // 管理人室そのものは変えられない
        app(ManagerReader::class)->answer($job['id'], ['changes' => [['kind' => 'name', 'value' => '別の部屋']]]);
    }

    public function test_while_the_ai_is_not_there_it_says_so_and_answers_later(): void
    {
        $this->assertStringContainsString('考える AI が動いていない', $this->say('ごはんグループの名前を「夜ごはん」にして')->body);
        $this->assertDatabaseCount('priv8_manager_asks', 0);
        $this->travel(3)->hours();
        $job = app(ManagerReader::class)->next();
        $this->assertSame('ごはんグループの名前を「夜ごはん」にして', $job['request']['body']);

        Member::factory()->create()->forceFill(['last_login_at' => now()])->save(); // 知らない人が来て、歯止めがかかった
        $this->assertStringContainsString('止めてあります', $this->say('背景を青にして')->body);
    }

    public function test_without_the_power_the_room_takes_plain_requests_under_the_usual_permissions(): void
    {
        config(['priv8.manager_power' => false]);
        $proposal = $this->say('ごはんグループの名前を「夜ごはん」にして', by: $this->taro);
        $this->actingAs($this->taro)->postJson("/flow/{$proposal->group_id}/choices/{$proposal->id}", ['index' => 0]);
        $this->assertSame('ごはん', $this->gohan->refresh()->name); // 太郎は、このグループの管理者ではない

        $this->press($this->say('ごはんグループの名前を「夜ごはん」にして'));
        $this->assertSame('夜ごはん', $this->gohan->refresh()->name);
        $this->press($this->say('背景を青にして'));
        $this->assertDatabaseHas('priv8_manager_asks', ['requester_id' => $this->admin->id, 'group_id' => $this->room()->id]);

        $this->assertStringContainsString(ManagerRoom::WHICH, $this->say('名前を「別の部屋」にして')->body);
        $this->assertStringContainsString('元に戻せない', $this->say('佐藤 健太さんを退会させて', by: $this->taro)->body);
        $this->assertStringContainsString('読み取れませんでした', $this->say('佐藤 健太さんの日記を見せて', by: $this->taro)->body);
        $this->assertDatabaseCount('priv8_manager_reads', 0);
    }

    public function test_elsewhere_the_manager_changes_nothing_and_shows_the_way(): void
    {
        $answer = $this->say('管理人さん、ここの名前を「夜ごはん」にして', $this->gohan);
        $this->assertStringContainsString('ここでは何も変えていません', $answer->body);
        $this->assertStringContainsString("/flow/{$this->room()->id}", $answer->body);
        $this->assertDatabaseCount('priv8_manager_asks', 0);
        $this->assertSame('ふつうの話', $this->say('ふつうの話', $this->gohan)->body);
    }

    public function test_with_the_setting_off_there_is_no_room_and_any_channel_works(): void
    {
        config(['priv8.manager_room' => false]);
        $this->actingAs($this->admin)->get("/flow/{$this->gohan->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('managerRoom', null));
        $this->assertSame(0, Group::query()->where('name', '管理人室')->count());
        $this->press($this->say('管理人さん、ここの名前を「夜ごはん」にして', $this->gohan));
        $this->assertSame('夜ごはん', $this->gohan->refresh()->name);
    }
}
