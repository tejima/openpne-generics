<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8CheckLogin\CheckLogin;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Notifications\Auth\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** priv8: 画面の確認用のログイン（App\Features\Priv8CheckLogin） */
class CheckLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.check_login' => true, 'priv8.maps' => true, 'priv8.basic_pages' => true]);
    }

    private function link(): string
    {
        $this->assertSame(0, Artisan::call('priv8:check-login'));

        return trim(Artisan::output());
    }

    private function member(): Member
    {
        return Member::query()->where('email', CheckLogin::EMAIL)->sole();
    }

    public function test_off_by_default_and_issues_nothing_when_off(): void
    {
        $this->assertFalse((require config_path('priv8.php'))['check_login']);

        config(['priv8.check_login' => false]);
        $this->artisan('priv8:check-login')->assertFailed();
        $this->assertSame(0, Member::query()->count());
        $this->get('/priv8/check-login/'.str_repeat('a', 64))->assertNotFound();
    }

    public function test_the_link_signs_in_the_dedicated_member_once(): void
    {
        $group = Group::factory()->create(['is_default' => true]);
        $link = $this->link();

        $this->get($link)->assertRedirect('/home');
        $member = $this->member();
        $this->assertAuthenticatedAs($member, 'member');
        $this->assertFalse($member->isAdministrator());
        $this->assertTrue(GroupMember::query()->where(['group_id' => $group->getKey(), 'member_id' => $member->getKey()])->exists());
        $this->get('/home')->assertOk();
        $this->get('/map')->assertOk();

        // 同じリンクは2度使えない
        $this->app['auth']->guard('member')->logout();
        $this->flushSession();
        $this->get($link)->assertNotFound();
        $this->assertGuest('member');

        // 次のリンクは同じメンバーで、メンバーは増えない
        $this->get($this->link())->assertRedirect('/home');
        $this->assertSame(1, Member::query()->count());
    }

    public function test_the_link_expires(): void
    {
        $link = $this->link();
        $this->travel(CheckLogin::LINK_MINUTES + 1)->minutes();
        $this->get($link)->assertNotFound();
        $this->assertGuest('member');
    }

    public function test_the_session_only_looks(): void
    {
        $this->get($this->link());

        $this->post('/map/create', ['title' => 'x'])->assertForbidden();
        $this->post('/stock/x', ['content' => 'x', 'summary' => ''])->assertForbidden();
        $this->assertDatabaseCount('priv8_maps', 0);
    }

    public function test_the_session_ends_by_time_and_when_switched_off(): void
    {
        $this->get($this->link());
        $this->travel(31)->minutes();
        $this->get('/home')->assertRedirect(route('login'));
        $this->assertGuest('member');

        $this->get($this->link())->assertRedirect('/home');
        config(['priv8.check_login' => false]);
        $this->get('/home')->assertRedirect(route('login'));
        $this->assertGuest('member');
    }

    public function test_a_sign_in_by_any_other_way_is_dropped(): void
    {
        $this->link();
        $this->actingAs($this->member(), 'member')->get('/home')->assertRedirect(route('login'));
    }

    public function test_refuses_when_the_member_became_an_administrator_or_is_banned(): void
    {
        $link = $this->link();
        $this->member()->forceFill(['admin_granted_at' => now()])->save();
        $this->get($link)->assertNotFound();
        $this->artisan('priv8:check-login')->assertFailed();

        $this->member()->forceFill(['admin_granted_at' => null, 'is_login_rejected' => true])->save();
        $this->artisan('priv8:check-login')->assertFailed();
    }

    public function test_other_members_are_untouched_and_the_check_member_gets_no_mail(): void
    {
        $other = Member::factory()->create();
        $this->actingAs($other, 'member')->post('/map/create', ['title' => 'x'])->assertRedirect();
        $this->assertDatabaseCount('priv8_maps', 1);

        $this->link();
        config(['mail.default' => 'array']);
        $this->member()->notifyNow(new ResetPasswordNotification('t', 'ja'));
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        $other->notifyNow(new ResetPasswordNotification('t', 'ja'));
        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages());
    }
}
