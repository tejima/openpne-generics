<?php

namespace App\Features\Priv8PrivateChannel;

use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** priv8: プライベートチャンネルに自分の AI を誘う・外す */
class PrivateChannelController extends Controller
{
    public function ai(Request $request, int $ai): JsonResponse
    {
        /** @var Member $member */
        $member = $request->user();
        $invited = (bool) $request->validate(['invited' => ['required', 'boolean']])['invited'];
        PrivateChannels::setAi($member, $member->aiAccounts()->findOrFail($ai), $invited);
        $channel = PrivateChannels::of($member);

        return response()->json(['ais' => $channel === null ? [] : PrivateChannels::ais($member, $channel)]);
    }
}
