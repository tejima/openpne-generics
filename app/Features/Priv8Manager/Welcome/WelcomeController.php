<?php

namespace App\Features\Priv8Manager\Welcome;

use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** priv8: 管理人室の「最初の案内」のボタン（manager-welcome）。SNS の管理者が、いつでもはじめから受けられる */
class WelcomeController extends Controller
{
    public function __invoke(Request $request, WelcomeTour $tour): RedirectResponse
    {
        $member = $request->user();
        $room = $member instanceof Member ? $tour->begin($member) : null;
        abort_if($room === null, 404);

        return redirect()->route('priv8.flow.show', $room);
    }
}
