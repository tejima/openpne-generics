<?php

declare(strict_types=1);

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\Priv8House\House;
use App\Features\Priv8House\HouseHealth;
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

/** name-signs: 定期実行の bot の調子を「AI 正常」🟢・「AI トラブル」⚠️ のグループで表し、名前の後ろに出す */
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

    /** 決めた仕事を持つ bot を 1 つ用意する */
    private function bot(): Member
    {
        $bot = Member::factory()->aiAccount($this->owner)->create(['name' => 'Shop']);
        config(['app.url' => 'https://sns.test', 'priv8_bots' => ['sns.test' => [$bot->id => ['jobs' => ['同期' => ['hours' => 9]]]]]]);

        return $bot;
    }

    private function say(Member $member, string $body): void
    {
        GroupMessage::factory()->create(['group_id' => House::groupId(), 'member_id' => $member->id, 'body' => $body, 'created_at' => now()]);
    }

    private function named(Member $member): string
    {
        $this->app->forgetScopedInstances();

        return (string) MemberNames::decorated($member);
    }

    public function test_only_the_reporting_bots_are_in_the_two_groups(): void
    {
        $bot = $this->bot();
        $kilo = Member::query()->findOrFail(DB::table('priv8_house_members')->where('key', 'kilo')->value('member_id'));
        $this->say($bot, 'ℹ️ 同期: 成功');
        $this->artisan('priv8:ai-status')->assertSuccessful();
        $this->assertSame(['Shop🟢', 'Kilo', 'Taro'], [$this->named($bot), $this->named($kilo), $this->named($this->owner)]);

        // 前に入っていた会話用の AI は、次の見回りで外れる。グループの管理者は残る
        $ok = Group::query()->where('name', 'AI 正常')->sole();
        DB::table('group_members')->insert(['group_id' => $ok->id, 'member_id' => $kilo->id, 'role' => GroupRole::Member->value, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('Kilo🟢', $this->named($kilo));
        $this->assertSame(1, app(HouseHealth::class)->sync());
        $this->assertSame('Kilo', $this->named($kilo));
        $this->assertEqualsCanonicalizing([$this->owner->id, $bot->id], DB::table('group_members')->where('group_id', $ok->id)->pluck('member_id')->all());

        $this->say($bot, '❌ 同期: 失敗');
        app(HouseHealth::class)->sync();
        $this->assertSame('Shop⚠️', $this->named($bot));
        // もう一度流しても、変わらなければ何もしない
        $this->assertSame(0, app(HouseHealth::class)->sync());
        $this->assertSame(1, Group::query()->where('name', 'AI トラブル')->count());
        $this->assertSame(JoinPolicy::Approval, $ok->register_policy);

        $this->actingAs($this->owner)->get('/house')->assertInertia(fn (AssertableInertia $p) => $p->where("priv8NameSigns.{$bot->id}.0.emoji", '⚠️')->missing("priv8NameSigns.{$kilo->id}")->missing('house.people.0.trouble'));
        $this->get("/member/{$bot->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('priv8Badges.0.name', 'AI トラブル'));
    }

    public function test_turned_off_it_moves_no_one_and_the_signs_go_away(): void
    {
        $bot = $this->bot();
        $this->say($bot, 'ℹ️ 同期: 成功');
        app(HouseHealth::class)->sync();
        config(['priv8.ai_status' => false, 'priv8.name_signs' => false]);
        $this->assertSame('Shop', $this->named($bot));
        $this->assertSame(0, app(HouseHealth::class)->sync());
        $this->actingAs($this->owner)->get('/house')->assertInertia(fn (AssertableInertia $p) => $p->where('priv8NameSigns', [])->where('house.bots', []));
        $this->assertNotNull(House::group());
        $this->assertFalse(collect(app(Schedule::class)->events())->contains(fn ($e): bool => str_contains((string) $e->command, 'ai-status')));
    }

    public function test_a_bot_with_scheduled_jobs_is_judged_by_its_own_reports(): void
    {
        $this->freezeSecond();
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
