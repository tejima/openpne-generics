<?php

namespace App\Features\Priv8Manager\Care;

use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** priv8: 管理人が見回りで気になった書き込み（/priv8/manager/rounds、ManagerCare）。見られるのはサイト管理者だけ。ほかの人には 404 */
final class RoundsController
{
    public function __invoke(Request $request, ManagerCare $care): Response
    {
        abort_unless(ManagerCare::enabled() && SiteAdmin::is($request->user()), 404);

        return Inertia::render('priv8/manager-rounds', ['found' => $care->found(), 'on' => $care->switches()['rounds']]);
    }
}
