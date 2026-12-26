<?php

namespace App\Features\Priv8Forms;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** priv8: `config('priv8.forms')` が切られていれば、アンケートのルートは 404。 */
class EnsureFormsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('priv8.forms'), 404);

        return $next($request);
    }
}
