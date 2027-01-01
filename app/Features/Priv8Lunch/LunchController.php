<?php

namespace App\Features\Priv8Lunch;

use App\Features\Block\BlockLookup;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8MemberNames\MemberNames;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** ランチランダマイザー（/lunch）: 参加のボタン → 顔が集まる → 締め切ると、組と出発の時刻 */
class LunchController extends Controller
{
    public function index(Request $request, Lunch $lunch): InertiaResponse
    {
        $me = $this->member($request);
        $lunch->tick();
        $settings = $lunch->settings();
        if ($settings === null) {
            // まだ始めていない（やめた）ときは、始められる人にだけ、始める画面を出す
            abort_unless(Lunch::enabled() && SiteAdmin::is($me), 404);

            return Inertia::render('priv8/lunch/start', ['times' => $lunch->times()]);
        }
        $latest = LunchAccess::visible($me)->orderByDesc('day')->first();

        return $this->page($me, $latest?->day === now(config('app.timezone'))->toDateString() ? $latest : null, $settings);
    }

    public function show(Request $request, Lunch $lunch, int $day): InertiaResponse
    {
        $me = $this->member($request);
        $lunch->tick();

        return $this->page($me, LunchAccess::visible($me)->findOrFail($day), $lunch->settings() ?? abort(404));
    }

    public function answer(Request $request, Lunch $lunch, int $day): RedirectResponse
    {
        $me = $this->member($request);
        $joining = $request->boolean('joining');
        try {
            $lunch->answer($me, LunchAccess::visible($me)->findOrFail($day), $joining);
        } catch (ManagerRefused $e) {
            throw ValidationException::withMessages(['joining' => $e->getMessage()]);
        }

        return redirect()->route('priv8.lunch.show', $day);
    }

    /** 始める・時刻を変える。サイトの管理者だけ */
    public function save(Request $request, Lunch $lunch): RedirectResponse
    {
        $me = $this->member($request);
        abort_unless(Lunch::enabled() && SiteAdmin::is($me), 404);
        try {
            $message = $lunch->start(new OperationContext($me, 'web', 'lunch'), $request->only(['call', 'close', 'first']));
        } catch (ManagerRefused $e) {
            throw ValidationException::withMessages(['times' => $e->getMessage()]);
        }

        return redirect()->route('priv8.lunch.index')->with('status', $message);
    }

    public function stop(Request $request, Lunch $lunch): RedirectResponse
    {
        abort_unless(Lunch::enabled() && SiteAdmin::is($this->member($request)), 404);

        return redirect()->route('priv8.lunch.index')->with('status', $lunch->stop());
    }

    /** @param array{call: string, close: string, first: string} $settings */
    private function page(Member $me, ?LunchDay $day, array $settings): InertiaResponse
    {
        $event = $day?->eventFor($me);
        $hidden = array_flip(array_map(intval(...), BlockLookup::idsBlockedBetween($me)));
        // ブロックの間柄の人は、名前も写真も出さず、席が埋まっていることだけを見せる
        $faces = fn (iterable $people): array => collect($people)->map(fn (?Member $m): ?array => $m === null || isset($hidden[(int) $m->getKey()]) ? null : MemberNames::ref($m))->values()->all();
        $seats = $day?->seats()->with('member.avatar.file')->orderBy('party')->orderBy('id')->get();
        $mine = $seats?->firstWhere('member_id', $me->getKey());
        $met = $mine === null || $day === null ? [] : LunchSeat::query()->from('site_lunch_seats as mine')->join('site_lunch_seats as theirs', fn ($j) => $j->on('mine.day_id', 'theirs.day_id')->on('mine.party', 'theirs.party'))
            ->where('mine.member_id', $me->getKey())->where('mine.day_id', '<', $day->id)->distinct()->pluck('theirs.member_id')->map(intval(...))->all();

        return Inertia::render('priv8/lunch/show', [
            'day' => $day === null ? null : [
                'id' => (int) $day->id,
                'date' => $day->day,
                'open' => $day->isOpen(),
                'drawn' => $day->drawn_at !== null,
                'closesAt' => $day->closes_at->toIso8601String(),
                'joined' => $event?->isParticipant($me) ?? false,
                'canJoin' => LunchAccess::canJoin($me, $day),
                'people' => $faces($event?->participants()->with('avatar.file')->orderBy('group_event_members.id')->get() ?? []),
                'parties' => ($seats ?? collect())->groupBy('party')->map(fn ($party, $n): array => [
                    'letter' => LunchSeat::letter((int) $n),
                    'leavesAt' => $party->first()->leaves_at->toIso8601String(),
                    'mine' => $mine !== null && (int) $mine->party === (int) $n,
                    'people' => $faces($party->pluck('member')),
                ])->values()->all(),
                // いっしょに食べるのが初めての人（同じ組の人だけ。自分のことなので、本人にだけ見せる）
                'fresh' => $mine === null ? [] : $seats->where('party', $mine->party)->pluck('member_id')->map(intval(...))->reject(fn (int $id): bool => $id === (int) $me->getKey() || in_array($id, $met, true) || isset($hidden[$id]))->values()->all(),
            ],
            'call' => $settings['call'],
            'close' => $settings['close'],
            'remembers' => Lunch::REMEMBERS,
            'tries' => LunchDraw::TRIES,
            // 時刻を変える・やめる欄。サイトの管理者だけ
            'times' => SiteAdmin::is($me) ? array_intersect_key($settings, ['call' => 1, 'close' => 1, 'first' => 1]) : null,
        ]);
    }

    private function member(Request $request): Member
    {
        $member = $request->user();
        abort_unless($member instanceof Member, 404);

        return $member;
    }
}
