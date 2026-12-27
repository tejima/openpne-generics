<?php

namespace Tests\Feature\Priv8;

use App\Features\AiAccount\Actions\CreateAiAccount;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\OwnerRoom;
use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8Site\SiteValues;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: もう動いている SNS の Flow で、オーナーと管理人だけの管理人室を使う（manager-owner-room、OwnerRoom::visit） */
class OwnerRoomInFlowTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    private Member $taro;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'priv8.flow' => true, 'priv8.manager_ask' => true, 'priv8.manager_power' => false, 'priv8.ai_manager' => true,
            'priv8.manager_room' => true, 'priv8.secret_room' => true, 'priv8.manager_owner_room' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->owner = Member::factory()->administrator()->create(['name' => 'オーナー']);
        $this->taro = Member::factory()->create(['name' => '佐藤 健太']);
    }

    /** オーナーが Flow を開く。できた 2 人だけの部屋 */
    private function open(): Group
    {
        $shared = app(ManagerRoom::class)->ensure($this->owner) ?? $this->fail('管理人室がない');
        $this->actingAs($this->owner)->get("/flow/{$shared->id}")->assertOk();

        return Group::query()->findOrFail(OwnerRoom::id());
    }

    private function say(string $body, Group $in): GroupMessage
    {
        $this->actingAs($this->owner)->postJson("/groups/{$in->id}/talk", ['body' => $body])->assertSuccessful();

        return $this->last($in);
    }

    private function last(Group $in): GroupMessage
    {
        return GroupMessage::query()->where('group_id', $in->id)->latest('id')->firstOrFail();
    }

    private function press(GroupMessage $message): void
    {
        $this->actingAs($this->owner)->postJson("/flow/{$message->group_id}/choices/{$message->id}", ['index' => 0])->assertOk();
    }

    public function test_only_the_owner_gets_it_under_the_shared_room_and_the_manager_says_who_reads_it(): void
    {
        $shared = app(ManagerRoom::class)->ensure($this->taro);
        $this->actingAs($this->taro)->get("/flow/{$shared->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('ownerRoom', null));
        $this->assertNull(OwnerRoom::id(), 'ほかの人が開いても、作らない');

        $room = $this->open();
        $this->get("/flow/{$room->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('managerRoom.id', $shared->id)->where('ownerRoom.id', $room->id)->where('ownerRoom.name', '管理人室')->where('ownerRoom.emoji', '🗝️')
            ->where('sections', fn ($sections): bool => ! str_contains((string) json_encode($sections, JSON_UNESCAPED_UNICODE), '管理人室')));
        $this->assertStringContainsString('あなたと私の 2 人だけ', $this->last($room)->body);
        $this->assertSame(1, GroupMessage::query()->where('group_id', $room->id)->count(), '挨拶は 1 度だけ');

        $this->actingAs($this->taro)->get("/flow/{$room->id}")->assertNotFound();
        $this->get("/flow/{$shared->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('ownerRoom', null));
    }

    public function test_switched_off_or_talking_in_topics_makes_none_here(): void
    {
        foreach (['priv8.manager_owner_room' => false, 'priv8.secret_room' => false, 'priv8.manager_local' => true] as $key => $value) {
            $was = config($key);
            config([$key => $value]);
            $this->assertNull(app(OwnerRoom::class)->visit($this->owner), $key);
            config([$key => $was]);
        }
        $this->assertNotNull(app(OwnerRoom::class)->visit($this->owner));
    }

    public function test_a_hidden_room_is_made_there_and_refused_where_everyone_reads(): void
    {
        $room = $this->open();
        $ask = $this->say('「幹事の相談」という隠した部屋を作って', $room);
        $this->assertStringContainsString('隠した部屋：幹事の相談', $ask->body);
        $this->press($ask);
        $made = Group::query()->where('name', '幹事の相談')->firstOrFail();
        $this->assertTrue(SecretRooms::is($made->id));
        $this->actingAs($this->taro)->get("/groups/{$made->id}")->assertNotFound();

        $shared = app(ManagerRoom::class)->ensure();
        $this->assertStringContainsString('みんなが読むので', $this->say('秘密の部屋「裏の相談」を作って', $shared)->body);
        $this->actingAs($this->owner);
        $this->assertSame(0, Group::query()->where('name', '裏の相談')->count());

        // ふつうの部屋は、どちらでも今までどおり
        $this->press($this->say('「写真部」というグループを作って', $room));
        $this->assertFalse(SecretRooms::is(Group::query()->where('name', '写真部')->firstOrFail()->id));
    }

    public function test_the_ai_outside_reads_and_answers_the_hidden_room_as_the_manager(): void
    {
        config(['priv8.manager_power' => true]);
        $room = $this->open();
        $reader = app(ManagerReader::class);
        $reader->next(); // 係が来ている
        $this->say('幹事だけで話したい', $room);
        $this->app['auth']->forgetGuards(); // 係はログインしていない

        $job = $reader->next();
        $this->assertSame([$room->id, '管理人室', '幹事だけで話したい'], [$job['group']['id'], $job['group']['name'], $job['request']['body']]);
        $this->assertNull(collect($job['groups'])->firstWhere('id', $room->id));
        $this->assertStringContainsString('"secret":true', implode("\n", $job['more']));
        $reader->answer($job['id'], ['say' => 'いいですね。', 'changes' => [['kind' => 'create', 'value' => '幹事の相談', 'secret' => true]]]);
        $this->assertNull(Group::query()->find($room->id), '読み終わったら、管理人の目をやめる');

        $this->actingAs($this->owner);
        $this->press($this->last($room));
        $this->assertTrue(SecretRooms::is(Group::query()->where('name', '幹事の相談')->firstOrFail()->id));
    }

    public function test_our_own_sites_call_the_manager_by_the_new_name_and_others_keep_theirs(): void
    {
        $ai = app(CreateAiAccount::class)($this->owner, 'コミュニティ管理人');
        $mine = app(CreateAiAccount::class)($this->taro, 'コミュニティ管理人');
        $rename = require database_path('migrations/2027_01_09_000001_call_our_managers_ai_kanrinin.php');

        $rename->up();
        $this->assertSame('コミュニティ管理人', $ai->refresh()->name, 'ほかの人の SNS');

        config(['priv8_sites' => ['localhost' => []]]);
        app(SiteValues::class)->set(ManagerDesk::RENAMED, ['id' => $ai->id, 'name' => 'コミュニティ管理人']);
        $rename->up();
        $this->assertSame(['AI管理人', 'コミュニティ管理人'], [$ai->refresh()->name, $mine->refresh()->name]);
        $this->assertSame(['id' => $ai->id, 'name' => 'AI管理人'], collect(json_decode((string) DB::table('priv8_site_values')->where('name', ManagerDesk::RENAMED)->value('value'), true))->sortKeys()->all());

        $ai->update(['name' => 'ふくろう']);
        $rename->up();
        $this->assertSame('ふくろう', $ai->refresh()->name);
    }
}
