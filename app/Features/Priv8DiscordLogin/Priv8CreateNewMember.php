<?php

namespace App\Features\Priv8DiscordLogin;

use App\Actions\Fortify\CreateNewMember;
use App\Models\Member;
use Illuminate\Support\Str;

/**
 * priv8: Discord から登録に来た人は、パスワードを決めずに登録できる。上流でパスワードが無いのは、
 * 外部アカウント（上流のログイン）をつないだ人と AI アカウントだけなので、本人も知らない長いパスワードを入れておく。ログインは Discord で行う。
 * 登録の画面ではメールアドレスを変えられない（CompleteRegistration がリンクのアドレスに固定する）ので、
 * セッションの Discord のアドレスと同じかを見れば、Discord から来た本人の登録だとわかる。
 */
class Priv8CreateNewMember extends CreateNewMember
{
    public function create(array $input, ?string $passwordHash = null, bool $withoutPassword = false): Member
    {
        if (! $withoutPassword && DiscordSignup::pendingFor($input['email'] ?? null) && blank($input['password'] ?? null)) {
            $input['password'] = $input['password_confirmation'] = Str::password(64);
        }

        return parent::create($input, $passwordHash, $withoutPassword);
    }
}
