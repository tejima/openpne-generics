<?php

namespace App\Features\Priv8Kit;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Priv8MemberNames\MemberNames;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Member;
use App\Support\Priv8Query;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * priv8 SNS ツールキットの画面からの口（2026-12-19）。ジェネリックアプリの入力欄が、打ったときに引く。
 *
 * - GET /kit/members?q=&group= : @ の候補（KitMembers）。name は素の名前（本文に「@名前」で書く）、displayName は飾り付きの名前
 * - GET /kit/tags?q=&kinds=group,stock : # の候補（KitTags）
 */
class KitController extends Controller
{
    public function members(Request $request, KitMembers $query): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:100'], 'group' => ['nullable', 'integer']]);
        /** @var Member $viewer */
        $viewer = $request->user();
        $group = null;
        if ($request->filled('group')) {
            $group = Group::find($request->integer('group'));
            abort_if($group === null || ! GroupTalkAccess::canView($group, $viewer), 404);
        }

        return response()->json([
            'candidates' => $query($viewer, Priv8Query::text($request, 'q'), $group)
                ->map(fn (Member $m) => MemberRefSerializer::ref($m) + ['displayName' => (string) MemberNames::decorated($m)])
                ->values()->all(),
        ]);
    }

    public function tags(Request $request, KitTags $query): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:100'], 'kinds' => ['nullable', 'string', 'max:50']]);
        $kinds = $request->filled('kinds')
            ? array_values(array_intersect(explode(',', Priv8Query::text($request, 'kinds')), KitTags::KINDS))
            : KitTags::KINDS;

        return response()->json(['tags' => $query($request->user(), Priv8Query::text($request, 'q'), $kinds)]);
    }
}
