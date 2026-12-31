<?php

namespace App\Features\Priv8Manager\Welcome;

use App\Features\Priv8Manager\Reader\LocalReader;
use App\Models\Member;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * priv8: 設置したばかりのオーナーがホームに来たら、1 度だけ、管理人が待っている管理人室へ通す（manager-welcome）。
 * 2 度目からはホームがそのまま開く。案内の続きは、通知か Flow から戻れる。
 */
class WelcomeDoor
{
    public function __construct(private readonly WelcomeTour $tour) {}

    public function handle(Request $request, Closure $next): Response
    {
        $member = $request->user();
        if (LocalReader::enabled()) {
            return $this->topic($request, $next, $member instanceof Member ? $member : null);
        }
        $room = $request->isMethod('GET') && $request->routeIs('home') && $member instanceof Member ? $this->tour->firstVisit($member) : null;

        return $room === null ? $next($request) : redirect()->route('priv8.flow.show', $room);
    }

    /** この SNS を入れた AI が話す形（manager-local）: 管理人室のトピックへ通す。そのトピックの画面には、管理人の様子を渡す */
    private function topic(Request $request, Closure $next, ?Member $member): Response
    {
        if ($request->routeIs('group.topics.show')) {
            Inertia::share('priv8ManagerReaders', fn (): ?string => ManagerTopic::readers((int) $request->route('topic')));
            Inertia::share('priv8ManagerMood', fn (): ?string => ManagerTopic::mood((int) $request->route('topic')));
            Inertia::share('priv8ManagerChoices', fn (): ?array => ManagerTopic::choices($member, (int) $request->route('topic')));
            Inertia::share('priv8OwnerNames', fn (): ?array => ManagerTopic::names($member, (int) $request->route('topic')));
        }
        $topic = $request->isMethod('GET') && $request->routeIs('home') && $member !== null ? ManagerTopic::firstVisit($member) : null;

        return $topic === null ? $next($request) : redirect()->route('group.topics.show', $topic);
    }
}
