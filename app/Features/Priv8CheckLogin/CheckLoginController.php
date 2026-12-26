<?php

namespace App\Features\Priv8CheckLogin;

use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** priv8: 確認用のログインの1回限りのリンク（/priv8/check-login/{token}）。 */
class CheckLoginController
{
    public function __invoke(Request $request, CheckLogin $checkLogin, string $token): RedirectResponse
    {
        abort_unless(CheckLogin::enabled(), 404);

        $member = $checkLogin->redeem($token);
        if ($member === null) {
            SecurityLog::event('priv8.check_login.refused');
            abort(404);
        }

        Auth::guard('member')->login($member);
        $request->session()->regenerate();
        $request->session()->put(CheckLoginSession::STARTED, now()->getTimestamp());
        SecurityLog::event('priv8.check_login.used', ['member_id' => $member->getKey()]);

        return redirect()->to('/home');
    }
}
