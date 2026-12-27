<?php

namespace App\Features\Priv8Manager\Welcome;

use App\Features\Member\MemberNameRules;
use App\Features\Priv8Manager\ManagerRefused;
use App\Models\Member;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * priv8: オーナーの呼び名（owner-name、2026-12-27）。設置したばかりのオーナーは、だれでも「オーナー」という名前になっている。
 * 管理人が最初のトピックで聞き、答えを、メンバーにも見える名前にする。
 */
final class OwnerName
{
    /** openpne-ai setup が付ける、はじめの名前 */
    public const FIRST = 'オーナー';

    /** 最初のトピックで、押すだけで選べる呼び名（2026-12-27）。ほかは自由に書く */
    public const CHOICES = [self::FIRST, 'コミュニティオーナー', 'ボス', 'リーダー'];

    /** まだ名乗っていないか */
    public static function unknown(Member $owner): bool
    {
        return (bool) config('priv8.manager_ask_name') && $owner->name === self::FIRST;
    }

    /** @throws ManagerRefused */
    public static function put(Member $owner, string $name): void
    {
        $check = Validator::make(['name' => $name = Str::squish($name)], ['name' => MemberNameRules::rules()], attributes: MemberNameRules::nicknameAttribute());
        if ($check->fails()) {
            throw new ManagerRefused((string) $check->errors()->first());
        }
        $owner->update(['name' => $name]);
    }
}
