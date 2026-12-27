<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Look\Look;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: 選んだ色を、ホームの大きな絵と Stock にも通す（look-reach） */
class LookReachTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default', 'priv8.basic_pages' => true, 'priv8.manager_ask' => true, 'priv8.manager_look' => true, 'priv8.look_reach' => true]);
        $this->member = Member::factory()->create();
        $this->actingAs($this->member);
    }

    public function test_the_picture_of_the_top_page_is_drawn_once_a_color_is_chosen(): void
    {
        $this->get('/')->assertInertia(fn ($page) => $page->component('priv8/top')->where('drawnPicture', false));

        $this->setSnsSetting(SnsSettingKey::BrandColor, '#aa0011');
        $this->get('/')->assertInertia(fn ($page) => $page->where('drawnPicture', true));

        $this->setSnsSetting(SnsSettingKey::BrandColor, '');
        Look::wear(['background' => '#0a0a0a', 'text' => '#eeeeee', 'accent' => '#aa0011', 'pattern' => 'none'], '黒と赤', $this->member);
        $this->get('/')->assertInertia(fn ($page) => $page->where('drawnPicture', true));
    }

    public function test_with_the_setting_off_nothing_changes(): void
    {
        $this->setSnsSetting(SnsSettingKey::BrandColor, '#aa0011');
        // 印が無いスクリプトは、画面の決まり（CSP）で止められる
        $this->assertMatchesRegularExpression('/<script nonce="[^"]+">document\.documentElement\.dataset\.lookReach/', (string) $this->get('/')->getContent());

        config(['priv8.look_reach' => false]);
        $response = $this->get('/')->assertInertia(fn ($page) => $page->where('drawnPicture', false));
        $this->assertStringNotContainsString('dataset.lookReach', (string) $response->getContent());
    }
}
