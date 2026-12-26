<?php

namespace Tests\Feature\Priv8;

use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\Events\MemberRegistered;
use App\Features\Auth\RegistrationMode;
use App\Features\Auth\RegistrationTokenSource;
use App\Features\Priv8DiscordLogin\DiscordAccount;
use App\Features\Priv8DiscordLogin\DiscordLoginController;
use App\Models\File;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Outbound\DiscordApi;
use App\Outbound\OutboundException;
use App\Outbound\SafeHttpFetcher;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\FakesOutboundTransport;
use Tests\TestCase;

/** priv8: Discord でのログイン（App\Features\Priv8DiscordLogin） */
class DiscordLoginTest extends TestCase
{
    use FakesOutboundTransport;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'openpne.surface_mode' => 'modern_default',
            'priv8.discord_login' => ['client_id' => 'cid', 'client_secret' => 'secret', 'guild_id' => '999', 'role_ids' => ''],
        ]);
        // アイコンの取得は上流の外向きの口を通る。名前を引けない偽物にしておき、本物の通信をしない
        $this->app->instance(SafeHttpFetcher::class, $this->fakeFetcher());
    }

    /** @var list<string> Discord の API に送った URL */
    private array $discordSent = [];

    /** @param  array<string, array{int, array<mixed>}>  $routes  パスの終わり => [状態, JSON] */
    private function bindDiscordApi(array $routes): void
    {
        $handler = function (RequestInterface $r) use ($routes) {
            $this->discordSent[] = (string) $r->getUri();
            foreach ($routes as $suffix => [$status, $json]) {
                if (str_ends_with($r->getUri()->getPath(), $suffix)) {
                    return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($json)));
                }
            }

            return Create::promiseFor(new Response(404, [], '{}'));
        };
        $this->app->instance(DiscordApi::class, new DiscordApi(new Client(['handler' => HandlerStack::create($handler)])));
    }

    /** @param  array<string, mixed>|null  $guildMember  null ならサーバーに参加していない */
    private function fakeDiscord(array $me, ?array $guildMember = ['roles' => []]): void
    {
        $this->bindDiscordApi([
            '/oauth2/token' => [200, ['access_token' => 'tok', 'token_type' => 'Bearer']],
            '/users/@me/guilds/999/member' => $guildMember === null ? [404, ['message' => 'Unknown Guild']] : [200, $guildMember],
            '/users/@me' => [200, $me + ['id' => '111', 'username' => 'burner', 'global_name' => 'Burner', 'verified' => true]],
        ]);
    }

    private function returnFromDiscord(): TestResponse
    {
        return $this->withSession([DiscordLoginController::SESSION_STATE => 'st'])->get('/auth/discord/callback?code=c&state=st');
    }

    public function test_the_button_shows_only_when_configured(): void
    {
        $this->get('/login')->assertInertia(fn (AssertableInertia $p) => $p->where('priv8DiscordLogin', true));

        config(['priv8.discord_login.client_secret' => null]);
        $this->get('/login')->assertInertia(fn (AssertableInertia $p) => $p->where('priv8DiscordLogin', false));
        $this->get('/auth/discord')->assertNotFound();
    }

    public function test_redirect_goes_to_discord_with_state(): void
    {
        $res = $this->get('/auth/discord');
        $res->assertRedirect();
        $url = $res->headers->get('Location');
        $this->assertStringStartsWith('https://discord.com/oauth2/authorize?', $url);
        $this->assertStringContainsString('guilds.members.read', urldecode($url));
        $this->assertStringContainsString('state='.session(DiscordLoginController::SESSION_STATE), $url);
    }

    public function test_a_wrong_state_is_refused(): void
    {
        $this->withSession([DiscordLoginController::SESSION_STATE => 'st'])->get('/auth/discord/callback?code=c&state=other')
            ->assertRedirect('/login')->assertSessionHas('error');
        $this->assertGuest('member');
    }

    public function test_someone_outside_the_server_is_refused(): void
    {
        Member::factory()->create(['email' => 'burner@example.com']);
        $this->fakeDiscord(['email' => 'burner@example.com'], guildMember: null);

        $this->returnFromDiscord()->assertRedirect('/login')->assertSessionHas('error');
        $this->assertGuest('member');
    }

    public function test_a_member_with_the_same_verified_email_is_linked_and_logged_in(): void
    {
        $member = Member::factory()->create(['email' => 'burner@example.com']);
        $this->fakeDiscord(['email' => 'Burner@Example.com']);

        $this->returnFromDiscord()->assertRedirect('/');
        $this->assertAuthenticatedAs($member, 'member');
        $this->assertSame($member->id, DiscordAccount::where('discord_user_id', '111')->value('member_id'));
    }

    public function test_an_unverified_email_does_not_link_an_existing_member(): void
    {
        Member::factory()->create(['email' => 'burner@example.com']);
        $this->fakeDiscord(['email' => 'burner@example.com', 'verified' => false]);

        $this->returnFromDiscord()->assertRedirect('/login')->assertSessionHas('error');
        $this->assertGuest('member');
        $this->assertSame(0, DiscordAccount::count());
    }

    public function test_a_linked_member_logs_in_even_after_changing_email(): void
    {
        $member = Member::factory()->create(['email' => 'new@example.com']);
        DiscordAccount::create(['member_id' => $member->id, 'discord_user_id' => '111']);
        $this->fakeDiscord(['email' => 'old@example.com']);

        $this->returnFromDiscord()->assertRedirect('/');
        $this->assertAuthenticatedAs($member, 'member');
    }

    public function test_a_rejected_member_cannot_log_in(): void
    {
        Member::factory()->create(['email' => 'burner@example.com', 'is_login_rejected' => true]);
        $this->fakeDiscord(['email' => 'burner@example.com']);

        $this->returnFromDiscord()->assertRedirect('/login')->assertSessionHas('error');
        $this->assertGuest('member');
    }

    public function test_a_member_with_two_factor_is_sent_to_password_login(): void
    {
        $m = Member::factory()->create(['email' => 'burner@example.com']);
        $m->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->fakeDiscord(['email' => 'burner@example.com']);

        $this->returnFromDiscord()->assertRedirect('/login')->assertSessionHas('error');
        $this->assertGuest('member');
    }

    public function test_a_required_role_is_enforced(): void
    {
        config(['priv8.discord_login.role_ids' => '42, 43']);
        Member::factory()->create(['email' => 'burner@example.com']);

        $this->fakeDiscord(['email' => 'burner@example.com'], ['roles' => ['7']]);
        $this->returnFromDiscord()->assertSessionHas('error');
        $this->assertGuest('member');
    }

    public function test_a_holder_of_a_required_role_logs_in(): void
    {
        config(['priv8.discord_login.role_ids' => '42, 43']);
        Member::factory()->create(['email' => 'burner@example.com']);
        $this->fakeDiscord(['email' => 'burner@example.com'], ['roles' => ['43']]);
        $this->returnFromDiscord()->assertRedirect('/');
        $this->assertAuthenticated('member');
    }

    public function test_a_newcomer_gets_a_registration_link_and_is_linked_after_registering(): void
    {
        $this->fakeDiscord(['email' => 'new@example.com']);

        $res = $this->returnFromDiscord();
        $this->assertSame(1, RegistrationToken::where('email', 'new@example.com')->count());
        $this->assertMatchesRegularExpression('#/register/[A-Za-z0-9]{40}$#', (string) $res->headers->get('Location'));
        $this->assertGuest('member');

        // 登録が済むと Discord と結ばれる
        $member = Member::factory()->create(['email' => 'new@example.com']);
        event(new MemberRegistered($member));
        $this->assertSame($member->id, DiscordAccount::where('discord_user_id', '111')->value('member_id'));
    }

    public function test_no_registration_when_registration_is_closed(): void
    {
        DB::table('sns_settings')->updateOrInsert(['key' => SnsSettingKey::RegistrationMode->value], ['value' => RegistrationMode::Closed->value]);
        app(SnsSettingService::class)->clearCache();
        $this->fakeDiscord(['email' => 'new@example.com']);

        $this->returnFromDiscord()->assertRedirect('/login')->assertSessionHas('error');
        $this->assertSame(0, RegistrationToken::count());
    }

    public function test_a_newcomer_from_discord_registers_without_a_password_under_the_discord_name(): void
    {
        $this->fakeDiscord(['email' => 'new@example.com'], ['roles' => [], 'nick' => 'ニックネーム']);
        $register = (string) $this->returnFromDiscord()->headers->get('Location');
        $path = (string) parse_url($register, PHP_URL_PATH);

        // 登録の画面には Discord のサーバーでの名前が渡る
        $this->get($path)->assertInertia(fn (AssertableInertia $p) => $p
            ->component('auth/register-complete')
            ->where('priv8DiscordSignup.name', 'ニックネーム')
            ->where('priv8DiscordSignup.email', 'new@example.com'));

        $this->post($path, ['name' => 'ニックネーム'])->assertRedirect();

        $member = Member::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame('ニックネーム', $member->name);
        $this->assertNotNull($member->password);
        $this->assertAuthenticatedAs($member, 'member');
        $this->assertSame($member->id, DiscordAccount::where('discord_user_id', '111')->value('member_id'));
    }

    public function test_an_ordinary_registration_still_needs_a_password(): void
    {
        $link = app(IssueRegistrationToken::class)->unmailedLink('plain@example.com', RegistrationTokenSource::AdminInvite);
        $path = (string) parse_url((string) $link, PHP_URL_PATH);

        $this->get($path)->assertInertia(fn (AssertableInertia $p) => $p->where('priv8DiscordSignup', null));
        $this->post($path, ['name' => 'Plain'])->assertSessionHasErrors('password');
        $this->assertSame(0, Member::where('email', 'plain@example.com')->count());
    }

    public function test_the_discord_icon_becomes_the_photo_when_there_is_none(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $this->resolvesTo('cdn.discordapp.com', ['162.159.129.233']);
        $this->queueBinary($png, 'image/png');
        $this->app->instance(SafeHttpFetcher::class, $this->fakeFetcher());
        $this->bindDiscordApi([
            '/oauth2/token' => [200, ['access_token' => 'tok']],
            '/users/@me/guilds/999/member' => [200, ['roles' => [], 'avatar' => 'gav']],
            '/users/@me' => [200, ['id' => '111', 'username' => 'burner', 'email' => 'burner@example.com', 'verified' => true, 'avatar' => 'uav']],
        ]);
        $member = Member::factory()->create(['email' => 'burner@example.com']);

        $this->returnFromDiscord()->assertRedirect('/');

        $this->assertTrue($member->avatar()->exists());
        $this->assertStringContainsString('/guilds/999/users/111/avatars/gav.png', (string) $this->outboundRequests[0]->getUri());
        $this->assertSame(['https://discord.com/api/v10/oauth2/token', 'https://discord.com/api/v10/users/@me', 'https://discord.com/api/v10/users/@me/guilds/999/member'], $this->discordSent);
    }

    public function test_an_existing_photo_is_kept(): void
    {
        $member = Member::factory()->create(['email' => 'burner@example.com']);
        $file = File::factory()->create();
        $member->avatar()->create(['file_id' => $file->id]);
        $this->fakeDiscord(['email' => 'burner@example.com', 'avatar' => 'uav']);

        $this->returnFromDiscord()->assertRedirect('/');

        $this->assertSame($file->id, $member->avatar()->value('file_id'));
        $this->assertSame([], $this->outboundRequests);
    }

    /** Discord の API の口（行き先が discord.com に決まっている）は、Discord ログインからしか使わない */
    public function test_the_discord_api_seam_is_reachable_only_from_the_discord_client(): void
    {
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = str_replace(app_path().'/', '', $file->getPathname());
            if (str_ends_with($relative, '.php') && ! in_array($relative, ['Outbound/DiscordApi.php', 'Features/Priv8DiscordLogin/DiscordClient.php'], true)
                && str_contains((string) file_get_contents($file->getPathname()), 'DiscordApi')) {
                $offenders[] = $relative;
            }
        }
        $this->assertSame([], $offenders);

        $this->expectException(OutboundException::class);
        (new DiscordApi)->get('//evil.example/x', 't');
    }
}
