<?php

namespace App\Features\Priv8Kit;

use App\Features\Profile\ProfileAccess;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use App\Support\Priv8Query;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * priv8 SNS ツールキット: ジェネリックアプリの物を SNS に出す口（2026-12-25、kit-fusion。設定 PRIV8_KIT_FUSION、オフなら 404）。
 *
 * - GET /kit/cards?href[]=/forms/3 : リンクのカード。見られない物・無い物は null
 * - GET /kit/things?group=3 ・ ?member=5 : グループの物・そのメンバーが作った物
 * - GET /kit/refs?href=/forms/3 : その物に触れている SNS の書き込みのうち、見る人が読めるもの
 */
class KitThingsController extends Controller
{
    /** 1回で尋ねられるリンクの数 */
    public const MAX_HREFS = 50;

    public function cards(Request $request): JsonResponse
    {
        $viewer = $this->reader($request);
        $request->validate(['href' => ['required', 'array', 'max:'.self::MAX_HREFS], 'href.*' => ['required', 'string', 'max:2000']]);
        $hrefs = array_values(array_unique($request->query('href')));

        return response()->json(['cards' => (object) array_map(
            fn (?KitCard $card): ?array => $card?->toArray(),
            KitSources::cards($viewer, $hrefs),
        )]);
    }

    public function things(Request $request): JsonResponse
    {
        $viewer = $this->reader($request);
        $request->validate([
            'group' => ['required_without:member', 'prohibits:member', 'integer'],
            'member' => ['required_without:group', 'integer'],
        ]);
        if ($request->filled('group')) {
            $group = Feature::Group->enabled() ? Group::query()->find($request->integer('group')) : null;
            abort_if($group === null, 404);
            $cards = KitSources::ofGroup($viewer, $group);
        } else {
            $member = Member::query()->find($request->integer('member'));
            abort_if($member === null || ! ProfileAccess::canView($viewer, $member), 404);
            $cards = KitSources::byMember($viewer, $member);
        }

        return response()->json(['things' => array_map(fn (KitCard $c): array => $c->toArray(), $cards)]);
    }

    public function refs(Request $request): JsonResponse
    {
        $viewer = $this->reader($request);
        $request->validate(['href' => ['required', 'string', 'max:2000']]);
        $sources = KitSources::enabled();
        $target = KitSources::targetOf(Priv8Query::text($request, 'href'), $sources);
        // 物そのものが見られない人には、触れている書き込みがあることも言わない
        abort_if($target === null || $sources[$target[0]]->cards($viewer, [$target[1]]) === [], 404);

        return response()->json(['refs' => KitRefs::to($viewer, $target[0], $target[1])]);
    }

    private function reader(Request $request): Member
    {
        abort_unless((bool) config('priv8.kit_fusion'), 404);
        /** @var Member $viewer */
        $viewer = $request->user();

        return $viewer;
    }
}
