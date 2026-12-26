<?php

namespace App\Features\Priv8DiscordLogin;

use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\Actions\IssueResult;
use App\Features\Auth\RegistrationMode;
use App\Features\Auth\RegistrationTokenSource;
use App\Models\Member;
use App\Support\Priv8Emoji;
use App\Support\Priv8Query;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * priv8: Discord でのログイン（/auth/discord）。
 *
 * - 入れるのは、設定したサーバー（PRIV8_DISCORD_GUILD_ID）に参加している人だけ。ロール（PRIV8_DISCORD_ROLE_IDS）を
 *   決めてあれば、そのどれかを持つ人だけ
 * - Discord と結びついたメンバーがいれば、その人としてログインする
 * - いなければ、Discord で確認済みのメールアドレスと同じメンバーに結びつけてログインする
 * - それもいなければ、そのアドレスの登録リンク（管理者の招待と同じ扱い）を出して登録の画面へ送る。登録が済んだら
 *   LinkDiscordOnRegistration が結びつける。登録が止められている（closed）サイトでは登録させない
 * - パスワードのログインと同じく、AI アカウントとログインを止められたメンバーは入れない。二段階認証を使っている人は
 *   Discord を通すとそれを飛ばせてしまうので、メールアドレスとパスワードでのログインに回す
 * - 写真の無いメンバーには、Discord のアイコン（サーバーでのアイコンを優先）を写真にする（DiscordAvatar）
 */
class DiscordLoginController
{
    public const SESSION_STATE = 'priv8.discord.state';

    public const SESSION_PENDING = 'priv8.discord.pending';

    public function redirect(Request $request, DiscordClient $discord): RedirectResponse
    {
        abort_unless(DiscordClient::enabled(), 404);

        $state = Str::random(40);
        $request->session()->put(self::SESSION_STATE, $state);

        return redirect()->away($discord->authorizeUrl($state));
    }

    public function callback(Request $request, DiscordClient $discord, IssueRegistrationToken $issue, DiscordAvatar $avatar): RedirectResponse
    {
        abort_unless(DiscordClient::enabled(), 404);

        $expected = $request->session()->pull(self::SESSION_STATE);
        $state = Priv8Query::text($request, 'state');
        if (! is_string($expected) || $state === '' || ! hash_equals($expected, $state)) {
            return $this->fail('もう一度、Discord でログインからやり直してください。');
        }

        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            // 同意の画面で断った、または prompt=none で同意がまだ無かった。後者は同意の画面を出してやり直す
            if ($request->query('error') === 'consent_required' || $request->query('error') === 'interaction_required') {
                $request->session()->put(self::SESSION_STATE, $state = Str::random(40));

                return redirect()->away(str_replace('prompt=none', 'prompt=consent', $discord->authorizeUrl($state)));
            }

            return $this->fail('Discord でのログインが取り消されました。');
        }

        try {
            $user = $discord->user($code);
        } catch (RuntimeException $e) {
            Log::warning('priv8 discord login: '.$e->getMessage());

            return $this->fail('Discord との通信に失敗しました。しばらくしてからやり直してください。');
        }

        if (! $user->inGuild || ! $this->hasAllowedRole($user)) {
            SecurityLog::event('priv8.discord.refused', ['discord_user_id' => $user->id, 'in_guild' => $user->inGuild]);

            return $this->fail('このサイトの Discord サーバーに参加している人だけが、Discord でログインできます。');
        }

        $account = DiscordAccount::where('discord_user_id', $user->id)->first();
        $member = $account?->member;

        if ($member === null && $user->email !== null && $user->emailVerified) {
            $member = Member::where('email', $user->email)->first();
        }

        if ($member === null) {
            return $this->register($request, $user, $issue);
        }

        if ($member->isAiAccount() || $member->is_login_rejected) {
            SecurityLog::event('priv8.discord.refused', ['discord_user_id' => $user->id, 'member_id' => $member->getKey()]);

            return $this->fail('このアカウントではログインできません。');
        }
        if ($member->two_factor_confirmed_at !== null) {
            return $this->fail('二段階認証を使っているアカウントは、メールアドレスとパスワードでログインしてください。');
        }

        DiscordAccount::updateOrCreate(
            ['member_id' => $member->getKey()],
            ['discord_user_id' => $user->id, 'discord_username' => $user->username, 'last_login_at' => now()],
        );

        // 写真が無ければ Discord のアイコンを写真にする
        $avatar->copyIfMissing($member, $user->avatarUrl);

        Auth::guard('member')->login($member);
        $request->session()->regenerate();
        SecurityLog::event('priv8.discord.login', ['member_id' => $member->getKey(), 'discord_user_id' => $user->id]);

        return redirect()->intended('/');
    }

    private function register(Request $request, DiscordUser $user, IssueRegistrationToken $issue): RedirectResponse
    {
        if ($user->email === null || ! $user->emailVerified) {
            return $this->fail('Discord のメールアドレスが確認済みになっていないため、登録できません。Discord でメールアドレスを確認してから、やり直してください。');
        }
        if (! RegistrationMode::current()->allowsAdminInvite()) {
            return $this->fail('いまは新しい登録を受け付けていません。');
        }

        $link = $issue->unmailedLink($user->email, RegistrationTokenSource::AdminInvite);
        if ($link instanceof IssueResult) {
            return $this->fail($link === IssueResult::CapacityFull
                ? 'メンバーの数が上限に達しているため、いまは登録できません。'
                : '登録の準備に失敗しました。もう一度やり直してください。');
        }

        $request->session()->put(self::SESSION_PENDING, [
            'discord_user_id' => $user->id,
            'discord_username' => $user->username,
            'email' => $user->email,
            // 名前に絵文字は使えないので、Discord の表示名から取り除く。全部が絵文字ならユーザー名にする
            'name' => Priv8Emoji::strip($user->displayName) ?: $user->username,
            'avatar_url' => $user->avatarUrl,
        ]);
        SecurityLog::event('registration.link_printed', ['email' => $user->email, 'via' => 'priv8.discord']);

        return redirect()->to($link);
    }

    private function hasAllowedRole(DiscordUser $user): bool
    {
        $allowed = array_filter(array_map(Str::trim(...), explode(',', (string) config('priv8.discord_login.role_ids'))));

        return $allowed === [] || array_intersect($allowed, $user->roles) !== [];
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect()->route('login')->with('error', $message);
    }
}
