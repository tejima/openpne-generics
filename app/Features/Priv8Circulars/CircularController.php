<?php

namespace App\Features\Priv8Circulars;

use App\Features\Priv8MemberNames\MemberNames;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** priv8: 回覧板（/circulars）。知らせを回し、読んだ人が「見ました」を押し、回した人に、まだの人が分かる。 */
class CircularController extends Controller
{
    private const LIMIT = 100;

    public function index(Request $request): InertiaResponse
    {
        $me = $this->member($request);
        $circulars = CircularAccess::visible($me)->with(['owner.avatar.file', 'group'])
            ->withCount([
                'recipients as seen_count' => fn ($q) => $q->whereNotNull('seen_at'),
                'recipients as waiting_count' => fn ($q) => $q->waiting(),
            ])
            ->orderByDesc('id')->limit(self::LIMIT)->get();
        [$all, $groups] = [CircularAccess::canSend($me, null), CircularAccess::groupsToSend($me)];
        $runs = array_column($groups, 'id');
        $mine = CircularRecipient::query()->where('member_id', $me->getKey())->whereIn('circular_id', $circulars->modelKeys())->get()->keyBy('circular_id');

        return Inertia::render('circulars/index', [
            'circulars' => $circulars->map(fn (Circular $c): array => $this->row($c) + [
                'mine' => self::mine($mine->get($c->id)),
                // 残りの人数は、回した側にだけ（CircularAccess::canManage と同じ人）
                'waiting' => (int) $c->owner_id === (int) $me->getKey() || ($c->group_id === null ? $all : in_array((int) $c->group_id, $runs, true))
                    ? (int) $c->getAttribute('waiting_count') : null,
            ])->values()->all(),
            'canSendAll' => $all,
            'groups' => $groups,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $me = $this->member($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:10000'],
            'groupId' => ['nullable', 'integer', Rule::in(array_column(CircularAccess::groupsToSend($me), 'id'))],
        ], [], ['title' => '題', 'body' => '本文', 'groupId' => '回す相手']);
        $group = isset($data['groupId']) ? Group::query()->findOrFail((int) $data['groupId']) : null;
        abort_unless(CircularAccess::canSend($me, $group), 403);

        return redirect(Circulars::send($me, $data['title'], $data['body'], $group)->url());
    }

    public function show(Request $request, Circular $circular): InertiaResponse
    {
        $me = $this->reader($request, $circular);
        $circular->load(['owner.avatar.file', 'group'])->loadCount(['recipients as seen_count' => fn ($q) => $q->whereNotNull('seen_at')]);
        $manages = CircularAccess::canManage($me, $circular);

        return Inertia::render('circulars/show', [
            'circular' => $this->row($circular) + [
                'body' => $circular->body,
                'mine' => self::mine($circular->recipients()->where('member_id', $me->getKey())->first()),
            ],
            // だれが見たか・まだかは、回した側にだけ見せる。ほかの人には人数だけ
            'people' => ! $manages ? null : [
                'waiting' => $this->people($circular->recipients()->waiting()->with('member.avatar.file')->orderBy('id')->get()),
                'seen' => $this->people($circular->recipients()->whereNotNull('seen_at')->with('member.avatar.file')->orderBy('seen_at')->orderBy('id')->get()),
                'canRemind' => Circulars::canRemind($circular),
                'remindedAt' => $circular->reminded_at?->toIso8601String(),
            ],
        ]);
    }

    /** 「見ました」 */
    public function seen(Request $request, Circular $circular): RedirectResponse
    {
        Circulars::seen($this->reader($request, $circular), $circular);

        return redirect($circular->url());
    }

    public function remind(Request $request, Circular $circular): RedirectResponse
    {
        $this->manager($request, $circular);
        Circulars::remind($circular);

        return redirect($circular->url());
    }

    public function destroy(Request $request, Circular $circular): RedirectResponse
    {
        $this->manager($request, $circular);
        $circular->delete();

        return redirect('/circulars');
    }

    /** @return array<string, mixed> */
    private function row(Circular $circular): array
    {
        return [
            'id' => (int) $circular->id,
            'title' => $circular->title,
            'owner' => $circular->owner === null ? null : MemberNames::ref($circular->owner),
            'group' => $circular->group === null ? null : ['id' => (int) $circular->group->id, 'name' => (string) $circular->group->name],
            'at' => $circular->created_at->toIso8601String(),
            'seen' => (int) $circular->getAttribute('seen_count'),
        ];
    }

    /** 自分は: 待たれている・見た・相手ではない（回した人、あとから入った人） */
    private static function mine(?CircularRecipient $recipient): ?string
    {
        return $recipient === null ? null : ($recipient->seen_at === null ? 'waiting' : 'seen');
    }

    /**
     * @param  iterable<CircularRecipient>  $recipients
     * @return list<array<string, mixed>>
     */
    private function people(iterable $recipients): array
    {
        $out = [];
        foreach ($recipients as $recipient) {
            if ($recipient->member !== null) {
                $out[] = MemberNames::ref($recipient->member) + ['seenAt' => $recipient->seen_at?->toIso8601String()];
            }
        }

        return $out;
    }

    private function member(Request $request): Member
    {
        $member = $request->user();
        abort_unless($member instanceof Member, 403);

        return $member;
    }

    /** 見られない回覧は、あることも分からないように 404 */
    private function reader(Request $request, Circular $circular): Member
    {
        $member = $this->member($request);
        abort_unless(CircularAccess::canView($member, $circular), 404);

        return $member;
    }

    private function manager(Request $request, Circular $circular): Member
    {
        $member = $this->reader($request, $circular);
        abort_unless(CircularAccess::canManage($member, $circular), 403);

        return $member;
    }
}
