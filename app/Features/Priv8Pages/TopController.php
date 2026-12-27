<?php

namespace App\Features\Priv8Pages;

use App\Features\Home\Serializers\PageSections;
use App\Features\Priv8Circulars\CircularAccess;
use App\Features\Priv8Circulars\Circulars;
use App\Features\Priv8Flow\FlowLayout;
use App\Features\Priv8Flow\UnreadChannels;
use App\Features\Priv8GroupAdmins\Fixed;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Nav\TopLinks;
use App\Features\Priv8Site\SiteApps;
use App\Features\Priv8Tickets\TicketAccess;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\Feature;
use App\Support\MarkdownText;
use App\Support\SnsSettingKey;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * priv8: SNS のトップページ（/）。基本3ページと同じ「立体化」の作りで、SNS そのものを見せる
 * （2026-12-03）: キービジュアル → SNSリンク集（管理者が書く、TopLinks）→
 * メンバー（36人まで）→ グループ（すべて）→ アクション（Stock・フローへ）。
 * グループは /flow と同じカテゴリー（FlowLayout、管理者が /flow で並べる）ごとに分けて出す（2026-12-16）。
 *
 * ログインしていない人と、config priv8.basic_pages を切ったときは、上流のトップのまま（routes/priv8.php で振り分ける）。
 * 「きのうのできごと」は /home/latest（ナビの「新着」）で読める。
 */
class TopController extends Controller
{
    public const MEMBERS = 36;

    public function index(Request $request, SnsSettingService $settings): Response
    {
        /** @var Member $viewer */
        $viewer = $request->user();

        $groupsOn = Feature::Group->enabled();
        $members = Member::query()
            ->where('is_login_rejected', false)
            ->with('avatar.file')
            // よく来ている人から
            ->orderByRaw('case when last_login_at is null then 1 else 0 end')
            ->orderByDesc('last_login_at')
            ->orderByDesc('id')
            ->limit(self::MEMBERS)
            ->get();
        $friendIds = Feature::Friend->enabled() ? $viewer->friendships()->pluck('members.id')->map(fn ($id) => (int) $id)->all() : [];
        $mine = $groupsOn ? GroupMember::query()->where('member_id', $viewer->getKey())->pluck('group_id')->map(fn ($id) => (int) $id)->all() : [];
        $groups = $groupsOn ? Group::query()->with('image')->withCount('members')->orderByDesc('members_count')->orderBy('id')->get() : collect();
        $title = Str::trim((string) $settings->get(SnsSettingKey::SnsTitle));
        // priv8: トップには、選んだグループ（App\Features\Priv8GroupFlags の on_top）だけを出す。一覧に出さないもの（unlisted）は
        // 選んであっても出さない。並びは /flow と同じカテゴリーごと（2026-12-19: 自動ではなく作為的に出す）
        $sections = [];
        $groupCount = 0;
        if ($groupsOn) {
            $flags = GroupFlags::many($groups->modelKeys());
            // 見出しの「グループ N」は、トップに選んだ数ではなく、一覧に出しているグループの数（2026-12-20）
            $groupCount = $groups->filter(fn (Group $g) => ! $flags[(int) $g->id]['unlisted'])->count();
            $groups = $groups->filter(fn (Group $g) => $flags[(int) $g->id]['on_top'] && ! $flags[(int) $g->id]['unlisted'])->values();
            $sections = FlowLayout::arrange($groups);
        }

        return Inertia::render('priv8/top', [
            // 色か見た目を選んであれば、大きな絵を写真の代わりにその色で描く（look-reach）
            'drawnPicture' => (bool) config('priv8.look_reach') && (brand_color() !== null || (Look::enabled() && Look::for($viewer)['css'] !== '')),
            'site' => ['name' => sns_name(), 'title' => $title !== '' && $title !== sns_name() ? $title : null],
            'memberCount' => Member::query()->where('is_login_rejected', false)->count(),
            'groupCount' => $groupCount,
            'members' => PageSections::people($members),
            'friendIds' => $friendIds,
            'groups' => $groups->map(fn (Group $g) => [
                'id' => (int) $g->id,
                'name' => $g->name,
                'imageUrl' => $g->image?->thumbnailUrl(320, 320, square: true),
                'href' => "/g{$g->id}",
                'memberCount' => (int) $g->members_count,
            ])->values()->all(),
            // /flow と同じカテゴリーごとの並び（カテゴリーの外は先頭、名前は空）
            'groupSections' => array_map(fn (array $s) => [
                'name' => $s['name'],
                'ids' => array_map(fn (Group $g) => (int) $g->id, $s['groups']),
            ], $sections),
            'joinedGroupIds' => $mine,
            'groupUnread' => $groupsOn && Feature::GroupTalk->enabled() ? $this->unread($viewer) : (object) [],
            'links' => TopLinks::categories($viewer),
            'linksEditUrl' => $viewer->isAdministrator() ? route('priv8.links.edit', TopLinks::SYSTEM_KEY, false) : null,
            'notices' => $groupsOn ? $this->notices() : null,
            'siteNotice' => $this->siteNotice(),
            'flowOn' => Feature::GroupTalk->enabled() && SiteApps::on('flow'),
            'stockOn' => (bool) config('priv8.stock'),
            'formsOn' => (bool) config('priv8.forms'),
            // 回覧板。オンなら、まだ見ていない数（オフなら null）
            'circulars' => CircularAccess::enabled() ? Circulars::waitingFor($viewer) : null,
            'mapsOn' => (bool) config('priv8.maps'),
            'ticketsOn' => TicketAccess::showEntry($viewer),
            // ジェネリックアプリの物（kit-fusion-pages）。設定がオフなら null
            'things' => PageThings::forTop($viewer),
        ]);
    }

