<?php

namespace App\Features\Priv8Kit;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Support\Feature;
use App\Support\Priv8Query;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * priv8 SNS ツールキット: GET /kit/places?href=/forms/3 : その物のことを書ける所（2026-12-25、kit-to-sns。設定 PRIV8_KIT_FUSION、
 * オフなら 404）。groupOnly は、その物を見られるのがそのグループのメンバーだけのとき、グループの名前
 */
class KitPlacesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless((bool) config('priv8.kit_fusion'), 404);
        $request->validate(['href' => ['required', 'string', 'max:2000']]);
        /** @var Member $viewer */
        $viewer = $request->user();
        $href = Priv8Query::text($request, 'href');
        $card = KitSources::cards($viewer, [$href])[$href];
        abort_if($card === null, 404);

        return response()->json([
            'channels' => KitPlaces::channels($viewer, $card),
            'diary' => Feature::Diary->enabled(),
            'groupOnly' => $card->group?->name,
        ]);
    }
}
