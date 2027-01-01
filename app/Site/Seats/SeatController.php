<?php

namespace App\Site\Seats;

use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8GroupAdmins\Fixed;
use App\Features\Priv8Kit\KitAudience;
use App\Features\Priv8MemberNames\MemberNames;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/** 座席表（/seats）: 教室の席に、来た人の顔が並んでいく */
class SeatController extends Controller
{
    /** 1 つだけならその教室へ。無ければ、作れる人に、作る欄を出す */
    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        $me = $this->member($request);
        $rooms = SeatAccess::visible($me)->orderBy('id')->get();

        return $rooms->count() === 1 ? redirect('/seats/'.$rooms[0]->id) : Inertia::render('site/seats/index', [
            'rooms' => $rooms->map(fn (SeatRoom $room): array => ['id' => (int) $room->id, 'title' => $room->title])->values()->all(),
            'groups' => array_values(array_filter(KitAudience::groupsOf($me), fn (array $g): bool => ($group = Group::query()->find($g['id'])) !== null && ! Fixed::is($group) && SeatAccess::canOpen($me, $group))),
        ]);
    }

    public function store(Request $request, Seats $seats): RedirectResponse
    {
        $me = $this->member($request);
        $group = Group::query()->find($request->integer('group'));
        abort_unless($group !== null && SeatAccess::canOpen($me, $group), 403);

        return redirect('/seats/'.$seats->open(new OperationContext($me, 'web', 'seats'), (string) $group->name)->id);
    }

    public function show(Request $request, SeatRoom $room): InertiaResponse
    {
        $me = $this->reader($request, $room);
        $owner = SeatAccess::isOwner($me, $room);
        $blocked = Seats::blocked($me);
        $inGroup = Seats::inGroup($room);
        $seats = $room->seats()->with(['member.avatar.file', 'hints.member.avatar.file'])->orderBy('id')->get();

        return Inertia::render('site/seats/show', [
            'room' => ['id' => (int) $room->id, 'title' => $room->title, 'group' => (string) $room->group?->name],
            'seats' => $seats->map(function (Seat $seat) use ($me, $owner, $inGroup, $blocked): array {
                $shown = Seats::shows($seat, $inGroup, $blocked);
                $hints = $shown ? collect() : $seat->hints->filter(fn (SeatHint $h): bool => isset($inGroup[(int) $h->member_id]) && ! isset($blocked[(int) $h->member_id]));

                return [
                    'id' => (int) $seat->id,
                    'name' => $seat->name,
                    'person' => $shown && $seat->member !== null ? MemberNames::ref($seat->member) : null,
                    'mine' => (int) $seat->member_id === (int) $me->getKey(),
                    'iKnow' => $hints->contains('member_id', $me->getKey()),
                    'clue' => $hints->isNotEmpty(),
                    // だれが言ったかは、幹事だけに
                    'knownBy' => $owner ? $hints->map(fn (SeatHint $h): ?array => $h->member === null ? null : MemberNames::ref($h->member))->filter()->values()->all() : [],
                ];
            })->values()->all(),
            'isOwner' => $owner,
            'canSit' => SeatAccess::canSit($me, $room),
            'open' => $request->integer('seat') ?: null,
        ]);
    }

    public function names(Request $request, SeatRoom $room, Seats $seats): RedirectResponse
    {
        $this->keeper($request, $room);
        $data = $request->validate(['names' => ['required', 'string', 'max:20000']], [], ['names' => '名前']);
        if ($seats->addNames($room, $data['names']) === 0) {
            throw ValidationException::withMessages(['names' => '新しい名前がありませんでした。1 行に 1 人ずつ書いてください（'.Seats::MAX.' 人まで）。']);
        }

        return redirect('/seats/'.$room->id);
    }

    public function rename(Request $request, Seat $seat): RedirectResponse
    {
        $this->keeper($request, $this->roomOf($seat));
        $seat->update($request->validate(['name' => ['required', 'string', 'max:50']], [], ['name' => '名前']));

        return redirect('/seats/'.$seat->room_id);
    }

    public function destroy(Request $request, Seat $seat): RedirectResponse
    {
        $this->keeper($request, $this->roomOf($seat));
        $seat->delete();

        return redirect('/seats/'.$seat->room_id);
    }

    public function sit(Request $request, Seat $seat, Seats $seats): RedirectResponse
    {
        $me = $this->reader($request, $room = $this->roomOf($seat));
        abort_unless(SeatAccess::canSit($me, $room), 403);
        if (! $seats->sit($me, $seat)) {
            throw ValidationException::withMessages(['seat' => 'この席には座れませんでした。自分の席のはずなら、幹事に知らせてください。']);
        }

        return redirect('/seats/'.$room->id);
    }

    /** 席を立つ。本人か、席を間違えた人がいるときの幹事 */
    public function leave(Request $request, Seat $seat): RedirectResponse
    {
        $me = $this->reader($request, $room = $this->roomOf($seat));
        abort_unless((int) $seat->member_id === (int) $me->getKey() || SeatAccess::isOwner($me, $room), 403);
        $seat->update(['member_id' => null]);

        return redirect('/seats/'.$room->id);
    }

    /** 「知ってるよ」（もう一度押すと取り消す） */
    public function know(Request $request, Seat $seat): RedirectResponse
    {
        $me = $this->reader($request, $room = $this->roomOf($seat));
        abort_unless(SeatAccess::canSit($me, $room), 403);
        if ($seat->hints()->where('member_id', $me->getKey())->delete() === 0
            && $seat->hints()->createOrFirst(['member_id' => $me->getKey()])->wasRecentlyCreated && $seat->member_id === null) {
            $room->owner?->notify(new SeatNotice($me, $seat, $room));
        }

        return redirect('/seats/'.$room->id);
    }

    private function roomOf(Seat $seat): SeatRoom
    {
        return $seat->room ?? abort(404);
    }

    private function member(Request $request): Member
    {
        $member = $request->user();
        abort_unless($member instanceof Member, 403);

        return $member;
    }

    /** 見られない教室は、あることも分からないように 404 */
    private function reader(Request $request, SeatRoom $room): Member
    {
        $member = $this->member($request);
        abort_unless(SeatAccess::canView($member, $room), Response::HTTP_NOT_FOUND);

        return $member;
    }

    private function keeper(Request $request, SeatRoom $room): Member
    {
        $member = $this->reader($request, $room);
        abort_unless(SeatAccess::isOwner($member, $room), Response::HTTP_FORBIDDEN);

        return $member;
    }
}
