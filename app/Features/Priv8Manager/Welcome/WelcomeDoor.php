<?php

namespace App\Features\Priv8Manager\Welcome;

use App\Models\Member;
use Closure;
use Illuminate\Http\Request;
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
        $room = $request->isMethod('GET') && $request->routeIs('home') && $member instanceof Member ? $this->tour->firstVisit($member) : null;

        return $room === null ? $next($request) : redirect()->route('priv8.flow.show', $room);
    }
}
