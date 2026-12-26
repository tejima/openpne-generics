<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\Reader\ManagerRead;
use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Features\Priv8Manager\Reader\PowerCatalog;
use App\Features\Priv8Manager\Reader\PowerTables;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** priv8: 決まった言い方では読めない頼みを、サーバーの外の Claude に渡して答えを受け取る（manager-reader、App\Features\Priv8Manager\Reader） */
class ManagerReaderTest extends TestCase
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

        return GroupMessage::query()->where('group_id', $this->group->id)->where('body', $body)->latest('id')->firstOrFail();
    }

    private function last(): GroupMessage
    {
        return GroupMessage::query()->where('group_id', $this->group->id)->latest('id')->firstOrFail();
    }

    private function reader(): ManagerReader
    {
        return app(ManagerReader::class);
    }

    private function press(GroupMessage $message): void
    {
        $this->actingAs($this->siteAdmin)->postJson("/flow/{$this->group->id}/choices/{$message->id}", ['index' => 0])->assertStatus(200);
    }

    public function test_a_free_request_goes_to_the_reader_and_changes_only_after_the_button(): void
    {
        $diary = Diary::factory()->create(['member_id' => $this->taro->id, 'title' => '木工の記録', 'body' => '棚を作った', 'visibility' => 1]);
        $this->assertNull($this->reader()->next(), '係が来た（まだ頼みは無い）');
        $asked = $this->say('管理人さん、けんたさんが書いた棚の日記、題がわかりにくいから中身に合うように変えてあげてくれる？');
        $this->assertTrue($asked->is($this->last()), 'すぐには話さない');
        $this->assertDatabaseHas('reactions', ['emoji' => '👀']);

        $job = $this->reader()->next();
        $this->assertSame($asked->body, $job['request']['body']);
        $this->assertSame('大家', $job['requester']['name']);
        $this->assertNull($this->reader()->next(), '同じ頼みは 2 度渡さない');
        $rows = $this->reader()->look($job['id'], [['table' => 'diaries', 'contains' => ['body' => '棚']], ['table' => 'sessions']]);
        $this->assertSame('木工の記録', $rows[0]['rows'][0]['title']);
        $this->assertArrayHasKey('error', $rows[1]);

        $do = fn (string $title): array => ['type' => 'screen', 'route' => 'diary.update', 'params' => ['diary' => $diary->id], 'as' => $this->taro->id, 'input' => ['title' => $title, 'body' => '棚を作った', 'visibility' => 1]];
        $this->reader()->answer($job['id'], ['say' => '', 'changes' => [['line' => '日記の題を変える', 'do' => $do('棚を作った日'), 'undo' => $do('木工の記録')]]]);
        $ask = $this->last();
        $this->assertStringContainsString('日記の題を変える', $ask->body);
        $this->assertStringContainsString('diary.update（佐藤 健太 として）', $ask->body, 'AI の説明だけでなく、動かす手をそのまま見せる');
        $this->assertStringContainsString('title=棚を作った日', $ask->body);
        $this->assertSame('木工の記録', $diary->fresh()?->title);
        $this->press($ask);
        $this->assertSame('棚を作った日', $diary->fresh()?->title);
        $this->press($this->last());
        $this->assertSame('木工の記録', $diary->fresh()?->title, '元に戻せる');
        $this->assertSame(ManagerRead::DONE, ManagerRead::query()->sole()->status);
    }

    public function test_short_known_words_stay_instant_and_without_the_reader_it_works_as_before(): void
    {
        $this->say('管理人さん、なんかいい感じにして');
        $this->assertStringContainsString('まだ読み取れませんでした', $this->last()->body);
        $this->reader()->next();
        $this->say('管理人さん、名前を「雑談」に変えて');
        $this->assertStringContainsString('雑談', $this->last()->body);
        $this->assertSame(0, ManagerRead::query()->count());
    }

    public function test_a_reply_to_the_manager_goes_to_the_reader_without_calling_it(): void
    {
        $this->reader()->next();
        $this->say('管理人さん、名前を「雑談」に変えて');
        $ask = $this->last();
        $reply = $this->say('やっぱり「世間話」のほうがいいかな', $ask);
        $job = $this->reader()->next();
        $this->assertSame($reply->id, $job['request']['id']);
        $this->assertSame($ask->id, $job['replied_to']['id']);
        $this->reader()->answer($job['id'], ['changes' => [['kind' => 'name', 'value' => '世間話']]]);
        $this->press($this->last());
        $this->assertSame('世間話', $this->group->fresh()?->name);
    }

    public function test_it_only_talks_or_says_it_could_not_read(): void
    {
        $this->reader()->next();
        $this->say('管理人さん、最近のみんなの様子をまとめて教えてもらえますか、できれば短めで');
        $this->reader()->answer($this->reader()->next()['id'], ['say' => '静かです。']);
        $this->assertSame('静かです。', $this->last()->body);

        $this->say('管理人さん、最近のみんなの様子をまとめて教えてもらえますか、できれば長めで');
        $this->reader()->next();
        $this->travel(6)->minutes();
        $this->reader()->next();
        $this->assertStringContainsString('うまく読み取れませんでした', $this->last()->body, '答えが来ないまま 5 分たった');
    }

    public function test_it_refuses_acts_that_are_not_on_the_list(): void
    {
        foreach ([
            ['type' => 'screen', 'route' => 'login.store'],
            ['type' => 'screen', 'route' => 'diary.show', 'params' => ['diary' => 1]],
            ['type' => 'screen', 'route' => 'diary.update'],
            ['type' => 'screen', 'route' => 'diary.store', 'as' => 99999],
            ['type' => 'setting', 'key' => SnsSettingKey::AdminMailAddress->value, 'value' => 'x@example.com'],
            ['type' => 'member', 'act' => 'explode', 'id' => $this->taro->id],
            ['type' => 'shell'],
        ] as $do) {
            try {
                PowerCatalog::change(['line' => 'x', 'do' => $do], $this->siteAdmin);
                $this->fail(json_encode($do).' が通った');
            } catch (ManagerRefused) {
                $this->addToAssertionCount(1);
            }
        }
        $gone = PowerCatalog::change(['line' => '消す', 'do' => ['type' => 'screen', 'route' => 'diary.delete', 'params' => ['diary' => 1]], 'undo' => ['type' => 'screen', 'route' => 'diary.store']], $this->siteAdmin);
        $this->assertNull($gone['undo'], '消すものを、戻せるとは見せない');
    }

    public function test_the_tables_hide_keys_and_private_channels(): void
    {
        foreach (PowerTables::map() as $table => $columns) {
            $this->assertNotEmpty($columns, $table);
            foreach ($columns as $column) {
                $this->assertDoesNotMatchRegularExpression('/pass|token|secret|mail/', $column, $table);
            }
        }
        GroupMessage::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->taro->id, 'body' => 'ひみつの話']);
        $this->assertCount(1, PowerTables::look(['table' => 'group_messages', 'contains' => ['body' => 'ひみつ']]));
        DB::table('priv8_private_channels')->insert(['group_id' => $this->group->id, 'member_id' => $this->taro->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([], PowerTables::look(['table' => 'group_messages', 'contains' => ['body' => 'ひみつ']]));
        $this->assertSame([], PowerTables::look(['table' => 'priv8_manager_asks', 'where' => ['group_id' => $this->group->id]]));
        $this->expectException(ManagerRefused::class);
        PowerTables::look(['table' => 'members', 'where' => ['password' => 'x']]);
    }

    public function test_the_list_of_screens_has_inputs_and_no_dangerous_ones(): void
    {
        $screens = collect(PowerCatalog::screens())->keyBy('route');
        $this->assertArrayHasKey('title', $screens['diary.update']['input']);
        $this->assertArrayHasKey('body', $screens['group.talk.store']['input'] ?? $screens['diary.store']['input']);
        $this->assertFalse($screens->has('login.store'));
        $this->assertGreaterThan(80, $screens->count());
        $this->assertEmpty($screens->keys()->filter(fn (string $n): bool => preg_match('/password|passkey|livewire|token/', $n) === 1)->all());
    }

    public function test_it_is_off_where_the_power_is_off(): void
    {
        config(['priv8.manager_power' => false]);
        $this->assertNull($this->reader()->next());
        $this->assertFalse(ManagerReader::alive());
        $this->artisan('priv8:manager:read', ['step' => 'wait', '--seconds' => 0])->expectsOutputToContain('{"job":null}')->assertSuccessful();
    }
}
