<?php

namespace App\Features\Priv8Blueprint;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/** 見取り図（/blueprint/番号）。描いてもらったオーナーだけが見て、紹介を読みながら、一つずつ作っていく */
class BlueprintController extends Controller
{
    public function show(Request $request, Blueprint $blueprint): InertiaResponse
    {
        $this->owner($request, $blueprint);

        return Inertia::render('blueprint/show', ['blueprint' => [
            'id' => $blueprint->id,
            'title' => $blueprint->title,
            'items' => $blueprint->items,
            'missing' => $blueprint->missing,
            // 見取り図に無くても、もうあるグループには書き込める
            'groups' => Group::query()->whereIn('name', array_values(array_unique(array_filter(array_column($blueprint->items, 'group')))))->pluck('name')->all(),
        ]]);
    }

    public function build(Request $request, Blueprint $blueprint, BlueprintBuilder $builder): Response
    {
        $owner = $this->owner($request, $blueprint);
        $data = $request->validate(['items' => ['present', 'array'], 'later' => ['array'], 'items.*' => $number = ['integer', 'between:0,'.(count($blueprint->items) - 1)], 'later.*' => $number], [], ['items' => '作るもの']);
        // 二度押しで、同じものが二つできないように
        Cache::lock('priv8-blueprint-'.$blueprint->id, 120)->block(30, fn () => $builder->build($blueprint->refresh(), $owner, array_map('intval', $data['items']), array_map('intval', $data['later'] ?? [])));

        // 名前と色が変わるので、画面を丸ごと開き直す
        return Inertia::location($blueprint->url());
    }

    /** ほかの人には、あることも分からないように 404 */
    private function owner(Request $request, Blueprint $blueprint): Member
    {
        $member = $request->user();
        abort_unless(Blueprint::enabled() && $member instanceof Member && $blueprint->opensTo($member), 404);

        return $member;
    }
}
