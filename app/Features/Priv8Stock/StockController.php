<?php

namespace App\Features\Priv8Stock;

use App\Features\Priv8MemberNames\MemberNames;
use App\Features\Priv8Stock\Actions\MoveStockPage;
use App\Features\Priv8Stock\Actions\SaveStockPage;
use App\Features\Priv8Stock\Actions\UploadStockFile;
use App\Files\FileResponse;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use App\Support\Priv8Query;
use App\Support\SameOriginReferer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * priv8: Stock（/stock、2026-12-12）。長く残す情報をまとめる。URL は MediaWiki と同じ形:
 *
 * - /stock/ページ名                     閲覧（?oldid=N で古い版）
 * - /stock/ページ名?action=edit         編集（?oldid=N でその版の中身から＝この版に戻す）
 * - /stock/ページ名?action=history      履歴
 * - /stock/ページ名?diff=N&oldid=M      差分（diff は版の番号か prev・next・cur）
 * - /stock/特別:検索?search=語           検索（題がそのままあればそのページへ）
 *
 * 原則は非公開（SNS の参加者だけ）で、「公開ページの一覧」に載せたページだけを、ログインしていない人も読める（StockPublicList）。書けるのはログインしたメンバー。
 * ログインしていない人に見せるのは公開ページの今の本文だけ。履歴・差分・古い版・最近の更新・書いた人の名前は SNS の中のもの
 * （公開にする前の版に、内輪の話が残っているため。stock-public-tape、2026-12-27）。
 */
class StockController extends Controller
{
    private const HISTORY_LIMIT = 100;

    private const SEARCH_LIMIT = 50;

    public function __construct(private readonly StockRenderer $renderer, private readonly SaveStockPage $saver) {}

    public function home(): RedirectResponse
    {
        return redirect(StockTitle::url(StockTitle::MAIN_PAGE));
    }

