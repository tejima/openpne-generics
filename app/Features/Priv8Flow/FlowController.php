<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\Exceptions\GroupTalkActionException;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\Queries\TalkUnreadSnapshot;
use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Kit\KitMoments;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\OwnerRoom;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Features\Priv8Manager\Welcome\WelcomeTour;
use App\Features\Priv8MemberNames\MemberNames;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Features\Reactions\ReactionVocabulary;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\Feature;
use App\Support\Priv8Emoji;
use App\Support\Priv8Query;
use App\Support\SameOriginReferer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * priv8: フローを Discord に近い見た目で使う画面（/flow、/flow/{group}）。
 *
 * ここが渡すのは、自分のグループの並び（カテゴリーごと、FlowLayout）と、いま開いているグループのメンバーだけ。メッセージの
 * 読み書きは、画面から既存のトークの JSON（/groups/{id}/talk/messages・POST /groups/{id}/talk）を
 * そのまま使うので、見られる範囲・書ける人・通知はトークと同じになる。
 */
class FlowController extends Controller
{
    public const MEMBER_LIMIT = 200;

    public function index(Request $request): RedirectResponse|InertiaResponse
    {
        $member = $this->member($request);
        // 並びの一番上のチャンネルを開く
        $private = PrivateChannels::ensure($member);
        $managerRoom = app(ManagerRoom::class)->ensure($member);
        app(WelcomeTour::class)->greet($member);
        if ($managerRoom !== null && WelcomeTour::guiding($member)) {
            return redirect()->route('priv8.flow.show', $managerRoom); // 設置したばかりのオーナーは、案内の続きへ
        }
        $first = FlowLayout::arrange($this->listed($member, $private))[0]['groups'][0] ?? $private;

        return $first === null
            ? Inertia::render('priv8/flow', ['sections' => [], 'current' => null, 'members' => [], 'me' => MemberRefSerializer::ref($member)] + $this->editing($member))
            : redirect()->route('priv8.flow.show', $first);
    }

