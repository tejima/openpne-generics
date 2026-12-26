<?php

declare(strict_types=1);

namespace Tests\Feature\Priv8;

use App\Features\Group\JoinPolicy;
use App\Features\Priv8House\House;
use App\Features\Priv8House\HouseBrains;
use App\Features\Priv8House\HouseHealth;
use App\Features\Priv8House\HouseKey;
use App\Features\Priv8House\MoveIn;
use App\Features\Priv8MemberNames\MemberNames;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** name-signs: 家の AI の調子を「AI 正常」🟢・「AI トラブル」⚠️ のグループで表し、名前の後ろに出す */
class AiStatusTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default', 'priv8.house' => true, 'priv8.house_wake' => true, 'priv8.ai_status' => true, 'priv8.name_signs' => true]);
        $this->owner = Member::factory()->administrator()->create(['name' => 'Taro']);
        app(MoveIn::class)(['kilo', 'solar', 'gemini', 'big-pickle', 'chatgpt', 'claude'], $this->owner);
    }

    /** @param array<string, array{int, string|null}> $who 名札 => 失敗した回数と理由 */
    private function woke(array $who): void
    {
        HouseBrains::keep(['heard' => 0, 'who' => array_map(fn (array $w): array => ['due' => 0, 'at' => now()->getTimestamp(), 'fails' => $w[0], 'day' => '2026-12-27', 'used' => 1, 'note' => $w[1]], $who)]);
    }

    private function named(string $key): string
    {
        $this->app->forgetScopedInstances();

        return (string) MemberNames::decorated(Member::query()->findOrFail(DB::table('priv8_house_members')->where('key', $key)->value('member_id')));
    }

    public function test_the_ais_move_between_the_two_groups_as_their_condition_changes(): void
    {
        $this->woke(['kilo' => [0, null], 'solar' => [1, '返事がなかった']]);
        HouseKey::door('chatgpt', $this->owner, false);
        HouseKey::door('claude', $this->owner, false);
        DB::table('priv8_house_members')->where('key', 'claude')->update(['seen_at' => now()->subDay()]);
        $this->artisan('priv8:ai-status')->assertSuccessful();

        $this->assertSame('Kilo🟢', $this->named('kilo'));
        $this->assertSame('Solar⚠️', $this->named('solar'));
        // 鍵がない・この家では動かせない
        $this->assertSame('Gemini⚠️', $this->named('gemini'));
        $this->assertSame('Big Pickle⚠️', $this->named('big-pickle'));
        // 自分のアプリから来る AI は、来ていれば正常。まだ来ていなければ、分からないので付けない
        $this->assertSame('Claude🟢', $this->named('claude'));
        $this->assertSame('ChatGPT', $this->named('chatgpt'));
        // グループの管理者として入っている人には付かない
        $this->assertSame('Taro', MemberNames::decorated($this->owner));

        $this->woke(['kilo' => [2, '時間切れ'], 'solar' => [0, null]]);
        $this->travel(8)->days();
        $this->artisan('priv8:ai-status')->assertSuccessful();
        $this->assertSame('Kilo⚠️', $this->named('kilo'));
        $this->assertSame('Solar🟢', $this->named('solar'));
        $this->assertSame('Claude', $this->named('claude'));

        // もう一度流しても、変わらなければ何もしない
        $this->assertSame(0, app(HouseHealth::class)->sync());
        $this->assertSame(1, Group::query()->where('name', 'AI トラブル')->count());
        $this->assertSame(JoinPolicy::Approval, Group::query()->where('name', 'AI 正常')->sole()->register_policy);
    }

    public function test_the_house_tells_why_and_the_pages_carry_the_signs(): void
    {
        $this->woke(['kilo' => [0, null], 'solar' => [1, '返事がなかった']]);
        app(HouseHealth::class)->sync();
        $people = collect($this->actingAs($this->owner)->getJson('/house/state')->assertOk()->json('people'))->keyBy('key');
        $this->assertSame([null, true], [$people['kilo']['trouble'], $people['kilo']['fine']]);
        $this->assertSame(['返事がなかった', false], [$people['solar']['trouble'], $people['solar']['fine']]);
        $this->assertSame([null, false], [$people['chatgpt']['trouble'], $people['chatgpt']['fine']]);

        $signs = fn (AssertableInertia $p) => $p->where("priv8NameSigns.{$people['solar']['id']}.0.emoji", '⚠️')->missing("priv8NameSigns.{$this->owner->id}");
        $this->get('/house')->assertInertia($signs);
        $this->get("/member/{$people['solar']['id']}")->assertInertia(fn (AssertableInertia $p) => $p->where('priv8Badges.0.name', 'AI トラブル'));
    }

    public function test_turned_off_it_moves_no_one_and_the_signs_go_away(): void
    {
        $this->woke(['kilo' => [0, null]]);
        app(HouseHealth::class)->sync();
        config(['priv8.ai_status' => false, 'priv8.name_signs' => false]);
        $this->assertSame('Kilo', $this->named('kilo'));
        $this->assertSame(0, app(HouseHealth::class)->sync());
        $this->actingAs($this->owner)->get('/house')->assertInertia(fn (AssertableInertia $p) => $p->where('priv8NameSigns', [])->where('house.people.0.trouble', null)->where('house.people.0.fine', false));
        $this->assertNotNull(House::group());
        $this->assertFalse(collect(app(Schedule::class)->events())->contains(fn ($e): bool => str_contains((string) $e->command, 'ai-status')));
    }

    public function test_a_bot_with_scheduled_jobs_is_judged_by_its_own_reports(): void
    {
        [$shop, $log, $quiet] = Member::factory()->count(3)->aiAccount($this->owner)->create()->all();
        config(['app.url' => 'https://sns.test', 'priv8_bots' => ['sns.test' => [
            $shop->id => ['jobs' => ['同期' => ['hours' => 9], '前日メール' => ['hours' => 27]]],
            $log->id => ['jobs' => ['控え' => ['hours' => 27], '点検' => ['hours' => 27, 'asks' => true], 'デプロイ' => ['hours' => null]]],
            $quiet->id => ['hours' => 27],
            999999 => ['hours' => 27],
        ]]]);
        $say = fn (Member $m, string $body, int $hoursAgo) => GroupMessage::factory()->create(['group_id' => House::groupId(), 'member_id' => $m->id, 'body' => $body, 'created_at' => now()->subHours($hoursAgo)]);
        $say($shop, '❌ 同期：failure', 10);
        $say($shop, 'ℹ️ 同期: 成功（1分）', 2);
        $say($shop, 'ℹ️ 前日メール: 成功', 20);
        $say($log, 'ℹ️ 控え: 取りました', 30);
        $say($log, '🔥 控え: 失敗しました', 6);
        $say($log, '⚠️ 点検: 判断をお願いします', 5);
        $say($log, 'ℹ️ デプロイ: 出した', 200);
        $say($quiet, 'おはよう', 72);
        app(HouseHealth::class)->sync();

        $sign = function (Member $m): string {
            $this->app->forgetScopedInstances();

            return mb_substr((string) MemberNames::decorated($m), mb_strlen($m->name));
        };
        $this->assertSame(['🟢', '⚠️', '⚠️'], [$sign($shop), $sign($log), $sign($quiet)]);
        $this->actingAs($this->owner)->getJson('/house/state')
            ->assertJsonCount(3, 'bots')
            ->assertJsonPath('bots.1.jobs.0', ['name' => '控え', 'ok' => false, 'at' => now()->subHours(6)->toIso8601String(), 'note' => '失敗しました'])
            ->assertJsonPath('bots.1.jobs.1.ok', true)->assertJsonPath('bots.1.jobs.2.ok', true)
            ->assertJsonPath('bots.2.jobs.0.note', '3 日、報告がありません');

        // 報告が来なくなったら、成功で終わっていても ⚠️ に変わる
        $this->travel(8)->hours();
        app(HouseHealth::class)->sync();
        $this->assertSame('⚠️', $sign($shop));
    }
}