    public function show(Request $request, string $title): Response|RedirectResponse
    {
        $normalized = StockTitle::normalize($title);
        if (! StockTitle::isValid($normalized)) {
            return $this->render('stock/missing', ['title' => $title, 'reason' => 'invalid'], 400);
        }
        // 空白や小文字で来たら、決まった形の URL へ（MediaWiki と同じ）
        if ($normalized !== str_replace('_', ' ', $title)) {
            return redirect(StockTitle::url($normalized).($request->getQueryString() ? '?'.$request->getQueryString() : ''));
        }
        if (StockTitle::isSpecial($normalized)) {
            return $this->special($request, $normalized);
        }

        $viewer = $this->viewerOrGuest();
        $page = StockPage::query()->where('title', $normalized)->first();

        if ($page !== null && ! StockAccess::canRead($viewer, $page)) {
            // 名前を変えた公開ページの古い住所。転送のページは一覧に載らないが、先が公開なら送る
            $moved = StockTitle::redirectTarget($page->content);
            if ($moved !== null && StockAccess::readable($viewer)->where('title', $moved[0])->exists()) {
                return redirect(StockTitle::url($moved[0]).($moved[1] !== '' ? '#'.$moved[1] : ''));
            }

            return $this->render('stock/missing', ['title' => $normalized, 'reason' => 'login'], 403);
        }

        $action = Priv8Query::text($request, 'action', 'view');
        if ($viewer === null && $page !== null && ($action === 'history' || $request->has('diff') || $request->has('oldid'))) {
            return redirect()->guest(route('login'));
        }
        if ($action === 'edit' || $action === 'submit') {
            return $this->edit($request, $normalized, $page, $viewer);
        }
        $file = $this->fileProps($normalized, $viewer);
        $categoryMembers = $this->categoryMembers($normalized, $viewer !== null);
        if ($page === null && ($file !== null || $categoryMembers !== null) && $action === 'view') {
            // 画像はあるが説明のページが無い（MediaWiki と同じく、画像だけのページを出す）
            return $this->render('stock/page', [
                'page' => $this->titleProps($normalized, false), 'html' => '', 'toc' => [], 'categories' => [],
                'file' => $file, 'categoryMembers' => $categoryMembers, 'redirectedFrom' => null, 'oldRevision' => null, 'lastEdited' => null,
            ]);
        }
        if ($page === null) {
            return $this->render('stock/missing', ['title' => $normalized, 'reason' => 'none', 'page' => $this->titleProps($normalized, false)], 404);
        }
        if ($action === 'history') {
            return $this->history($page);
        }
        if ($request->has('diff')) {
            return $this->diff($request, $page, $viewer);
        }

        // 転送のページ（#REDIRECT [[先]]）は先へ送る。?redirect=no なら転送のページそのものを出す
        $target = StockTitle::redirectTarget($page->content);
        if ($target !== null && ! $request->has('oldid') && $request->query('redirect') !== 'no' && $target !== $page->title) {
            [$targetTitle, $fragment] = $target;
            session()->flash('stock_redirected_from', $page->title);

            return redirect(StockTitle::url($targetTitle).($fragment !== '' ? '#'.$fragment : ''));
        }

        $revision = null;
        if ($request->has('oldid')) {
            $revision = $page->revisions()->with('member.avatar.file')->whereKey($request->integer('oldid'))->first();
            if ($revision === null) {
                return $this->render('stock/missing', ['title' => $normalized, 'reason' => 'revision'], 404);
            }
        }
        $latest = $page->latestRevision()->with('member.avatar.file')->first();
        $content = $revision !== null ? $revision->content : $page->content;
        $rendered = $this->renderer->render($page->title, $content, $viewer !== null);

        return $this->render('stock/page', [
            'page' => $this->pageProps($page),
            'html' => $rendered['html'],
            'toc' => $rendered['toc'],
            'categories' => $rendered['categories'],
            'file' => $file,
            'categoryMembers' => $categoryMembers,
            'redirectedFrom' => session('stock_redirected_from'),
            'redirectTo' => $rendered['redirect'] !== null ? ['title' => $rendered['redirect'], 'url' => StockTitle::url($rendered['redirect'])] : null,
            'oldRevision' => $revision !== null && (int) $revision->id !== (int) $page->latest_revision_id ? $this->revisionProps($revision) + [
                'previousId' => $page->revisions()->where('id', '<', $revision->id)->max('id'),
                'nextId' => $page->revisions()->where('id', '>', $revision->id)->min('id'),
            ] : null,
            'lastEdited' => match (true) {
                $latest === null => null,
                $viewer === null => ['member' => null, 'summary' => ''] + $this->revisionProps($latest),
                default => $this->revisionProps($latest),
            },
        ]);
    }

    public function save(Request $request, string $title): RedirectResponse
    {
        $member = $this->member();
        $normalized = StockTitle::normalize($title);
        if (! StockTitle::isValid($normalized) || StockTitle::isSpecial($normalized)) {
            throw ValidationException::withMessages(['title' => 'このページ名は使えません。']);
        }

        $data = $request->validate([
            'content' => ['present', 'nullable', 'string', 'max:2000000'],
            'summary' => ['nullable', 'string', 'max:500'],
            'baseRevisionId' => ['nullable', 'integer'],
            'confirmPublish' => ['nullable', 'array', 'max:1000'],
            'confirmPublish.*' => ['string', 'max:255'],
        ]);
        $content = str_replace(["\r\n", "\r"], "\n", (string) ($data['content'] ?? ''));
        $content = rtrim($content);
        $summary = trim((string) ($data['summary'] ?? ''));

        $page = $this->saver->save(
            $member,
            $normalized,
            $content,
            $summary,
            isset($data['baseRevisionId']) ? (int) $data['baseRevisionId'] : null,
            array_values($data['confirmPublish'] ?? []),
        );

        return redirect(StockTitle::url($page->title));
    }

