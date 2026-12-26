<?php

namespace App\Features\Priv8GroupFlags;

use App\Features\Group\Queries\ListMemberGroups;
use App\Features\Home\Serializers\PageSections;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Profile\ProfileController;
use App\Features\Profile\Queries\ShowProfile;
use App\Features\Profile\Queries\VisibleAge;
use App\Models\Group;
use App\Models\Member;
use App\Services\GadgetService;
use App\Support\Feature;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Response as InertiaResponse;

/**
 * priv8: プロフィールのグループ（GroupFlags、2026-12-19）。グループの一覧には on_profile のグループだけを出し、
 * as_badge のグループは絵文字のバッジ（priv8Badges）として名前のそばに出す。Priv8ServiceProvider で上流の
 * ProfileController と差し替える。
 */
class Priv8ProfileController extends ProfileController
{
    private const GROUPS = 6;

    public function show(Request $request, string $member, ShowProfile $query, GadgetService $gadgets, VisibleAge $visibleAge, ConsumeNotificationRows $feedRows): View|InertiaResponse|RedirectResponse
    {
        $response = parent::show($request, $member, $query, $gadgets, $visibleAge, $feedRows);
        if (! $response instanceof InertiaResponse || $request->user() === null || ! Feature::Group->enabled()) {
            return $response;
        }

        $joined = (new ListMemberGroups)->all(Member::query()->findOrFail($member));
        $flags = GroupFlags::many($joined->modelKeys());
        $listed = $joined->filter(fn (Group $g) => $flags[(int) $g->id]['on_profile'])->take(self::GROUPS)->values();
        $badgeGroups = $joined->filter(fn (Group $g) => $flags[(int) $g->id]['as_badge'])->values();
        $emoji = GroupIcon::many($badgeGroups->modelKeys());

        return $response
            ->with('groups', PageSections::groups($listed))
            ->with('priv8Badges', $badgeGroups
                ->filter(fn (Group $g) => isset($emoji[(int) $g->id]))
                ->map(fn (Group $g) => ['groupId' => (int) $g->id, 'name' => $g->name, 'emoji' => $emoji[(int) $g->id], 'href' => "/groups/{$g->id}"])
                ->values()->all());
    }
}
