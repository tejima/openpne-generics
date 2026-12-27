<?php

namespace Tests\Feature\Priv8;

use App\Features\Auth\RegistrationTokenSource;
use App\Features\Priv8LoginFace\LoginFace;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Manager\ManagerRefused;
use App\Models\Member;
use App\Notifications\Auth\RegistrationLinkNotification;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: ログインしていない人に見せる画面だけ、別の名前と色にする（login-face、App\Features\Priv8LoginFace） */
class LoginFaceTest extends TestCase
{
    use RefreshDatabase;

    private const LOOK = ['background' => '#ffffff', 'text' => '#222222', 'accent' => '#3b6ea5', 'pattern' => 'none'];

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default', 'priv8.login_face' => true, 'priv8.manager_ask' => true, 'priv8.manager_look' => true]);
        $this->setSnsSetting(SnsSettingKey::SnsName, '黒曜結社');
        $this->setSnsSetting(SnsSettingKey::SnsTitle, '世界を裏から');
        $this->setSnsSetting(SnsSettingKey::BrandColor, '#aa0011');
        $this->member = Member::factory()->create();
        Look::wear(['background' => '#0a0a0a', 'text' => '#eeeeee', 'accent' => '#aa0011', 'pattern' => 'none'], '黒と赤', $this->member);
    }

    public function test_a_visitor_sees_the_front_and_a_member_sees_the_real_one(): void
    {
        LoginFace::put(['name' => '駅前将棋同好会'] + self::LOOK);

        foreach (['/login', '/forgot-password', '/privacy'] as $path) {
            $html = (string) $this->get($path)->assertOk()->getContent();
            $this->assertStringContainsString('駅前将棋同好会', json_decode('"'.addcslashes($html, "\"\n\r\t").'"') ?? $html);
            foreach (['黒曜結社', trim((string) json_encode('黒曜結社'), '"'), '世界を裏から', '#aa0011', '#0a0a0a'] as $inside) {
                $this->assertStringNotContainsString($inside, $html, $path);
            }
        }
        $this->get('/login')->assertInertia(fn ($page) => $page->where('name', '駅前将棋同好会')->where('snsLogo.color', '#3b6ea5'));
        $this->getJson('/manifest.webmanifest')->assertJsonPath('name', '駅前将棋同好会');
        $this->assertStringContainsString('--background:#ffffff', $this->getJson('/priv8/look')->json('css'));
        $front = $this->get('/favicon.svg')->assertOk()->getContent();
        $this->assertStringContainsString('駅', (string) $front);

        $this->actingAs($this->member);
        $this->get('/privacy')->assertInertia(fn ($page) => $page->where('name', '黒曜結社')->where('snsLogo.color', '#aa0011'));
        $this->assertStringContainsString('--background:#0a0a0a', $this->getJson('/priv8/look')->json('css'));
        $this->assertSame(['黒曜結社', '#aa0011'], [sns_name(), brand_color()]);
    }

    public function test_the_mail_to_someone_not_yet_inside_carries_the_front_name(): void
    {
        LoginFace::put(['name' => '駅前将棋同好会']);
        $mail = (new RegistrationLinkNotification('token', 'ja', RegistrationTokenSource::Selfservice))->toMail(new \stdClass);

        $this->assertSame('駅前将棋同好会', $mail->from[1]);
        $this->assertStringNotContainsString('黒曜結社', $mail->subject.$mail->viewData['body']);
        $this->assertSame('黒曜結社', sns_name());
    }

    public function test_a_name_alone_keeps_the_colors_and_none_puts_it_back(): void
    {
        LoginFace::put(['name' => '駅前将棋同好会']);
        $this->get('/login')->assertInertia(fn ($page) => $page->where('name', '駅前将棋同好会')->where('snsLogo.color', '#aa0011'));

        LoginFace::put(null);
        $this->get('/login')->assertInertia(fn ($page) => $page->where('name', '黒曜結社'));
    }

    public function test_it_is_refused_without_a_name_or_with_the_setting_off(): void
    {
        LoginFace::put(['name' => '表']);
        config(['priv8.login_face' => false]);
        $this->get('/login')->assertInertia(fn ($page) => $page->where('name', '黒曜結社'));

        config(['priv8.login_face' => true]);
        $this->expectException(ManagerRefused::class);
        LoginFace::put(['name' => ' '] + self::LOOK);
    }
}
