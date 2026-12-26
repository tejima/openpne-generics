<?php

namespace App\Features\Priv8CheckLogin;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * priv8: 確認用のメンバーのログインは、見るだけ（GET 以外は 403）で、MINUTES 分で切れる。
 * 設定を切れば、開いているログインもその場で切れる。リンク以外の道で入ったログインも同じ扱いにする。
 */
class CheckLoginSession
{
    public const STARTED = 'priv8.check_login.started';

    public const MINUTES = 30;

    public function handle(Request $request, Closure $next): Response
    {
        if (! CheckLogin::is($request->user('member'))) {
            return $next($request);
        }

        $started = $request->session()->get(self::STARTED);
        if (! CheckLogin::enabled() || ! is_int($started) || now()->getTimestamp() - $started > self::MINUTES * 60) {
            Auth::guard('member')->logout();
            $request->session()->invalidate();

            return redirect()->route('login');
        }

        abort_unless($request->isMethodSafe(), 403, '確認用のログインは見るだけです。');

        return $next($request);
    }
}
