<?php

namespace App\Features\Priv8Manager\Power;

use App\Features\Priv8CheckLogin\CheckLogin;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Member;
use Carbon\CarbonImmutable;

/**
 * priv8: 管理人が何でもできて何でも読める形（manager-power、2026-12-25）。設定 priv8.manager_power（既定オフ）。
 *
 * 頼んだ人の権限を見ないので、知らない人が入ってくると、だれでも他人の DM を読めてしまう。設定のほかに歯止めを 2 つ置く:
 * - 使えるサイトを、手元（LOCAL_HOSTS）と config/priv8_sites.php に名前を書いたサイトに限る
 * - priv8 は、SNS の管理者のほかに一度でもログインした人がいたら止まる。メンバーのいるサイト（2026-12-25）は、
 *   manager_power_members_until に決めた時刻のあとに新しい人が登録したら止まり、SNS の管理者に DM で知らせる（PowerStopped）
 */
final class ManagerPower
{
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1'];

    public static function on(): bool
    {
        return ManagerDesk::enabled() && (bool) config('priv8.manager_power')
            && in_array(parse_url((string) config('app.url'), PHP_URL_HOST), [...self::LOCAL_HOSTS, ...array_keys((array) config('priv8_sites'))], true)
            && (self::until() === null ? ! self::othersLoggedIn() : self::newcomers() === 0);
    }

    /** この時刻までに登録した人だけのサイトとして動かす（メンバーのいるサイト） */
    public static function until(): ?CarbonImmutable
    {
        $until = (int) config('priv8.manager_power_members_until');

        return $until > 0 ? CarbonImmutable::createFromTimestamp($until, config('app.timezone')) : null;
    }

    /** 決めた時刻のあとに登録した人の数（AI と確認用のメンバーは数えない） */
    public static function newcomers(): int
    {
        return Member::query()->whereNull('owner_member_id')->where('created_at', '>', self::until())->where('email', '!=', CheckLogin::EMAIL)->count();
    }

    private static function othersLoggedIn(): bool
    {
        return Member::query()->whereNull('owner_member_id')->whereNotNull('last_login_at')->get()
            ->contains(fn (Member $m): bool => ! SiteAdmin::is($m) && $m->email !== CheckLogin::EMAIL);
    }
}
