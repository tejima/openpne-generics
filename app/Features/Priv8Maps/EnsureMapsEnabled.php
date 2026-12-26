<?php

namespace App\Features\Priv8Maps;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** priv8: `config('priv8.maps')` が切られていれば、マップのルートは 404。 */
class EnsureMapsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('priv8.maps'), 404);

        return $next($request);
    }
}
