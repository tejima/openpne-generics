<?php

namespace App\Features\Priv8Circulars;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** priv8: `config('priv8.circulars')` が切られていれば、回覧板のルートは 404。 */
class EnsureCircularsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(CircularAccess::enabled(), 404);

        return $next($request);
    }
}
