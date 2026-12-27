<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Priv8AiManager\GroupOperation;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** priv8: 隠した部屋（secret-room、App\Features\Priv8SecretRoom\SecretRooms） */
class SecretRoomTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = '奥の間';

    private Member $boss;

    private Member $friend;

    private Member $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default', 'priv8.ai_manager' => true, 'priv8.secret_room' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->boss = Member::factory()->administrator()->create();
        [$this->friend, $this->stranger] = Member::factory()->count(2)->create();
    }

    private function make(string $name = self::NAME): Group
    {
        $this->artisan('priv8:group:create', ['name' => $name, '--by' => $this->boss->id, '--member' => [$this->friend->id], '--description' => 'ないしょの説明', '--secret' => true])->assertSuccessful();

        return $this->room($name);
    }

    private function room(string $name = self::NAME): Group
    {
        return SecretRooms::revealing(fn (): Group => Group::query()->where('name', $name)->firstOrFail());
    }

    public function test_the_setting_off_makes_nothing_and_what_is_hidden_stays_hidden(): void
    {
        $room = $this->make();
        config(['priv8.secret_room' => false]);

        $this->artisan('priv8:group:create', ['name' => 'もう一つ', '--by' => $this->boss->id, '--secret' => true])->assertFailed();
        $this->assertDatabaseMissing('groups', ['name' => 'もう一つ']);
        $this->actingAs($this->stranger)->get("/groups/{$room->id}")->assertNotFound();
    }

    public function test_nobody_outside_learns_of_it_not_even_another_administrator(): void
    {
        $room = $this->make();
        $this->actingAs($this->boss)->post("/groups/{$room->id}/topics", ['name' => 'ひみつの題', 'body' => 'ひみつの本文'])->assertSessionHasNoErrors();
        $this->postJson("/groups/{$room->id}/talk", ['body' => 'ひみつの会話'])->assertCreated();
        $topic = GroupTopic::query()->where('group_id', $room->id)->firstOrFail();

        foreach ([$this->stranger, Member::factory()->administrator()->create()] as $other) {
            $this->actingAs($other);
            foreach (["/groups/{$room->id}", "/g{$room->id}", "/flow/{$room->id}", "/groups/{$room->id}/talk", "/groups/{$room->id}/talk/messages", "/groups/{$room->id}/members", "/groups/{$room->id}/topics", "/groups/{$room->id}/join"] as $path) {
                $this->getJson($path)->assertNotFound();
            }
            $this->postJson("/groups/{$room->id}/join")->assertNotFound();
            $denied = $this->get("/topics/{$topic->id}");
            $this->assertContains($denied->status(), [403, 404]);
            $this->assertStringNotContainsString(self::NAME, (string) $denied->getContent());
            foreach (['/groups', '/groups?search_query='.urlencode('奥'), "/member/{$this->boss->id}", "/member/{$this->friend->id}", '/flow', '/', '/search?q='.urlencode('ひみつ'), '/priv8/ai-manager/log'] as $path) {
                $body = $this->shown($path);
                foreach ([self::NAME, 'ないしょの説明', 'ひみつの題', 'ひみつの会話', 'ひみつの本文'] as $word) {
                    $this->assertStringNotContainsString($word, $body, $path);
                }
            }
        }
        $this->app['auth']->forgetGuards();
        $this->assertNull(Group::query()->find($room->id));
    }

    public function test_those_inside_use_it_like_any_group(): void
    {
        $room = $this->make();

        $this->actingAs($this->friend)->get("/groups/{$room->id}")->assertOk();
        $this->get("/groups/{$room->id}/topics")->assertOk();
        $this->postJson("/groups/{$room->id}/talk", ['body' => 'こんばんは'])->assertCreated();
        $this->assertSame(SecretRooms::ICON, app('db')->table('priv8_group_icons')->where('group_id', $room->id)->value('emoji'));
        $this->assertStringContainsString(self::NAME, $this->actingAs($this->boss)->shown('/priv8/ai-manager/log'));
    }

    public function test_no_screen_can_open_it_up(): void
    {
        $room = $this->make();
        $this->actingAs($this->boss);
        $room->update(['topic_read_access' => TopicReadAccess::Everyone, 'register_policy' => JoinPolicy::Open, 'is_default' => true, 'description' => '書きかえた']);

        $room = $this->room();
        $this->assertSame([TopicReadAccess::MembersOnly, JoinPolicy::Approval, false, '書きかえた'], [$room->topic_read_access, $room->register_policy, (bool) $room->is_default, $room->description]);
    }

    public function test_commands_see_it_only_for_those_inside(): void
    {
        $room = $this->make();
        $list = fn (array $options = []): string => $this->printed('priv8:group:list', ['--json' => true] + $options);

        $this->assertStringNotContainsString(self::NAME, $list());
        $this->assertStringNotContainsString(self::NAME, $list(['--for' => $this->stranger->id]));
        $this->assertStringContainsString('"secret":true', $list(['--for' => $this->boss->id]));

        // 入っていない人の頼みでは、あることも分からない。前のコマンドの目は残らない
        $this->artisan('priv8:group:add', ['group' => self::NAME, 'members' => [$this->stranger->id], '--by' => $this->stranger->id])->expectsOutputToContain('ありません')->assertFailed();
        $this->artisan('priv8:group:add', ['group' => self::NAME, 'members' => [$this->stranger->id], '--by' => $this->boss->id])->assertSuccessful();
        $this->assertTrue(GroupMember::query()->where('group_id', $room->id)->where('member_id', $this->stranger->id)->exists());
        $this->assertNull(Group::query()->find($room->id));
    }

    public function test_an_ordinary_group_is_hidden_and_put_back_with_its_talk_still_closed(): void
    {
        $this->artisan('priv8:group:create', ['name' => '作戦室', '--by' => $this->boss->id])->assertSuccessful();
        $this->artisan('priv8:group:update', ['group' => '作戦室', '--by' => $this->stranger->id, '--secret' => 'on'])->assertFailed();
        $this->artisan('priv8:group:update', ['group' => '作戦室', '--by' => $this->boss->id, '--secret' => 'on'])->assertSuccessful();
        $id = $this->room('作戦室')->id;
        $this->actingAs($this->stranger)->get("/groups/{$id}")->assertNotFound();

        $this->artisan('priv8:group:update', ['group' => '作戦室', '--by' => $this->boss->id, '--secret' => 'off'])->assertSuccessful();
        $this->get("/groups/{$id}")->assertOk();
        $this->getJson("/groups/{$id}/talk/messages")->assertNotFound();
    }

    public function test_a_queued_notice_can_read_the_room_it_is_about(): void
    {
        $room = $this->make();
        $job = $this->createStub(Job::class);
        event(new JobProcessing('sync', $job));
        $this->assertNotNull(Group::query()->find($room->id));
        event(new JobProcessed('sync', $job));
        $this->assertNull(Group::query()->find($room->id));
    }

    public function test_when_the_admin_withdraws_the_room_passes_on_and_when_it_is_deleted_no_record_stays(): void
    {
        $this->artisan('priv8:group:create', ['name' => self::NAME, '--by' => $this->friend->id, '--member' => [$this->stranger->id], '--secret' => true])->assertSuccessful();
        $room = $this->room();
        app(WithdrawMember::class)->purge($this->friend, $this->boss);
        $this->assertSame(GroupRole::Admin, GroupMember::query()->where('group_id', $room->id)->where('member_id', $this->stranger->id)->firstOrFail()->role);

        $this->actingAs($this->stranger);
        app(DeleteGroup::class)->purge($room);
        $this->assertDatabaseMissing('groups', ['id' => $room->id]);
        $this->assertSame(0, GroupOperation::query()->where('group_name', self::NAME)->count());
    }

    /** 画面に渡る字（日本語は \\u の形で入っているので、もとに戻す） */
    private function shown(string $path): string
    {
        return (string) preg_replace_callback('/\\\\u([0-9a-f]{4})/i', fn (array $m): string => mb_chr((int) hexdec($m[1])), (string) $this->followingRedirects()->get($path)->getContent());
    }

    private function printed(string $command, array $options): string
    {
        Artisan::call($command, $options);

        return Artisan::output();
    }
}
