<?php

namespace App\Features\Priv8SiteEvents;

use App\Features\GroupEvent\Actions\CreateEvent;
use App\Features\GroupEvent\GroupEventController;
use App\Features\GroupEvent\Queries\ListGroupEvents;
use App\Http\Requests\GroupEvent\StoreEventRequest;
use App\Models\Group;
use App\Support\SentOnce;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Response as InertiaResponse;

/**
 * priv8: イベントはイベント用のグループ（SiteEvents）でだけ作れる。ほかのグループでは作る画面も保存も 404、
 * 一覧には「作る」を出さない。Priv8ServiceProvider で上流の GroupEventController と差し替える。
 */
class Priv8GroupEventController extends GroupEventController
{
    public function index(Request $request, Group $group, ListGroupEvents $query): View|InertiaResponse
    {
        $response = parent::index($request, $group, $query);
        if (! SiteEvents::allows($group)) {
            $response->with('canPost', false);
        }

        return $response;
    }

    public function new(Request $request, Group $group): View|InertiaResponse
    {
        abort_unless(SiteEvents::allows($group), 404);

        return parent::new($request, $group);
    }

    public function store(StoreEventRequest $request, Group $group, CreateEvent $action, SentOnce $once): RedirectResponse
    {
        abort_unless(SiteEvents::allows($group), 404);

        return parent::store($request, $group, $action, $once);
    }
}
