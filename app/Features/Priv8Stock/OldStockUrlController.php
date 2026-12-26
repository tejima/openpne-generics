<?php

namespace App\Features\Priv8Stock;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** priv8: Stock が Wiki という名前だったころの URL（/wiki/…・/wiki-file/…・/wiki-api/…）を、いまの URL へ送る。?以降もそのまま */
class OldStockUrlController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $url = (string) preg_replace('~^/+wiki(?=[-/?]|$)~', '/stock', $request->getRequestUri());

        // 読むだけでない要求（開いたままの画面からの保存など）は、中身ごと送り直してもらう
        return redirect($url, $request->isMethodSafe() ? 301 : 308);
    }
}
