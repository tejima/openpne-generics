<?php

namespace App\Features\Priv8Kit;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** priv8: Flow のチャンネルに挟む節目（KitMoments）。読めるのはチャンネルを見られる人。設定がオフなら 404 */
final class KitMomentsController
{
    public function __invoke(Request $request, Group $group): JsonResponse
    {
        $member = $request->user();
        abort_unless($member instanceof Member && Feature::GroupTalk->enabled() && KitMoments::enabled() && GroupTalkAccess::canView($group, $member), 404);

        return response()->json(['moments' => KitMoments::of($group, $member, CarbonImmutable::now())]);
    }
}