    public function show(Request $request, Group $group): InertiaResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member), 404);
        // 自分だけのチャンネル（flow-private-channel）。並びの一番上に、ほかのグループと分けて出す
        $private = PrivateChannels::ensure($member);
        $isPrivate = $private !== null && $private->is($group);
        // 管理人に頼む場所（manager-room）。プライベートチャンネルよりも上に、いつも同じ所に出す
        $managerRoom = app(ManagerRoom::class)->ensure($member);
        // オーナーと管理人だけの管理人室（manager-owner-room）。その 2 人にだけ、管理人室の下に出す
        $ownerRoom = app(OwnerRoom::class)->visit($member);
        // お知らせの通知・メールのリンク（?m=）から開いたら、そのお知らせを読んだことにする
        if (is_numeric($request->query('m'))) {
            FlowAnnouncements::markReadByMessage($member, (int) $request->query('m'));
        }

        $members = Member::query()
            ->whereIn('id', $group->members()->select('member_id'))
            ->with('avatar.file')
            // ログイン中の人を先頭に（左のペインのメンバーの丸、priv8-flow-left-pane）
            ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [(int) $member->getKey()])
            ->orderBy('name')
            ->limit(self::MEMBER_LIMIT)
            ->get()
            ->map(fn (Member $m) => MemberNames::ref($m))
            ->all();

        return Inertia::render('priv8/flow', [
            'sections' => self::sections(FlowLayout::arrange($this->listed($member, $private))),
            'privateChannel' => $private === null ? null : ['id' => (int) $private->getKey(), 'name' => $private->name, 'emoji' => PrivateChannels::ICON, 'imageUrl' => null],
            'managerRoom' => $managerRoom === null ? null : ['id' => (int) $managerRoom->getKey(), 'name' => $managerRoom->name, 'emoji' => GroupIcon::of((int) $managerRoom->getKey()), 'imageUrl' => null,
                'picture' => GroupIcon::usesPicture((int) $managerRoom->getKey()) ? $managerRoom->image?->thumbnailUrl(120, 120, square: true) : null],
            'ownerRoom' => $ownerRoom === null ? null : ['id' => (int) $ownerRoom->getKey(), 'name' => $ownerRoom->name, 'emoji' => GroupIcon::of((int) $ownerRoom->getKey()), 'imageUrl' => null],
            // 最初の案内（manager-welcome）を、はじめから受けるボタン
            'canWelcome' => $managerRoom !== null && $managerRoom->is($group) && WelcomeTour::enabled() && SiteAdmin::is($member),
            // 画像の差し替えを頼めない形（manager-local）では、画像の例を出さない
            'managerPlain' => LocalReader::enabled(),
            'current' => [
                'id' => $group->id,
                'name' => $group->name,
                'emoji' => GroupIcon::of((int) $group->id),
                'picture' => GroupIcon::usesPicture((int) $group->id) ? $group->image?->thumbnailUrl(120, 120, square: true) : null,
                'description' => mb_substr((string) ($group->description ?? ''), 0, 120),
                'canPost' => GroupTalkAccess::canPost($group, $member),
                // 自分だけのチャンネルなら、誘える自分の AI
                'private' => $isPrivate ? ['ais' => PrivateChannels::ais($member, $group)] : null,
            ],
            'members' => $members,
            'me' => MemberNames::ref($member),
            'reactionVocabulary' => ReactionVocabulary::all(),
            // 時間の枠（flow-time-slots-proto、設定でオンのときだけ）。プライベートチャンネルには出さない
            'timeSlots' => FlowSlots::enabled() && ! $isPrivate,
            // 物の節目（kit-moments、設定でオンのときだけ）
            'kitMoments' => KitMoments::enabled() && ! $isPrivate,
            // お知らせ（flow-announcements-proto、設定でオンのときだけ）
            'announcements' => FlowAnnouncements::enabled() && ! $isPrivate,
            // 開いたときの既読の位置。「新着」の線はこれで引き、開いている間は動かさない（上流のトークと同じ）
            'unreadSnapshot' => GroupMessageSerializer::unreadSnapshot(app(TalkUnreadSnapshot::class)($group, $member)),
            // 検索の結果から開いたときの、そのメッセージ（?m={id}）
            'focus' => $this->focus($group, $request->query('m')),
            // 自分がミュートしているチャンネル（上流のトークのミュート＝メンションだけ通知する）。変えたらこれだけ読み直す
            // priv8: 「何も通知しない」にしたチャンネル（FlowSilence）
            'silencedChannels' => fn () => FlowSilence::groupIds($member),
            'mutedChannels' => fn () => FlowSilence::mutedIds($member),
            // 画面は開いている間、この分だけを読み直す（router.reload({ only: ['channelUnread'] })）
            'channelUnread' => fn () => $this->unread($member),
        ] + $this->editing($member));
    }

    /**
     * 管理者がチャンネルを並べ替えたものを保存する（全員共通）。
     */
    /** 検索（FlowSearch）。?group= を付けると、そのチャンネルだけ。?before= は続き（前の答えの next） */
    public function search(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $groups = $this->groupsOf($member);
        $only = $request->integer('group');
        if ($only > 0) {
            $groups = $groups->filter(fn (Group $g) => (int) $g->id === $only)->values();
        }
        $parsed = FlowSearch::parse(mb_substr(Priv8Query::text($request, 'q'), 0, 200));

        $result = FlowSearch::run(
            $parsed,
            $groups->map(fn (Group $g) => (int) $g->id)->all(),
            $groups->mapWithKeys(fn (Group $g) => [(int) $g->id => $g->name])->all(),
            GroupTalkCursor::tryParse($request->query('before')),
        );
        // priv8: 結果のチャンネル名の前の印（グループのアイコンの絵文字）
        $icons = GroupIcon::many($groups->map(fn (Group $g) => (int) $g->id)->all());
        $result['results'] = array_map(fn (array $hit) => $hit + ['groupEmoji' => $icons[(int) $hit['groupId']] ?? null], $result['results'] ?? []);

        return response()->json($result);
    }

    /** @return array{id: int, cursor: string}|null */
    private function focus(Group $group, mixed $id): ?array
    {
        if (! is_numeric($id)) {
            return null;
        }
        $message = GroupMessage::query()->where('group_id', $group->id)->find((int) $id);

        return $message === null ? null : ['id' => (int) $message->getKey(), 'cursor' => (string) GroupTalkCursor::of($message)];
    }

    /** チャンネルの通知の設定（すべて・@メンションだけ・何も通知しない）。FlowSilence */
    public function notify(Request $request, Group $group): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member), 404);
        $level = $request->validate(['level' => ['required', 'string', 'in:'.implode(',', FlowSilence::LEVELS)]])['level'];

        try {
            FlowSilence::set($member, $group, $level);
        } catch (GroupTalkActionException) {
            abort(404);
        }

        return response()->json(['level' => $level]);
    }

    public function layout(Request $request): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless($member->isAdministrator(), 403);
        $names = DB::table('priv8_flow_categories')->pluck('name', 'id')->all();
        $data = $request->validate([
            'uncategorized' => ['present', 'array', 'max:10000'],
            'uncategorized.*' => ['integer'],
            'categories' => ['present', 'array', 'max:'.FlowLayout::MAX_CATEGORIES],
            'categories.*.id' => ['nullable', 'integer'],
            // 大文字・小文字・記号・空白は自由。使えないのは絵文字だけ（もう入っている名前は、変えなければ通す）
            'categories.*.name' => Rule::forEach(fn (mixed $value, string $attribute): array => [
                'required', 'string', 'max:'.FlowLayout::MAX_NAME,
                Priv8Emoji::rule($names[(int) $request->input(preg_replace('/\.name$/', '.id', $attribute))] ?? null),
            ]),
            'categories.*.groupIds' => ['present', 'array', 'max:10000'],
            'categories.*.groupIds.*' => ['integer'],
        ]);

        FlowLayout::save([
            'uncategorized' => array_map('intval', $data['uncategorized']),
            'categories' => array_map(fn (array $c) => [
                'id' => isset($c['id']) ? (int) $c['id'] : null,
                'name' => Str::trim($c['name']) === '' ? 'カテゴリー' : Str::trim($c['name']),
                'groupIds' => array_map('intval', $c['groupIds']),
            ], $data['categories']),
        ]);

        return redirect(SameOriginReferer::or($request, route('priv8.flow.index')));
    }

    /**
     * 管理者には、並べ替えの入口と、並べるときに使うサイトのすべてのグループ（並べ替えを開いたときだけ読む）。
     *
     * @return array<string, mixed>
     */
    private function editing(Member $member): array
    {
        if (! $member->isAdministrator()) {
            return ['canArrange' => false];
        }

        return [
            'canArrange' => true,
            'arrangeable' => Inertia::optional(fn () => self::sections(FlowLayout::arrange(
                Group::query()->with('image')->orderBy('id')->get()->reject(fn (Group $g) => $g->is(PrivateChannels::of($member)) || ManagerRoom::takes($g))->values(),
                keepEmpty: true,
            ))),
        ];
    }

    /**
     * @param  list<array{id: int|null, name: string, groups: list<Group>}>  $sections
     * @return list<array{id: int|null, name: string, groups: list<array{id: int, name: string, imageUrl: string|null}>}>
     */
    private static function sections(array $sections): array
    {
        $icons = GroupIcon::many(array_map(fn (Group $g) => (int) $g->id, array_merge(...array_column($sections, 'groups'))));

        return array_map(fn (array $s) => [
            'id' => $s['id'],
            'name' => $s['name'],
            'groups' => array_map(fn (Group $g) => [
                'id' => $g->id,
                'name' => $g->name,
                // priv8: アイコンの絵文字（無ければ画面は「#」）
                'emoji' => $icons[(int) $g->id] ?? null,
                'imageUrl' => $g->image?->thumbnailUrl(120, 120, square: true),
                // 絵文字や「#」の代わりに出す画像（管理人に頼んで画像にしたグループだけ、manager-image）
                'picture' => GroupIcon::usesPicture((int) $g->id) ? $g->image?->thumbnailUrl(120, 120, square: true) : null,
            ], $s['groups']),
        ], $sections);
    }

    /**
     * チャンネルごとの未読。数は既存のトークの既読（group_members の talk_read_at・talk_read_message_id）
     * を数える JoinedTalkRooms と同じなので、トークの画面やナビの未読と食い違わない。
     * 未読もメンションもないチャンネルは載せない。
     *
     * @return list<array{id: int, unread: int, mentions: int, muted: bool}>
     */
    private function unread(Member $member): array
    {
        return UnreadChannels::of($member, withMentions: true)->all();
    }

    /**
     * @param  Group|null  $except  並びから外すグループ（プライベートチャンネル）
     * @return Collection<int, Group>
     */
    private function groupsOf(Member $member, ?Group $except = null)
    {
        return Group::query()
            ->whereIn('id', fn ($q) => $q->select('group_id')->from('group_members')->where('member_id', $member->getKey()))
            ->with('image')
            ->orderBy('id')
            ->get()
            ->filter(fn (Group $g) => ! $g->is($except) && GroupTalkAccess::canView($g, $member))
            ->values();
    }

    /** 一覧に並べるグループ（いちばん上に別に出すものを除く） */
    private function listed(Member $member, ?Group $private): Collection
    {
        return $this->groupsOf($member, $private)->reject(fn (Group $g): bool => ManagerRoom::takes($g))->values();
    }

    private function member(Request $request): Member
    {
        // トークの機能が切られていれば、この画面もない
        abort_unless(Feature::GroupTalk->enabled(), 404);
        $member = $request->user();
        abort_unless($member instanceof Member, 403);

        return $member;
    }
}
