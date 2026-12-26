<?php

namespace App\Site\Lend;

use App\Features\Priv8Kit\KitAudience;
use App\Features\Priv8MemberNames\MemberNames;
use App\Files\FileResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/** かしかり（/lend）: 使っていない物を写真で並べ、借りたい人が手を挙げ、持ち主がだれに貸すかを決める。 */
class LendController extends Controller
{
    private const LIMIT = 120;

    /** 一覧。?who=friends・mine、?group=3 で絞る */
    public function index(Request $request): InertiaResponse
    {
        $me = $this->member($request);
        $groups = KitAudience::groupsOf($me);
        $who = in_array($request->query('who'), ['friends', 'mine'], true) ? (string) $request->query('who') : null;
        $group = $who === null && in_array($request->integer('group'), array_column($groups, 'id'), true) ? $request->integer('group') : null;

        $items = LendAccess::visible($me)->with(['owner.avatar.file'])
            ->when($who === 'mine', fn ($q) => $q->where('owner_id', $me->getKey()))
            ->when($who === 'friends', fn ($q) => $q->whereIn('owner_id', KitAudience::friendIds($me)))
            ->when($group !== null, fn ($q) => $q->whereIn('owner_id', KitAudience::memberIds($group)))
            ->orderByRaw('case when lent_at is null then 0 else 1 end')->orderByDesc('id')->limit(self::LIMIT)->get();
        $photos = LendPhoto::urls($items->map(fn (LendItem $i): int => (int) $i->id)->all());

        return Inertia::render('site/lend/index', [
            'items' => $items->map(fn (LendItem $i): array => [
                'id' => (int) $i->id,
                'title' => $i->title,
                'photoUrl' => $photos[(int) $i->id] ?? null,
                'lent' => $i->isLent(),
                'owner' => $this->who($i->owner),
            ])->values()->all(),
            'groups' => $groups,
            'who' => $who,
            'group' => $group,
        ]);
    }

    public function store(Request $request, LendPhoto $photos): RedirectResponse
    {
        $me = $this->member($request);
        $data = $this->validated($request, $me);
        $item = LendItem::query()->create($data + ['owner_id' => $me->getKey()]);
        if ($request->file('photo') !== null) {
            $photos->store($item, $request->file('photo'));
        }

        return redirect("/lend/{$item->id}");
    }

    public function show(Request $request, LendItem $item): InertiaResponse
    {
        $me = $this->reader($request, $item);
        $owner = LendAccess::isOwner($me, $item);
        // 見せる相手から外れた人（フレンドをやめた、など）の「借りたい」は、もう無いものとして扱う
        $requests = $item->requests()->with('member.avatar.file')->orderBy('id')->get()
            ->filter(fn (LendRequest $r): bool => $r->member !== null && LendAccess::canView($r->member, $item));

        return Inertia::render('site/lend/show', [
            'item' => [
                'id' => (int) $item->id,
                'title' => $item->title,
                'description' => (string) $item->description,
                'photoUrl' => LendPhoto::urls([(int) $item->id])[(int) $item->id] ?? null,
                'audience' => $item->audience,
                'group' => $item->group === null ? null : ['id' => (int) $item->group->id, 'name' => (string) $item->group->name],
                'owner' => $this->who($item->owner),
                'lent' => $item->isLent(),
                // だれに貸しているかは、持ち主と借りた本人だけに見せる
                'borrower' => $owner || (int) $item->borrower_id === (int) $me->getKey() ? $this->who($item->borrower) : null,
            ],
            'isOwner' => $owner,
            'canAsk' => LendAccess::canAsk($me, $item),
            'asked' => $requests->contains('member_id', $me->getKey()),
            'requests' => $owner ? $requests->map(fn (LendRequest $r): ?array => $this->who($r->member))->filter()->values()->all() : [],
            'groups' => $owner ? KitAudience::groupsOf($me) : [],
        ]);
    }

