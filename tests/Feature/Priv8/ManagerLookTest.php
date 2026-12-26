<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Look\Color;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Look\LookStyle;
use App\Features\Priv8Look\LookWords;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** priv8: 管理人に色と背景を頼み、試着して変える（manager-look、App\Features\Priv8Look） */
class ManagerLookTest extends TestCase
{
    use RefreshDatabase;

    private Member $siteAdmin;

    private Member $taro;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'priv8.manager_ask' => true, 'priv8.manager_power' => true, 'priv8.manager_look' => true, 'priv8.ai_manager' => true]);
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

    private function press(GroupMessage $message, int $index = 0): GroupMessage
    {
        $this->actingAs($this->siteAdmin)->postJson("/flow/{$this->group->id}/choices/{$message->id}", ['index' => $index])->assertStatus(200);

        return $this->last();
    }

    private function css(?Member $as): string
    {
        if ($as === null) {
            auth('member')->logout();

            return $this->getJson('/priv8/look')->assertOk()->json('css');
        }

        return $this->actingAs($as)->getJson('/priv8/look')->assertOk()->json('css');
    }

    public function test_only_the_person_who_asked_tries_it_on_until_they_choose_it(): void
    {
        $ask = $this->say('管理人さん、夜の酒場っぽくして');
        $this->assertStringContainsString('見た目：夜の酒場', $ask->body);
        $this->assertStringContainsString('あなたの画面だけ試着', $ask->body);
        $this->assertStringContainsString('#1d1410', $this->css($this->siteAdmin));
        $this->assertSame('', $this->css($this->taro));
        $this->assertSame('', $this->css(null));
        $this->actingAs($this->siteAdmin)->getJson('/priv8/look')->assertJsonPath('trial.message', $ask->id)->assertJsonPath('scheme', 'dark');

        $done = $this->press($ask);
        $this->assertStringContainsString('#1d1410', $this->css($this->taro));
        $this->assertStringContainsString('#1d1410', $this->css(null), 'ログインの画面も');
        $this->actingAs($this->taro)->get('/flow/'.$this->group->id)->assertOk()->assertSee('--background:#1d1410', false);

        $this->press($done);
        $this->assertSame('', $this->css($this->taro), '元に戻す');
    }

    public function test_a_reply_moves_the_trial_a_little_and_declining_takes_it_off(): void
    {
        $first = $this->say('管理人さん、背景を青にして');
        $blue = Look::trial($this->siteAdmin)['spec']['background'];
        $second = $this->say('もう少し暗くして', $first);
        $this->assertNotSame($first->id, $second->id);
        $darker = Look::trial($this->siteAdmin)['spec']['background'];
        $this->assertGreaterThan(Color::contrast($blue, '#ffffff'), Color::contrast($darker, '#ffffff'));
        $this->assertStringContainsString('試着をやめました', $this->press($second, 1)->body);
        $this->assertNull(Look::trial($this->siteAdmin), 'やめたら、前の試着に戻らない');
        $this->assertSame('', $this->css($this->siteAdmin));
    }

    public function test_going_back_to_the_plain_look_can_itself_be_undone(): void
    {
        $this->press($this->say('管理人さん、和風にして'));
        $back = $this->press($this->say('管理人さん、もとの見た目に戻して'));
        $this->assertSame('', $this->css($this->taro));
        $this->press($back);
        $this->assertStringContainsString('#f6f0e2', $this->css($this->taro));
    }

    public function test_an_undo_leaves_a_look_chosen_later(): void
    {
        $first = $this->press($this->say('管理人さん、和風にして'));
        $this->press($this->say('管理人さん、海っぽくして'));
        $this->assertStringContainsString('あとから変わっていた', $this->press($first)->body);
        $this->assertStringContainsString('#08283a', $this->css($this->taro));
    }

    /** @return array<string, array{string, string|null}> */
    public static function words(): array
    {
        return [
            '場面' => ['クリスマスの雰囲気にして', 'クリスマス'], '色' => ['背景を赤にして', '背景が赤色'], 'ボタン' => ['ボタンの色をオレンジに変えて', 'ボタンがオレンジ'],
            '戻す' => ['見た目を元に戻して', 'もとの見た目'], '海の話' => ['海に行きたい', null], '名前' => ['名前を「海」にして', null], '日記' => ['日記「青い背景」を消して', null],
            'グループ' => ['「夜の酒場」というグループを作って', null], '質問' => ['いまの背景は何色？', null],
        ];
    }

    #[DataProvider('words')]
    public function test_it_reads_plain_words(string $text, ?string $title): void
    {
        $this->assertSame($title, LookWords::read($text, null)['value'] ?? null);
    }

    public function test_text_stays_readable_whatever_colours_are_asked_for(): void
    {
        foreach (['#000000', '#ffffff', '#808080', '#ff0000', '#ffff00', '#0000ff', '#767676'] as $ground) {
            foreach (['#000000', '#ffffff', '#808080', '#ff00ff'] as $ink) {
                $css = LookStyle::css(['background' => $ground, 'text' => $ink, 'accent' => $ink, 'pattern' => 'glow']);
                foreach (['foreground' => 'background', 'muted-foreground' => 'background', 'link' => 'card', 'color-dc-text' => 'color-dc-main', 'color-dc-muted' => 'color-dc-main'] as $front => $back) {
                    preg_match("/--{$front}:(#[0-9a-f]{6})/", $css, $f);
                    preg_match("/--{$back}:(#[0-9a-f]{6})/", $css, $b);
                    $this->assertGreaterThanOrEqual(4.4, Color::contrast($f[1], $b[1]), "{$front} on {$back}: {$ground} {$ink}");
                }
            }
        }
    }

    public function test_the_reader_can_choose_its_own_colours_but_not_write_css(): void
    {
        $reader = app(ManagerReader::class);
        $reader->next();
        $this->say('管理人さん、雨の日の図書館みたいな、しっとりした落ち着く感じの色合いにできるかな');
        $job = $reader->next();
        $this->assertContains('glow', $job['look']['patterns']);
        $look = ['background' => '#232a2e', 'text' => '#e4e0d4', 'accent' => '#8fae9b', 'pattern' => 'none'];
        try {
            $reader->answer($job['id'], ['changes' => [['kind' => 'look', 'value' => 'x', 'look' => ['background' => 'red;}body{display:none'] + $look]]]);
            $this->fail('色でないものが通った');
        } catch (ManagerRefused) {
            $this->addToAssertionCount(1);
        }
        $reader->answer($job['id'], ['changes' => [['kind' => 'look', 'value' => '雨の日の図書館', 'look' => $look]]]);
        $this->assertStringContainsString('#232a2e', $this->css($this->siteAdmin));
    }

    public function test_it_is_nowhere_while_the_setting_is_off(): void
    {
        $this->press($this->say('管理人さん、和風にして'));
        config(['priv8.manager_look' => false]);
        $this->getJson('/priv8/look')->assertNotFound();
        $this->get('/flow/'.$this->group->id)->assertOk()->assertDontSee('priv8-look', false);
    }
}
