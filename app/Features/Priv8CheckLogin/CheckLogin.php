<?php

namespace App\Features\Priv8CheckLogin;

use App\Features\Auth\MemberCapacity;
use App\Features\Group\Actions\JoinDefaultGroups;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * priv8: 画面の確認用のログイン（設定 PRIV8_CHECK_LOGIN、既定オフ）。
 *
 * サーバーの外の AI が、反映したあとのログイン後の画面を見るためのもの。サーバーの中のコマンド（priv8:check-login）が
 * 確認専用のメンバーの1回限りのリンクを出し、それを開くとログインする。パスワードはどこにも置かない（本人も知らない）。
 * そのログインは見るだけで、短い時間で切れる（CheckLoginSession）。
 */
class CheckLogin
{
    /** 確認専用のメンバーの目印。.invalid には誰もメールを受け取れないので、パスワードの再設定では入れない */
    public const EMAIL = 'priv8-check@priv8.invalid';

    public const NAME = '画面の確認用';

    /** リンクの有効な時間（分） */
    public const LINK_MINUTES = 5;

    public function __construct(private readonly JoinDefaultGroups $joinDefaultGroups, private readonly MemberCapacity $capacity) {}

    public static function enabled(): bool
    {
        return (bool) config('priv8.check_login');
    }

    /** 1回限りのリンクを出す。メンバーがまだいなければ作る（全員が自動で入るグループにも入れる） */
    public function issue(): string
    {
        if (! self::enabled()) {
            throw new RuntimeException('確認用のログインはオフ（PRIV8_CHECK_LOGIN）');
        }

        $member = $this->member() ?? $this->create();
        if (! self::mayEnter($member)) {
            throw new RuntimeException('確認用のメンバーが管理者になっているか、ログインを止められている');
        }

        $token = Str::random(64);
        Cache::put(self::key($token), (int) $member->getKey(), now()->addMinutes(self::LINK_MINUTES));
        SecurityLog::event('priv8.check_login.issued', ['member_id' => $member->getKey()]);

        return route('priv8.check-login', ['token' => $token]);
    }

    /** リンクを使い切って、入るメンバーを返す。使えないリンクなら null */
    public function redeem(string $token): ?Member
    {
        $id = Cache::pull(self::key($token));
        $member = $id === null ? null : $this->member();

        return $member !== null && (int) $member->getKey() === (int) $id && self::mayEnter($member) ? $member : null;
    }

    public static function is(mixed $member): bool
    {
        return $member instanceof Member && $member->email === self::EMAIL;
    }

    private static function mayEnter(Member $member): bool
    {
        return ! $member->isAdministrator() && ! $member->isAiAccount() && ! $member->is_login_rejected;
    }

    private function member(): ?Member
    {
        return Member::query()->where('email', self::EMAIL)->first();
    }

    private function create(): Member
    {
        return $this->capacity->reserveMember(fn (): Member => DB::transaction(function (): Member {
            $member = Member::create(['name' => self::NAME, 'email' => self::EMAIL, 'password' => Str::random(64)]);
            ($this->joinDefaultGroups)($member);

            return $member;
        }));
    }

    private static function key(string $token): string
    {
        return 'priv8.check-login.'.hash('sha256', $token);
    }
}