    /** 画像の中身（/stock-file/名前.jpg）。ログインしていない人には、公開ページで使っている画像だけ（StockPublicFiles） */
    public function file(Request $request, string $name, FileResponse $responses): Response
    {
        $stockFile = StockFile::query()->where('name', StockTitle::fileName('ファイル:'.$name) ?? $name)->with('file')->first();
        abort_unless($stockFile?->file !== null && FileResponse::isRaster($stockFile->file), 404);
        $viewer = $this->viewerOrGuest();
        abort_unless(StockPublicFiles::canRead($viewer, $stockFile->name), 404);

        // 途中の置き場（Cloudflare など）に残すと、メンバーが開いた画像が外の人にも返る。メンバーの分は手元のブラウザにだけ残す
        return $responses->send($request, $stockFile->file, ['Cache-Control' => $viewer !== null ? 'private, max-age=86400' : 'no-cache, private']);
    }

    /** 編集画面のプレビュー（保存しない） */
    public function preview(Request $request): JsonResponse
    {
        $this->member();
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['present', 'nullable', 'string', 'max:2000000'],
        ]);
        $rendered = $this->renderer->render(StockTitle::normalize($data['title']), (string) ($data['content'] ?? ''), true);

        return response()->json($rendered);
    }

    /**
     * 見たまま編集の中身（priv8-stock-visual-edit）。ページを読んでいる間に裏で読み、「編集」を押した瞬間に書けるようにする。
     */
    public function editModel(Request $request, StockEditModel $model): JsonResponse
    {
        $member = $this->member();
        $title = StockTitle::normalize(Priv8Query::text($request, 'title'));
        $page = StockPage::query()->where('title', $title)->first();
        abort_if($page === null || ! StockAccess::canRead($member, $page) || ! StockAccess::canEdit($member), 404);
        abort_if(StockTitle::redirectTarget($page->content) !== null, 404);

        return response()->json([
            'revisionId' => $page->latest_revision_id,
            'content' => $page->content,
        ] + $model->build($page->title, $page->content, true));
    }

    /** 画像を上げる（貼り付け・ドラッグ・選ぶ）。質問はしない */
    public function upload(Request $request, UploadStockFile $uploader): JsonResponse
    {
        $member = $this->member();
        $request->validate(['file' => ['required', 'file', 'max:30720']]);
        $stockFile = $uploader->upload($member, $request->file('file'));
        $file = $stockFile->file;

        return response()->json([
            'name' => $stockFile->name,
            'url' => StockFile::url($stockFile->name),
            'width' => $file?->width,
            'height' => $file?->height,
        ]);
    }

    /** 編集欄の「#」の候補: Stock のページの題 */
    public function suggest(Request $request): JsonResponse
    {
        $this->member();
        $q = trim(Priv8Query::text($request, 'q'));
        $query = StockPage::query()->orderByDesc('updated_at')->orderByDesc('id')->limit(8);
        if ($q !== '') {
            SearchCollation::whereContains($query, 'title', $q);
        }

        return response()->json($query->pluck('title')->map(fn (string $t) => ['title' => $t])->values());
    }

    private function edit(Request $request, string $title, ?StockPage $page, ?Member $viewer): Response|RedirectResponse
    {
        if (! StockAccess::canEdit($viewer)) {
            return redirect()->guest(route('login'));
        }

        $content = $page?->content ?? '';
        $summary = '';
        $fromRevision = null;
        if ($page !== null && $request->has('oldid')) {
            $revision = $page->revisions()->whereKey($request->integer('oldid'))->first();
            if ($revision !== null && (int) $revision->id !== (int) $page->latest_revision_id) {
                $content = $revision->content;
                $fromRevision = (int) $revision->id;
                $summary = '版 '.$revision->id.' に戻す';
            }
        }

        return $this->render('stock/edit', [
            'page' => $page !== null ? $this->pageProps($page) : $this->titleProps($title, false) + ['scope' => 'members'],
            'content' => $content,
            'summary' => $summary,
            'baseRevisionId' => $page?->latest_revision_id,
            'fromRevision' => $fromRevision,
            'redlink' => $request->boolean('redlink'),
        ]);
    }

    private function history(StockPage $page): Response
    {
        $revisions = $page->revisions()->with('member.avatar.file')->orderByDesc('id')->limit(self::HISTORY_LIMIT)->get();
        $parentSizes = StockRevision::query()->whereIn('id', $revisions->pluck('parent_id')->filter()->all())->pluck('size', 'id');

        return $this->render('stock/history', [
            'page' => $this->pageProps($page),
            'revisions' => $revisions->map(fn (StockRevision $r) => $this->revisionProps($r) + [
                'sizeDiff' => $r->size - (int) ($r->parent_id !== null ? ($parentSizes[$r->parent_id] ?? 0) : 0),
                'isLatest' => (int) $r->id === (int) $page->latest_revision_id,
                'isFirst' => $r->parent_id === null,
            ])->values()->all(),
        ]);
    }

    private function diff(Request $request, StockPage $page, ?Member $viewer): Response
    {
        $revisions = $page->revisions()->with('member.avatar.file');
        $diff = Priv8Query::text($request, 'diff');
        $oldId = $request->has('oldid') ? $request->integer('oldid') : null;

        // MediaWiki と同じ読み方: diff=prev/next/cur は oldid から、数字だけなら oldid（無ければ一つ前）と比べる
        $old = null;
        $new = null;
        if ($oldId !== null && in_array($diff, ['prev', 'next', 'cur'], true)) {
            $base = (clone $revisions)->whereKey($oldId)->first();
            if ($base !== null) {
                [$old, $new] = match ($diff) {
                    'prev' => [(clone $revisions)->where('id', '<', $base->id)->orderByDesc('id')->first(), $base],
                    'next' => [$base, (clone $revisions)->where('id', '>', $base->id)->orderBy('id')->first()],
                    default => [$base, (clone $revisions)->whereKey($page->latest_revision_id)->first()],
                };
            }
        } else {
            $new = ctype_digit($diff) ? (clone $revisions)->whereKey((int) $diff)->first() : (clone $revisions)->whereKey($page->latest_revision_id)->first();
            if ($new !== null) {
                $old = $oldId !== null
                    ? (clone $revisions)->whereKey($oldId)->first()
                    : (clone $revisions)->where('id', '<', $new->id)->orderByDesc('id')->first();
            }
        }
        if ($old !== null && $new !== null && $old->id > $new->id) {
            [$old, $new] = [$new, $old];
        }
        if ($new === null) {
            $new = (clone $revisions)->whereKey($page->latest_revision_id)->first();
        }
        abort_if($new === null, 404);

        $rendered = $this->renderer->render($page->title, $new->content, $viewer !== null);

        return $this->render('stock/diff', [
            'page' => $this->pageProps($page),
            'old' => $old !== null ? $this->revisionProps($old) + ['previousId' => $page->revisions()->where('id', '<', $old->id)->max('id')] : null,
            'new' => $this->revisionProps($new) + [
                'isLatest' => (int) $new->id === (int) $page->latest_revision_id,
                'nextId' => $page->revisions()->where('id', '>', $new->id)->min('id'),
            ],
            'rows' => StockDiff::rows($old?->content ?? '', $new->content),
            'html' => $rendered['html'],
        ]);
    }

    private function special(Request $request, string $title): Response|RedirectResponse
    {
        $name = Str::after($title, ':');
        if (in_array($name, ['検索', 'Search'], true)) {
            return $this->search($request);
        }
        // 特別:移動/ページ名（MediaWiki の MovePage）
        if (preg_match('#^(?:移動|MovePage)/(.+)$#u', $name, $m) === 1) {
            return $this->moveForm(trim($m[1]));
        }
        // 特別:最近の更新（MediaWiki の RecentChanges。2026-12-20 提案 2）。だれがいつ直したかは SNS の中のもの
        if (in_array($name, ['最近の更新', 'RecentChanges'], true)) {
            if ($this->viewerOrGuest() === null) {
                return redirect()->guest(route('login'));
            }

            return $this->recentChanges($request);
        }
        // 特別:ウォッチリスト（MediaWiki の Watchlist。priv8-stock-features の (2)）。ウォッチしたページの最近の更新と、ウォッチしているページ
        if (in_array($name, ['ウォッチリスト', 'Watchlist'], true)) {
            $viewer = $this->viewerOrGuest();
            if ($viewer === null) {
                return redirect()->guest(route('login'));
            }

            return $this->recentChanges($request, $viewer);
        }
        // 特別:リンク元/ページ名（MediaWiki の WhatLinksHere）。テンプレート:Outdated の説明などが張っている（2026-12-20）
        if (preg_match('#^(?:リンク元|WhatLinksHere)(?:/(.+))?$#u', $name, $m) === 1) {
            return $this->linksHere(trim((string) ($m[1] ?? $request->query('target', ''))));
        }
        // 特別:グループのページ（priv8-stock-group-pages）。グループの名前はログインした人にだけ見せる
        if (in_array($name, ['グループのページ', 'GroupPages'], true)) {
            if ($this->viewerOrGuest() === null) {
                return redirect()->guest(route('login'));
            }

            return $this->render('stock/group-pages', ['groups' => StockGroupPages::all()]);
        }

        return $this->render('stock/missing', ['title' => $title, 'reason' => 'special'], 404);
    }

    private function search(Request $request): Response|RedirectResponse
    {
        $viewer = $this->viewerOrGuest();
        $q = trim(Priv8Query::text($request, 'search'));

        // 題がそのままあれば、そのページへ（MediaWiki の「表示」）。全文検索を選んだ（fulltext）ときは結果を出す
        if ($q !== '' && ! $request->boolean('fulltext')) {
            $exact = StockAccess::readable($viewer)->where('title', StockTitle::normalize($q))->value('title');
            if ($exact !== null) {
                return redirect(StockTitle::url($exact));
            }
        }

        $results = [];
        if ($q !== '') {
            $found = StockAccess::readable($viewer)
                ->where(fn ($w) => SearchCollation::orWhereContains(SearchCollation::whereContains($w, 'title', $q), 'content', $q))
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(self::SEARCH_LIMIT)
                ->get();
            // 題に語を含むページを先に（MediaWiki も題の一致を上に出す）
            $needle = mb_strtolower($q);
            $public = StockPublicList::pages();
            $results = $found->sortBy(fn (StockPage $p) => str_contains(mb_strtolower($p->title), $needle) ? 0 : 1)
                ->map(fn (StockPage $p) => [
                    'title' => $p->title,
                    'url' => StockTitle::url($p->title),
                    'scope' => isset($public[(int) $p->id]) ? 'public' : 'members',
                    'snippet' => $this->snippet($p->content, $q),
                    'size' => strlen($p->content),
                    'updatedAt' => $p->updated_at?->toIso8601String(),
                ])->values()->all();
        }
        $normalized = $q !== '' ? StockTitle::normalize($q) : '';

        return $this->render('stock/search', [
            'query' => $q,
            'results' => $results,
            'createTitle' => $normalized !== '' && StockTitle::isValid($normalized) && ! StockTitle::isSpecial($normalized)
                && ! StockPage::query()->where('title', $normalized)->exists() ? $normalized : null,
        ]);
    }

    private function moveForm(string $target): Response|RedirectResponse
    {
        $viewer = $this->viewerOrGuest();
        if (! StockAccess::canEdit($viewer)) {
            return redirect()->guest(route('login'));
        }
        $page = StockPage::query()->where('title', StockTitle::normalize(str_replace('_', ' ', $target)))->first();
        abort_if($page === null, 404);

        return $this->render('stock/move', ['from' => (string) $page->title, 'fromUrl' => StockTitle::url((string) $page->title)]);
    }

    /** ページの移動（POST /stock-api/move）。移したら新しい名前のページへ */
    public function move(Request $request, MoveStockPage $mover): RedirectResponse
    {
        $member = $this->member();
        abort_unless(StockAccess::canEdit($member), 403);
        $data = $request->validate([
            'from' => ['required', 'string', 'max:255'],
            'to' => ['required', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:300'],
            'leaveRedirect' => ['boolean'],
        ]);
        $to = MoveStockPage::target($data['to']);
        $page = StockPage::query()->where('title', StockTitle::normalize($data['from']))->firstOrFail();
        $moved = $mover($member, $page, $to, trim((string) ($data['reason'] ?? '')), (bool) ($data['leaveRedirect'] ?? true));

        return redirect(StockTitle::url((string) $moved->title));
    }

    /** 外部に公開する・公開をやめる（POST /stock-api/publish）。「公開ページの一覧」に行を足す・消す。戻る先は元の画面 */
    public function publish(Request $request): RedirectResponse
    {
        $member = $this->member();
        abort_unless(StockAccess::canEdit($member), 403);
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'public' => ['required', 'boolean']]);
        $page = StockPage::query()->where('title', StockTitle::normalize($data['title']))->firstOrFail();
        abort_if(StockPublicList::isList((string) $page->title), 422);
        StockPublicList::set($member, $page, (bool) $data['public']);

        return redirect(SameOriginReferer::or($request, StockTitle::url((string) $page->title)));
    }

    /** タブの ☆（POST /stock-api/watch）。ウォッチリストに入れる・外す。戻る先は元の画面 */
    public function watch(Request $request): RedirectResponse
    {
        $member = $this->member();
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'watch' => ['required', 'boolean']]);
        $title = StockTitle::normalize($data['title']);
        abort_unless(StockTitle::isValid($title) && ! StockTitle::isSpecial($title), 422);
        $data['watch'] ? StockWatches::watch($member, $title) : StockWatches::unwatch($member, $title);

        return redirect(SameOriginReferer::or($request, StockTitle::url($title)));
    }

    /**
     * 特別:最近の更新。読めるページの版を新しい順に（?days=1〜30、多くて 200 件）。
     * $watcher を渡すと特別:ウォッチリスト（その人がウォッチしているページとそのノートだけ）。
     */
    private function recentChanges(Request $request, ?Member $watcher = null): Response
    {
        $viewer = $this->viewerOrGuest();
        $days = max(1, min(30, $request->integer('days', 7)));
        $readable = StockAccess::readable($viewer)->select('id');
        $watched = $watcher !== null ? StockWatches::titles($watcher) : null;
        if ($watched !== null) {
            $readable->whereIn('title', $watched->flatMap(fn (string $t) => [$t, StockTitle::TALK.':'.$t])->all());
        }
        $revisions = StockRevision::query()
            ->with(['member.avatar.file', 'page:id,title,latest_revision_id'])
            ->whereIn('page_id', $readable)
            ->where('created_at', '>=', now()->subDays($days))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'page_id', 'parent_id', 'member_id', 'summary', 'size', 'created_at']);
        $parentSizes = StockRevision::query()->whereIn('id', $revisions->pluck('parent_id')->filter()->all())->pluck('size', 'id');

        return $this->render('stock/recent-changes', [
            'days' => $days,
            'watchlist' => $watched === null ? null : $this->watchlistPages($watched->all()),
            'changes' => $revisions->filter(fn (StockRevision $r) => $r->page !== null)->map(fn (StockRevision $r) => $this->revisionProps($r) + [
                'title' => (string) $r->page->title,
                'url' => StockTitle::url((string) $r->page->title),
                'parentId' => $r->parent_id !== null ? (int) $r->parent_id : null,
                'isNew' => $r->parent_id === null,
                'isLatest' => (int) $r->id === (int) $r->page->latest_revision_id,
                'sizeDiff' => $r->size - (int) ($r->parent_id !== null ? ($parentSizes[$r->parent_id] ?? 0) : 0),
            ])->values()->all(),
        ]);
    }

    /**
     * 特別:リンク元。本文に [[ページ名]] と書いたページ、テンプレートなら {{名前}} と貼ったページを並べる。
     * 索引の表は持たず、本文を探す（ページ数が数百のうちはこれで足りる）。
     */
    private function linksHere(string $target): Response
    {
        $viewer = $this->viewerOrGuest();
        $target = $target !== '' ? StockTitle::normalize(str_replace('_', ' ', $target)) : '';
        $results = [];
        if ($target !== '' && StockTitle::isValid($target)) {
            $isTemplate = str_starts_with($target, 'テンプレート:');
            $name = $isTemplate ? mb_substr($target, mb_strlen('テンプレート:')) : $target;
            $loose = fn (string $s): string => str_replace(' ', '[ _]+', preg_quote($s, '/'));
            $pattern = $isTemplate
                ? '/\{\{\s*(?:(?:テンプレート|Template)\s*:\s*)?'.$loose($name).'\s*[|}]/ui'
                : '/\[\[\s*:?'.$loose($name).'\s*[|\]#]/ui';
            $results = StockAccess::readable($viewer)
                ->where('title', '!=', $target)
                // 先に本文を粗く絞る。[[Center_Camp]] のように _ で書いたものも拾うよう、名前の一番長い語で探す
                ->where(fn ($w) => SearchCollation::whereContains($w, 'content', collect(preg_split('/\s+/u', $name))->sortByDesc(fn (string $s) => mb_strlen($s))->first()))
                ->orderBy('title')
                ->get(['title', 'content', 'updated_at'])
                ->filter(fn (StockPage $p) => preg_match($pattern, $p->content) === 1)
                ->map(fn (StockPage $p) => ['title' => $p->title, 'url' => StockTitle::url($p->title)])
                ->values()->all();
        }

        return $this->render('stock/links-here', ['target' => $target, 'targetUrl' => $target !== '' ? StockTitle::url($target) : null, 'results' => $results]);
    }

    private function snippet(string $content, string $q): string
    {
        $text = (string) preg_replace(["/'{2,}/", '/\[\[(?:[^|\]]*\|)?([^\]]*)\]\]/u', '/<[^>]+>/', '/\{\{[^}]*\}\}/u', '/\s+/u'], ['', '$1', '', '', ' '], $content);
        $at = mb_stripos($text, $q);
        $start = $at === false ? 0 : max(0, $at - 40);
        $piece = mb_substr($text, $start, 160);
        $html = e($piece);
        if ($at !== false) {
            $html = (string) preg_replace('/'.preg_quote(e($q), '/').'/iu', '<span class="searchmatch">$0</span>', $html);
        }

        return ($start > 0 ? '…' : '').$html.(mb_strlen($text) > $start + 160 ? '…' : '');
    }

    /**
     * カテゴリ:名前 のページなら、そのカテゴリのページ（無ければ null。ページがあれば空でも配列）。
     *
     * @return list<array{title: string, url: string}>|null
     */
    private function categoryMembers(string $title, bool $membersVisible): ?array
    {
        if (! str_starts_with($title, StockTitle::NAMESPACE_NAMES[14].':')) {
            return null;
        }
        $members = StockCategories::members($title, $membersVisible)
            ->map(fn (StockPage $p) => ['title' => (string) $p->title, 'url' => StockTitle::url((string) $p->title)])
            ->all();

        return $members === [] && ! StockPage::query()->where('title', $title)->exists() ? null : $members;
    }

    /**
     * ファイル:名前 のページなら、その画像。
     *
     * @return array{name: string, url: string, width: int|null, height: int|null, size: int, mime: string}|null
     */
    private function fileProps(string $title, ?Member $viewer): ?array
    {
        $name = StockTitle::fileName($title);
        if ($name === null) {
            return null;
        }
        $stockFile = StockFile::query()->where('name', $name)->with('file')->first();
        if ($stockFile?->file === null || ! StockPublicFiles::canRead($viewer, $stockFile->name)) {
            return null;
        }

        return [
            'name' => $stockFile->name,
            'url' => StockFile::url($stockFile->name),
            'width' => $stockFile->file->width,
            'height' => $stockFile->file->height,
            'size' => (int) $stockFile->file->byte_size,
            'mime' => (string) $stockFile->file->type,
        ];
    }

    /** @return array<string, mixed> */
    private function pageProps(StockPage $page): array
    {
        return $this->titleProps($page->title, true) + [
            'scope' => StockPublicList::isPublic($page) ? 'public' : 'members',
            'isPublicList' => StockPublicList::isList((string) $page->title),
        ];
    }

    /**
     * 題と、タブの「ページ」「ノート」の行き先（ノート:題。あるかどうかで赤くする）。
     *
     * @return array<string, mixed>
     */
    private function titleProps(string $title, bool $exists): array
    {
        $isTalk = str_starts_with($title, StockTitle::TALK.':');
        $subject = $isTalk ? Str::after($title, ':') : $title;
        $talk = StockTitle::TALK.':'.$subject;
        $other = $isTalk ? $subject : $talk;

        return [
            'title' => $title,
            'url' => StockTitle::url($title),
            'exists' => $exists,
            'isTalk' => $isTalk,
            'subjectUrl' => StockTitle::url($subject),
            'talkUrl' => StockTitle::url($talk),
            'otherExists' => StockAccess::readable($this->viewerOrGuest())->where('title', $other)->exists(),
            // グループと同じ名前のページなら、そのグループ（ログインした人にだけ）
            'group' => request()->user() instanceof Member ? StockGroupPages::refFor($title) : null,
            // ウォッチリストに入っているか（タブの ☆。ログインした人だけ）
            'watched' => ($viewer = request()->user()) instanceof Member && StockWatches::isWatching($viewer, $title),
        ];
    }

    /**
     * 特別:ウォッチリストの下に並べる、ウォッチしているページ（無いページは赤リンク）。
     *
     * @param  list<string>  $titles
     * @return list<array{title: string, url: string, exists: bool}>
     */
    private function watchlistPages(array $titles): array
    {
        $existing = array_flip(StockPage::query()->whereIn('title', $titles)->pluck('title')->all());

        return array_map(fn (string $t) => ['title' => $t, 'url' => StockTitle::url($t), 'exists' => isset($existing[$t])], $titles);
    }

    /** @return array<string, mixed> */
    private function revisionProps(StockRevision $revision): array
    {
        return [
            'id' => (int) $revision->id,
            'createdAt' => $revision->created_at?->toIso8601String(),
            'member' => $revision->member !== null ? MemberNames::ref($revision->member) : null,
            'summary' => $revision->summary,
            'size' => $revision->size,
        ];
    }

    /** @param array<string, mixed> $props */
    private function render(string $component, array $props, int $status = 200): Response
    {
        $viewer = request()->user();

        return Inertia::render($component, $props + [
            'stock' => [
                'mainPage' => StockTitle::MAIN_PAGE,
                'mainPageUrl' => StockTitle::url(StockTitle::MAIN_PAGE),
                'canEdit' => $viewer instanceof Member,
                // どのページを外部に公開するかを決める一覧（参加者だけが読める）
                'publicListUrl' => $viewer instanceof Member ? StockTitle::url(StockPublicList::TITLE) : null,
            ],
        ])->toResponse(request())->setStatusCode($status);
    }

    private function member(): Member
    {
        $member = $this->viewerOrGuest();
        abort_if($member === null, 403);

        return $member;
    }
}
