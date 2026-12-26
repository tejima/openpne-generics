<?php

namespace App\Features\Priv8Tickets;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** priv8: `config('priv8.tickets')` が切られていれば、チケットのルートは 404。 */
class EnsureTicketsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('priv8.tickets'), 404);

        return $next($request);
    }
}