    /**
     * 管理画面の「お知らせ」（SnsSettingKey::HomeNotice）。上流のホームと同じ文を、トップのいちばん上に出す
     *
     * @return array{body: string, bodyHtml: string}|null
     */
    private function siteNotice(): ?array
    {
        $body = (string) app(SnsSettingService::class)->get(SnsSettingKey::HomeNotice);

        $html = Str::trim($body) === '' ? '' : MarkdownText::renderOperator($body)->toHtml();

        return Str::trim($html) === '' ? null : ['body' => $body, 'bodyHtml' => $html];
    }

    /**
     * priv8: SNS 全員のグループ（Everyone）のお知らせ。最近動いたトピックと、これからのイベント（2026-12-18）。
     * 全員が入るグループなので、だれにでも同じものを出す。
     *
     * @return array{groupId: int, name: string, topics: list<array<string, mixed>>, events: list<array<string, mixed>>}|null
     */
    private function notices(): ?array
    {
        $group = Fixed::everyone();
        if ($group === null) {
            return null;
        }

        return [
            'groupId' => (int) $group->id,
            'name' => $group->name,
            'topics' => $group->topics()->withCount('comments')->orderByDesc('bumped_at')->orderByDesc('id')->limit(5)->get()
                ->map(fn ($t) => [
                    'id' => (int) $t->id,
                    'name' => (string) $t->name,
                    'comments' => (int) $t->comments_count,
                    'at' => $t->bumped_at?->toIso8601String(),
                ])->values()->all(),
            'events' => Feature::GroupEvent->enabled()
                ? $group->events()->whereDate('open_date', '>=', today())->orderBy('open_date')->orderBy('id')->limit(3)->get()
                    ->map(fn ($e) => [
                        'id' => (int) $e->id,
                        'name' => (string) $e->name,
                        'date' => $e->open_date instanceof \DateTimeInterface ? $e->open_date->format('Y-m-d') : (string) $e->open_date,
                    ])->values()->all()
                : [],
        ];
    }

    private function unread(Member $viewer): array|object
    {
        return UnreadChannels::counts($viewer);
    }
}
