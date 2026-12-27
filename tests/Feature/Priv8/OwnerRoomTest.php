<?php

namespace Tests\Feature\Priv8;

use App\Features\AiAccount\Actions\CreateAiAccount;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\OwnerRoom;
use App\Features\Priv8Manager\Welcome\ManagerTopic;
use App\Features\Priv8Nav\NavMenu;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** priv8: 設置した直後の相談を、オーナーと管理人だけの部屋で行う（manager-owner-room、App\Features\Priv8Manager\OwnerRoom） */
class OwnerRoomTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    private Member $ai;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'openpne.surface_mode' => 'modern_default', 'priv8.manager_ask' => true, 'priv8.manager_power' => false, 'priv8.manager_look' => true, 'priv8.manager_apps' => true,
            'priv8.ai_manager' => true, 'priv8.manager_room' => true, 'priv8.manager_local' => true, 'priv8.manager_care' => true, 'priv8.secret_room' => true, 'priv8.manager_owner_room' => true]);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->owner = Member::factory()->administrator()->create(['name' => 'オーナー']);
        $this->ai = app(CreateAiAccount::class)($this->owner, ManagerDesk::NAME);
    }

    private function start(): void
    {
        $this->artisan('priv8:manager:room', ['step' => 'start', '--member' => $this->owner->id, '--ai' => $this->ai->id])->assertSuccessful();
    }

    private function topic(): GroupTopic
    {
        return ManagerTopic::topic() ?? $this->fail('管理人と話すトピックがない');
    }

    /** @return array<string, mixed>|null */
    private function next(): ?array
    {
        Artisan::call('priv8:manager:room', ['step' => 'next']);

        return json_decode(Artisan::output(), true)['job'];
    }

    public function test_the_first_talk_is_read_by_the_owner_and_the_manager_alone(): void
    {
        $this->start();
        $topic = $this->topic();
        $this->assertSame(OwnerRoom::id(), (int) $topic->group_id);
        $this->assertNotSame(OwnerRoom::id(), ManagerRoom::id());
        $this->assertStringContainsString('あなたと私にしか見えません', $topic->body);

        $this->actingAs($this->owner)->get('/')->assertRedirect("/topics/{$topic->id}");
        $this->get("/topics/{$topic->id}")->assertOk();
        $this->post("/topics/{$topic->id}/comments", ['body' => '世界征服の相談をしたい'])->assertRedirect();
        $this->app['auth']->forgetGuards();

        $job = $this->next();
        $this->assertSame(['世界征服の相談をしたい', true, true], [$job['body'], $job['private'], $job['secret_rooms']]);

        $new = Member::factory()->create();
        $this->assertContains($this->actingAs($new)->get("/topics/{$topic->id}")->status(), [403, 404]);
        $this->get('/groups/'.OwnerRoom::id())->assertNotFound();
    }

    public function test_others_talk_with_the_manager_in_the_room_everyone_shares(): void
    {
        $this->start();
        $this->artisan('priv8:manager:care', ['step' => 'greet'])->assertSuccessful();
        $new = Member::factory()->create(['name' => '新人']);
        $this->assertSame('/groups/'.ManagerRoom::id(), NavMenu::categories($new)[0]['links'][0]['url']);

        $this->artisan('priv8:manager:care', ['step' => 'greet'])->assertSuccessful();
        $shared = ManagerTopic::topicFor($new);
        $this->assertSame(ManagerRoom::id(), (int) $shared?->group_id);
        $this->assertSame($this->topic()->id, ManagerTopic::topicFor($this->owner)?->id);
        $this->assertStringContainsString('ようこそ', GroupTopicComment::query()->where('group_topic_id', $shared->id)->firstOrFail()->body);

        $this->actingAs($new)->get("/topics/{$shared->id}")->assertOk();
        $this->post("/topics/{$shared->id}/comments", ['body' => '写真部を作って'])->assertRedirect();
        $this->app['auth']->forgetGuards();
        $this->assertSame([false, '写真部を作って', route('group.topics.show', $this->topic())], [($job = $this->next())['private'], $job['body'], $job['owner_room']]);
    }

    public function test_an_sns_from_before_gets_the_room_once_and_keeps_its_old_topic_for_everyone(): void
    {
        config(['priv8.manager_owner_room' => false]);
        $this->start();
        $old = $this->topic();
        $this->assertSame(ManagerRoom::id(), (int) $old->group_id);

        config(['priv8.manager_owner_room' => true]);
        $this->start();
        $this->start();
        $this->assertSame(OwnerRoom::id(), (int) $this->topic()->group_id);
        $this->assertSame($old->id, ManagerTopic::topicFor(Member::factory()->create())?->id);
        $this->assertSame(1, GroupTopic::query()->where('group_id', OwnerRoom::id())->count());
        $this->assertTrue(SecretRooms::is((int) OwnerRoom::id()));
    }
}
