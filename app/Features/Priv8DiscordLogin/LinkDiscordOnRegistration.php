<?php

namespace App\Features\Priv8DiscordLogin;

use App\Features\Auth\Events\MemberRegistered;

/**
 * priv8: Discord から登録に来た人（DiscordLoginController::register）の登録が済んだら、Discord のアカウントと結ぶ。
 * あわせて Discord のアイコンを写真にする。登録の画面ではメールアドレスは変えられない（リンクのアドレスに固定）ので、アドレスが同じかだけを見る。
 */
class LinkDiscordOnRegistration
{
    public function __construct(private readonly DiscordAvatar $avatar) {}

    public function handle(MemberRegistered $event): void
    {
        if (! app()->bound('session')) {
            return;
        }
        $pending = session()->get(DiscordLoginController::SESSION_PENDING);
        if (! is_array($pending) || ($pending['email'] ?? null) !== $event->member->email) {
            return;
        }
        session()->forget(DiscordLoginController::SESSION_PENDING);

        if (DiscordAccount::where('discord_user_id', $pending['discord_user_id'])->exists()) {
            return;
        }
        DiscordAccount::create([
            'member_id' => $event->member->getKey(),
            'discord_user_id' => $pending['discord_user_id'],
            'discord_username' => $pending['discord_username'] ?? null,
            'last_login_at' => now(),
        ]);
        // Discord のアイコンを写真にする
        $this->avatar->copyIfMissing($event->member, $pending['avatar_url'] ?? null);
    }
}