    public function save(Request $request, LendItem $item, LendPhoto $photos): RedirectResponse
    {
        $me = $this->keeper($request, $item);
        $item->update($this->validated($request, $me));
        if ($request->file('photo') !== null) {
            $photos->store($item, $request->file('photo'));
        }

        return redirect("/lend/{$item->id}");
    }

    public function destroy(Request $request, LendItem $item): RedirectResponse
    {
        $this->keeper($request, $item);
        LendPhoto::purge($item);
        $item->delete();

        return redirect('/lend');
    }

    /** 借りたい（もう一度押すと取り消す） */
    public function ask(Request $request, LendItem $item): RedirectResponse
    {
        $me = $this->reader($request, $item);
        if ($item->requests()->where('member_id', $me->getKey())->delete() === 0) {
            abort_unless(LendAccess::canAsk($me, $item), 403);
            if ($item->requests()->createOrFirst(['member_id' => $me->getKey()])->wasRecentlyCreated) {
                LendNotice::asked($me, $item);
            }
        }

        return redirect("/lend/{$item->id}");
    }

    /** 手を挙げた人のだれかに貸す */
    public function lend(Request $request, LendItem $item): RedirectResponse
    {
        $me = $this->keeper($request, $item);
        $borrower = DB::transaction(function () use ($request, $item): Member {
            $item = LendItem::query()->lockForUpdate()->findOrFail($item->id); // 2 つの画面で同時に押しても、貸すのは 1 人
            $ask = $item->requests()->where('member_id', $request->integer('member'))->first();
            abort_if($ask?->member === null || $item->isLent() || ! LendAccess::canView($ask->member, $item), 409);
            $item->update(['borrower_id' => $ask->member_id, 'lent_at' => now()]);
            $ask->delete();

            return $ask->member;
        });
        LendNotice::lent($me, $item, $borrower);

        return redirect("/lend/{$item->id}");
    }

    public function returned(Request $request, LendItem $item): RedirectResponse
    {
        $this->keeper($request, $item);
        $item->update(['borrower_id' => null, 'lent_at' => null]);

        return redirect("/lend/{$item->id}");
    }

    public function photo(Request $request, LendItem $item, string $name, FileResponse $responses): Response
    {
        $this->reader($request, $item);
        $file = LendPhoto::find($item, $name);
        abort_unless($file !== null && FileResponse::isRaster($file), 404);

        // 見られる人が変わることがあるので、毎回確かめてもらう
        return $responses->send($request, $file, ['Cache-Control' => 'private, max-age=0, must-revalidate']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Member $me): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'audience' => ['required', Rule::in(KitAudience::ALL)],
            'groupId' => ['nullable', 'required_if:audience,group', Rule::in(array_column(KitAudience::groupsOf($me), 'id'))],
            'photo' => PostImageRules::single(),
        ], [], ['title' => '名前', 'description' => '説明', 'groupId' => 'グループ', 'photo' => '写真']);

        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'audience' => $data['audience'],
            'group_id' => $data['audience'] === KitAudience::GROUP ? (int) $data['groupId'] : null,
        ];
    }

    /** 名前（所属の絵文字つき）・写真は、いつも SNS から。写しを持たない @return array<string, mixed>|null */
    private function who(?Member $member): ?array
    {
        return $member === null ? null : MemberNames::ref($member);
    }

    private function member(Request $request): Member
    {
        $member = $request->user();
        abort_unless($member instanceof Member, 403);

        return $member;
    }

    /** 見られない物は、あることも分からないように 404 */
    private function reader(Request $request, LendItem $item): Member
    {
        $member = $this->member($request);
        abort_unless(LendAccess::canView($member, $item), 404);

        return $member;
    }

    private function keeper(Request $request, LendItem $item): Member
    {
        $member = $this->reader($request, $item);
        abort_unless(LendAccess::isOwner($member, $item), 403);

        return $member;
    }
}
