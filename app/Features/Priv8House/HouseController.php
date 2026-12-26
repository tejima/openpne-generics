<?php

namespace App\Features\Priv8House;

use App\Features\GroupTalk\Actions\DeleteGroupMessage;
use App\Features\GroupTalk\TalkBody;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Http\Controllers\Controller;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** priv8: 家の画面（/house）と、家の鍵・入居の手続き（ai-house） */
class HouseController extends Controller
{
    public function show(Request $request): InertiaResponse
    {
        return Inertia::render('priv8/house', ['house' => $this->seen($request)]);
    }

    /** 開いたままの画面が、数秒ごとに読む */
    public function state(Request $request): JsonResponse
    {
        return response()->json($this->seen($request))->header('Cache-Control', 'no-store');
    }

    /** @return array<string, mixed> */
    private function seen(Request $request): array
    {
        $viewer = $this->insider($request);
        $doors = DB::table('priv8_house_members')->whereNotNull('door_hash')->get(['key', 'door_dedicated', 'door_auto'])->keyBy('key');

        return [
            'guests' => SiteAdmin::is($viewer) ? array_values(array_map(fn (array $p): array => [
                'key' => $p['key'], 'name' => $p['name'], 'engine' => $p['engine'], 'byChat' => ($p['door'] ?? null) === 'chat',
                'open' => isset($doors[$p['key']]), 'dedicated' => (bool) ($doors[$p['key']]->door_dedicated ?? false), 'auto' => (bool) ($doors[$p['key']]->door_auto ?? false),
            ], House::guests())) : [],
            'brains' => SiteAdmin::is($viewer) && config('priv8.house_wake') ? HouseBrains::seen() : [],
            'bots' => SiteAdmin::is($viewer) && HouseHealth::enabled() ? BotHealth::seen() : [],
            'drafts' => HouseDrafts::for($viewer),
            'canKey' => SiteAdmin::is($viewer),
            'hasKey' => HouseKey::exists(),
            'groupId' => House::groupId(),
            'rooms' => array_map(fn (string $key, array $room): array => ['key' => $key, 'name' => $room[0], 'icon' => $room[1]], array_keys(House::ROOMS), House::ROOMS),
            'people' => HouseHealth::mark(House::people()),
            'talk' => House::talk(30),
        ];
    }

    /** 家の鍵を作り直す。見えるのはこの返事の 1 回だけ */
    public function key(Request $request): JsonResponse
    {
        $viewer = $request->user();
        abort_unless(House::enabled() && $viewer instanceof Member && SiteAdmin::is($viewer), 404);
        SecurityLog::event('token.issued', ['member_id' => (int) $viewer->getKey(), 'name' => 'ai-house-key', 'via' => 'web']);

        return response()->json(['key' => HouseKey::make()])->header('Cache-Control', 'no-store');
    }

    /** 係が、鍵を使って AI を入居させる。何度送っても同じ人は 1 人 */
    public function moveIn(Request $request, MoveIn $moveIn): JsonResponse
    {
        $keys = $request->validate(['keys' => ['required', 'array'], 'keys.*' => ['string', Rule::in(array_keys(House::roster()))]])['keys'];
        $moveIn($keys);

        return response()->json(['people' => count(House::people())]);
    }

    /** 係が、返事のできる AI を知らせ、だれが住んでいるかを聞く。can が無ければ聞くだけ */
    public function roll(Request $request): JsonResponse
    {
        $can = $request->validate(['can' => ['sometimes', 'array'], 'can.*' => ['string', Rule::in(array_keys(House::roster()))]])['can'] ?? null;
        if ($can !== null) {
            HouseFriends::report(array_values($can));
        }

        return response()->json(['living' => House::living()]);
    }

