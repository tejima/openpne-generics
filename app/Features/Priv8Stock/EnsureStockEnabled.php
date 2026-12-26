<?php

namespace App\Features\Priv8Stock;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** priv8: `config('priv8.stock')` が切られていれば、Stock のルートは 404。 */
class EnsureStockEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('priv8.stock'), 404);

        return $next($request);
    }
}
