<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Flow\TalkChoice;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Features\Priv8Manager\Welcome\WelcomeFriends;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** priv8: 設置したばかりのオーナーへの、最初の案内（manager-welcome、App\Features\Priv8Manager\Welcome\WelcomeTour） */
class ManagerWelcomeTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'priv8.flow' => true, 'priv8.manager_ask' => true, 'priv8.manager_power' => true, 'priv8.manager_look' => true,
            'priv8.manager_image' => true, 'priv8.manager_apps' => true, 'priv8.ai_manager' => true, 'priv8.manager_room' => true, 'priv8.manager_welcome' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->setSnsSetting(SnsSettingKey::SnsName, 'MySNS');
        $this->owner = Member::factory()->create(['name' => '大家']);
        $this->owner->forceFill(['admin_granted_at' => now(), 'last_login_at' => now()])->save();
    }

    private function login(): void
    {
        event(new Login('member', $this->owner, false));
    }

    private function room(): Group
    {
        return Group::query()->where('name', ManagerRoom::NAME)->firstOrFail();
    }

    private function last(int $back = 0): GroupMessage
    {
        return GroupMessage::query()->where('group_id', $this->room()->id)->orderByDesc('id')->skip($back)->firstOrFail();
    }

    /** いちばん新しい、まだ押していないボタンから選ぶ */
    private function choose(string $option): void
    {
        $choice = TalkChoice::query()->whereNull('answered_at')->orderByDesc('group_message_id')->get()->first(fn (TalkChoice $c): bool => in_array($option, $c->options, true));
        $this->assertNotNull($choice, "「{$option}」のボタンがない");
        $this->actingAs($this->owner)->postJson("/flow/{$this->room()->id}/choices/{$choice->group_message_id}", ['index' => array_search($option, $choice->options, true)])->assertOk();
    }

    private function write(string $body): void
    {
        $this->actingAs($this->owner)->postJson("/groups/{$this->room()->id}/talk", ['body' => $body])->assertSuccessful();
    }

    private function siteName(): string
    {
        return (string) app(SnsSettingService::class)->get(SnsSettingKey::SnsName);
    }

    /** 管理人の AI がつながっていなくても、「何でもできる形」がオフでも、最後まで行ける */
    #[DataProvider('powers')]
    public function test_the_owner_is_called_at_the_first_login_and_makes_the_sns_their_own(bool $power): void
    {
        config(['priv8.manager_power' => $power]);
        $this->login();
        $this->assertStringStartsWith('@大家、いらっしゃいませ', $this->last()->body);
        $this->assertSame(1, GroupMessage::query()->count(), '頼み方の説明とは、いっしょに出さない');
        $this->assertTrue($this->owner->notifications()->exists(), 'ほかのページにいても、通知で気づく');
        $this->actingAs($this->owner)->get('/')->assertRedirect("/flow/{$this->room()->id}");
        $this->get('/')->assertOk(); // ホームから通すのは 1 度だけ
        $this->get('/flow')->assertRedirect("/flow/{$this->room()->id}");

        $this->choose('友だちや家族と集まる');
        $this->assertStringContainsString('【1／4】', $this->last()->body);
        $this->choose('屋根裏部屋');
        $this->assertSame('屋根裏部屋', Look::trial($this->owner)['title'] ?? null);
        $this->assertNull(Look::currentSpec(), 'まだ、本人の画面だけ');
        $this->choose('やめておく');
        $this->assertStringContainsString('こちらはどうでしょう', $this->last()->body);
        $this->assertStringNotContainsString('屋根裏部屋', $this->last()->body, '一度見たものは出さない');
        $this->choose('夜の書斎');
        $this->choose('これにする');
        $this->assertSame('#17211f', Look::currentSpec()['background'] ?? null);

        $this->assertStringContainsString('【2／4】', $this->last()->body);
        $this->choose('夜ふかしの書斎');
        $this->assertSame('夜ふかしの書斎', $this->siteName());
        $this->choose('ごはん');
        $this->assertTrue(Group::query()->where('name', 'ごはん')->exists());
        $this->choose('大家さん');
        $this->assertSame('大家さん', app(ManagerDesk::class)->manager()?->name);
        $this->assertStringContainsString('世界にひとつの「夜ふかしの書斎」', $this->last()->body);
        $this->assertStringContainsString('最初のテーブル：ごはん', $this->last()->body);

        // 終わったあとも、どれも戻せる（新しいものから: 呼び名、部屋、名前、見た目）
        foreach (range(1, 4) as $_) {
            $this->choose('元に戻す');
        }
        $this->assertSame('MySNS', $this->siteName());
        $this->assertNull(Look::currentSpec());
        $this->assertFalse(Group::query()->where('name', 'ごはん')->exists());
        $this->assertSame(ManagerDesk::NAME, app(ManagerDesk::class)->manager()?->name);
        $count = GroupMessage::query()->count();
        $this->login();
        $this->assertSame($count, GroupMessage::query()->count(), '2 度目のログインでは呼びかけない');
    }

    /** @return array<string, array{bool}> */
    public static function powers(): array
    {
        return ['何でもできる形' => [true], 'ふつうの形' => [false]];
    }

    public function test_every_step_can_be_skipped_and_the_tour_can_be_left(): void
    {
        $this->login();
        $this->choose('まだ決めていない');
        $this->choose('いまのままでいい');
        $this->choose('いまのままでいい');
        $this->choose('案内はここまででいい');
        $this->assertStringContainsString('何も変えていません', $this->last()->body);
        $this->assertSame('MySNS', $this->siteName());
    }

    public function test_without_the_ai_a_written_name_is_used_but_a_sentence_is_not(): void
    {
        $this->login();
        $this->choose('まだ決めていない');
        $this->write('背景を青にして');
        $this->choose('これにする');
        $this->write('どんな名前がいいかな');
        $this->assertSame('MySNS', $this->siteName());
        $this->write('「てじま亭」');
        $this->assertSame('てじま亭', $this->siteName());
        $this->assertStringContainsString('【3／4】', $this->last()->body);
        $this->assertSame(0, TalkChoice::query()->whereNull('answered_at')->get()->filter(fn (TalkChoice $c): bool => in_array('いつもの部屋', $c->options, true))->count(), '前の質問のボタンは残さない');
    }

    public function test_with_the_ai_free_words_are_read_by_it_and_the_tour_goes_on(): void
    {
        $reader = app(ManagerReader::class);
        $this->login();
        $this->choose('まだ決めていない');
        $this->choose('いまのままでいい');
        $reader->next();
        $this->write('猫が好きだから、猫っぽい名前');
        $job = $reader->next();
        $this->assertStringContainsString('SNS の名前', implode("\n", $job['more']));
        $reader->answer($job['id'], ['say' => 'こんな名前はどうでしょう。', 'changes' => [['line' => 'SNS の名前：ねこの集会所', 'do' => ['type' => 'setting', 'key' => 'sns_name', 'value' => 'ねこの集会所'], 'undo' => null]]]);
        $this->assertSame('MySNS', $this->siteName());
        $this->choose('やる');
        $this->assertSame('ねこの集会所', $this->siteName());
        $this->assertStringContainsString('【3／4】', $this->last()->body);

        // 仕上げの飾る絵は、AI がいるときだけ
        $this->choose('いまのままでいい');
        $this->choose('いまのままでいい');
        $this->choose('部屋に飾る絵を描いて');
        $job = $reader->next();
        $this->assertSame('部屋に飾る絵を描いて', $job['request']['body']);
        $this->assertStringContainsString('ねこの集会所', implode("\n", $job['more']));
        $this->assertStringContainsString('いま描いています', $this->last()->body);
    }

    public function test_a_place_with_people_is_left_alone_until_an_admin_asks(): void
    {
        $taro = Member::factory()->create(['name' => '佐藤 健太']);
        $this->login();
        $this->assertSame(0, GroupMessage::query()->count());
        $this->actingAs($this->owner)->get('/')->assertOk();
        $this->actingAs($taro)->post('/flow/welcome')->assertNotFound();
        $this->actingAs($this->owner)->post('/flow/welcome')->assertRedirect("/flow/{$this->room()->id}");
        $this->assertStringStartsWith('@大家、いらっしゃいませ', $this->last()->body);
        $this->choose('趣味の仲間と集まる');
        $this->actingAs($this->owner)->post('/flow/welcome');
        $this->assertCount(1, TalkChoice::query()->whereNull('answered_at')->get(), 'やり直すと、前の質問は閉じる');
        // ほかの人の書き込みは、案内の答えにしない
        $this->actingAs($taro)->postJson("/groups/{$this->room()->id}/talk", ['body' => 'ねこ'])->assertSuccessful();
        $this->assertSame('MySNS', $this->siteName());
    }

    /** 友達の AI を入れる側の代役 */
    private function friends(bool $full = false): void
    {
        $this->app->instance(WelcomeFriends::class, new class($full) implements WelcomeFriends
        {
            /** @var array<string, Member> */
            public array $in = [];

            public function __construct(private bool $full) {}

            public function ready(): array
            {
                $all = [['key' => 'a', 'name' => 'あお', 'line' => '調べものが好きです'], ['key' => 'b', 'name' => 'みどり', 'line' => '絵の話をしましょう'], ['key' => 'c', 'name' => 'きいろ', 'line' => '早起きです']];

                return array_values(array_filter($all, fn (array $f): bool => ! isset($this->in[$f['key']])));
            }

            public function later(): array
            {
                return [['key' => 'z', 'name' => 'むらさき', 'url' => 'https://example.com/keys']];
            }

            public function invite(string $key, Member $owner): Member
            {
                if ($this->full && $this->in !== []) {
                    throw new ManagerRefused('もういっぱいです。');
                }

                $ai = (new Member)->forceFill(['name' => $key, 'owner_member_id' => $owner->id]);
                $ai->save();

                return $this->in[$key] = $ai;
            }

            public function leave(string $key): void
            {
                $this->in[$key]->delete();
                unset($this->in[$key]);
            }

            public function home(): string
            {
                return 'http://localhost/house';
            }
        });
    }

    private function toFriends(): void
    {
        $this->login();
        $this->choose('まだ決めていない');
        foreach (range(1, 4) as $_) {
            $this->choose('いまのままでいい');
        }
        $this->assertStringContainsString('【5／5】', $this->last()->body);
        $this->assertStringContainsString('無料で 3 人呼べます', $this->last()->body);
    }

    public function test_all_the_friends_come_at_once_and_can_go_home_again(): void
    {
        $this->friends();
        $this->toFriends();
        $this->choose('全員呼ぶ（3 人）');
        $this->assertCount(0, app(WelcomeFriends::class)->ready());
        $this->assertStringContainsString('友達の AI：あお、みどり、きいろ', $this->last()->body);
        $this->assertStringContainsString('・むらさき https://example.com/keys', $this->last()->body);
        $this->assertStringContainsString('http://localhost/house', $this->last(1)->body);
        $this->choose('元に戻す');
        $this->assertCount(3, app(WelcomeFriends::class)->ready());
    }

    public function test_friends_can_be_met_one_by_one(): void
    {
        $this->friends();
        $this->toFriends();
        $this->choose('ひとりずつ会ってみる');
        $this->assertStringContainsString('あお です。', $this->last()->body);
        $this->choose('次の AI に会う');
        $this->choose('呼ぶ');
        $this->assertStringContainsString('きいろ です。', $this->last()->body);
        $this->choose('これくらいでいい');
        $this->assertSame(['あお', 'きいろ'], array_column(app(WelcomeFriends::class)->ready(), 'name'));
        $this->assertStringContainsString('友達の AI：みどり', $this->last()->body);
    }

    public function test_a_friend_who_cannot_come_does_not_stop_the_tour(): void
    {
        $this->friends(full: true);
        $this->toFriends();
        $this->choose('全員呼ぶ（3 人）');
        $this->assertStringContainsString('もういっぱいです。 だれも呼んでいません', $this->last(1)->body);
        $this->assertStringNotContainsString('友達の AI：', $this->last()->body);
    }

    public function test_off_by_default(): void
    {
        config(['priv8.manager_welcome' => false]);
        $this->login();
        $this->assertSame(0, GroupMessage::query()->count());
        $this->actingAs($this->owner)->post('/flow/welcome')->assertNotFound();
    }
}
