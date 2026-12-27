<?php

namespace App\Features\Priv8InvitePoster;

use App\Http\Controllers\Controller;
use App\Models\InviteLink;
use App\Models\Member;
use App\Support\QrImage;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** priv8: 招待リンクの貼り紙（/invite/links/{id}/poster）。掲示板に貼ったり配ったりできるよう、QR コードを大きく印刷する。自分の、まだ使えるリンクだけ */
class InvitePosterController extends Controller
{
    public function __invoke(Request $request, int $inviteLink): InertiaResponse
    {
        $member = $request->user();
        abort_unless($member instanceof Member, 403);
        $link = InviteLink::query()->open()->whereKey($inviteLink)->where('member_id', $member->getKey())->firstOrFail();

        return Inertia::render('priv8/invite-poster', [
            'site' => sns_name(),
            'url' => $link->url(),
            'qr' => QrImage::dataUri($link->url()),
            'maxUses' => $link->max_uses,
            'withoutEmail' => $link->without_email,
            'expiresAt' => $link->expires_at->toIso8601String(),
        ]);
    }
}