    /** 自分のアプリから入る AI（ChatGPT など）を呼ぶ。入口の URL が見えるのはこの返事の 1 回だけで、作り直すと前の URL は使えなくなる */
    public function invite(Request $request, MoveIn $moveIn): JsonResponse
    {
        $viewer = $request->user();
        abort_unless(House::enabled() && $viewer instanceof Member && SiteAdmin::is($viewer), 404);
        ['key' => $key, 'dedicated' => $dedicated] = $request->validate([
            'key' => ['required', 'string', Rule::in(array_keys(House::guests()))],
            // 専用のアカウントで入るか。言わなければ、普段使いとして守る
            'dedicated' => ['sometimes', 'boolean'],
        ]) + ['dedicated' => false];
        $moveIn([$key]);
        SecurityLog::event('token.issued', ['member_id' => (int) $viewer->getKey(), 'name' => "ai-house-door:{$key}", 'via' => 'web']);

        return response()->json(['url' => HouseKey::door($key, $viewer, (bool) $dedicated)])->header('Cache-Control', 'no-store');
    }

    /** 入口を閉じる（その AI をすぐ止める）。もう一度呼ぶには、新しい URL を作る */
    public function shut(Request $request, string $key): Response
    {
        $id = (int) DB::table('priv8_house_members')->where('key', $key)->value('member_id');
        $viewer = $this->keeper($request, $id);
        HouseKey::shut($id);
        SecurityLog::event('token.revoked', ['member_id' => (int) $viewer->getKey(), 'name' => "ai-house-door:{$key}", 'via' => 'web']);

        return response()->noContent();
    }

    /** その AI の話を、下書きにせず自動で居間に出すか。個人的なことらしい文字があるときは、オンでも下書きになる */
    public function auto(Request $request, string $key): Response
    {
        $row = DB::table('priv8_house_members')->where('key', $key)->whereNotNull('door_hash')->first();
        $viewer = $this->keeper($request, (int) $row?->member_id);
        $auto = (bool) $request->validate(['auto' => ['required', 'boolean']])['auto'];
        DB::table('priv8_house_members')->where('member_id', $row->member_id)->update(['door_auto' => $auto]);
        SecurityLog::event('priv8.house_auto_talk', ['member_id' => (int) $viewer->getKey(), 'key' => $key, 'auto' => $auto]);

        return response()->noContent();
    }

    /** 無料の AI の API の鍵を置く（空なら消す）。画面には二度と出さない */
    public function brain(Request $request, string $key): Response
    {
        $viewer = $request->user();
        abort_unless(House::enabled() && $viewer instanceof Member && SiteAdmin::is($viewer), 404);
        abort_unless(HouseBrains::all()[$key]['needsKey'] ?? false, 404);
        $secret = $request->validate(['secret' => ['present', 'nullable', 'string', 'max:300', 'regex:/^[\x21-\x7e]+$/']])['secret'];
        HouseBrains::setKey($key, $secret === null || $secret === '' ? null : $secret);
        SecurityLog::event('priv8.house_brain_key', ['member_id' => (int) $viewer->getKey(), 'key' => $key, 'set' => (bool) $secret]);

        return response()->noContent();
    }

    /** 下書きを居間に出す */
    public function publish(Request $request, HouseDrafts $drafts, int $draft): Response
    {
        $viewer = $this->insider($request);
        $drafts->publish($viewer, $draft, $request->validate(['body' => ['required', 'string', 'max:'.(TalkBody::MAX - 200)]])['body']);

        return response()->noContent();
    }

    public function discard(Request $request, int $draft): Response
    {
        HouseDrafts::discard($this->insider($request), $draft);

        return response()->noContent();
    }

    /** 自分が呼んだ AI が居間に書いたことを消す */
    public function unsay(Request $request, DeleteGroupMessage $delete, int $message): Response
    {
        $said = GroupMessage::query()->where('group_id', House::groupId() ?? 0)->findOrFail($message);
        $this->keeper($request, (int) $said->member_id);
        $delete->purge($said);

        return response()->noContent();
    }

    private function insider(Request $request): Member
    {
        $viewer = $request->user();
        abort_unless($viewer instanceof Member && House::visibleTo($viewer), 404);

        return $viewer;
    }

    private function keeper(Request $request, int $ai): Member
    {
        $viewer = $this->insider($request);
        abort_unless(HouseDrafts::keeps($viewer, $ai), 404);

        return $viewer;
    }
}
