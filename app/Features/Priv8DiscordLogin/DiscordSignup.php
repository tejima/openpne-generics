<?php

namespace App\Features\Priv8DiscordLogin;

/**
 * priv8: Discord から登録に来た人の、セッションに置いた情報（DiscordLoginController::register が置き、
 * LinkDiscordOnRegistration が消す）。登録の画面と登録の処理が「Discord から来た人か」を見るのに使う。
 */
final class DiscordSignup
{
    /** @return array{discord_user_id: string, discord_username: string|null, email: string, name: string}|null */
    public static function pending(): ?array
    {
        if (! app()->bound('session')) {
            return null;
        }
        $p = session()->get(DiscordLoginController::SESSION_PENDING);

        return is_array($p) && is_string($p['email'] ?? null) ? $p : null;
    }

    public static function pendingFor(?string $email): bool
    {
        $p = self::pending();

        return $p !== null && is_string($email) && $p['email'] === mb_strtolower($email);
    }

    /** 登録の画面に渡す値（ゲストにだけ）。名前は Discord のサーバーでの名前 */
    public static function props(): ?array
    {
        $p = self::pending();

        return $p === null ? null : ['email' => $p['email'], 'name' => (string) ($p['name'] ?? '')];
    }
}
