<?php

namespace App\Features\Priv8Look;

use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** priv8: 自分の画面に着せる見た目（manager-look）。開いたままの画面が、試着と「これにする」に合わせて着替えるときに読む */
class LookController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        abort_unless(Look::enabled(), 404);
        $member = $request->user();

        return response()->json(Look::for($member instanceof Member ? $member : null))->header('Cache-Control', 'no-store');
    }
}
