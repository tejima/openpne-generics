<?php

namespace App\Features\Priv8Stock;

use App\Features\Priv8Stock\Actions\MoveStockPage;
use App\Models\Group;
use App\Models\Member;

/**
 * priv8: グループと同じ名前の Stock のページ（priv8-stock-group-pages、2026-12-12・2026-12-23 の決定）。
 *
 * グループができたら、グループと全く同じ名前のページが予約される。ページは自動では作らず、名前だけ。
 * - 書けるのは、書ける人なら誰でも（荒れたら後で絞る）
 * - ほかのページをその名前へ移動することはできない（ほかの用途に使わせない）
 * - グループの名前を変えたら、ページも新しい名前へ移し、旧名に転送を残す
 * - グループを消しても、ページは残す
 * - 特別:グループのページ に全グループを並べ、まだ無いものは赤リンク
 */
class StockGroupPages
{
    /** グループの名前をそのまま題にしたもの。題に使えない名前・名前空間の付く名前（「ノート:X」など）なら null */
    public static function titleFor(string $name): ?string
    {
        $title = StockTitle::normalize($name);
        if (! StockTitle::isValid($title)) {
            return null;
        }
        if (preg_match('/^([^:]+?)\s*:/u', $title, $m) === 1 && StockTitle::namespaceOf($m[1]) !== null) {
            return null;
        }

        return $title;
    }

    /** この題を予約しているグループ（無ければ null） */
    public static function groupFor(string $title): ?Group
    {
        $title = StockTitle::normalize($title);
        if ($title === '' || (str_contains($title, ':') && self::titleFor($title) === null)) {
            return null;
        }

        // グループは数百のうちは全部読んで比べる（空白・_・英字の頭の大小を題と同じに揃えるため）
        return Group::query()->orderBy('id')->get(['id', 'name'])
            ->first(fn (Group $g) => self::titleFor((string) $g->name) === $title);
    }

    /**
     * 画面に出すグループの印（Stock の題の下の「このページはグループ #X のページです」）。
     *
     * @return array{id: int, name: string, url: string}|null
     */
    public static function refFor(string $title): ?array
    {
        $group = self::groupFor($title);

        return $group === null ? null : ['id' => (int) $group->id, 'name' => (string) $group->name, 'url' => '/g'.$group->id];
    }

    /**
     * グループの画面から Stock のページへ（書かれていなければ編集を開く）。Stock が切られているか、題にできない名前なら null。
     *
     * @return array{title: string, url: string, exists: bool}|null
     */
    public static function linkFor(Group $group): ?array
    {
        if (! config('priv8.stock')) {
            return null;
        }
        $title = self::titleFor((string) $group->name);
        if ($title === null) {
            return null;
        }
        $exists = StockPage::query()->where('title', $title)->exists();

        return ['title' => $title, 'url' => StockTitle::url($title).($exists ? '' : '?action=edit&redlink=1'), 'exists' => $exists];
    }

    /**
     * 特別:グループのページ。全グループの名前と、そのページがあるか。
     *
     * @return list<array{id: int, name: string, groupUrl: string, title: ?string, url: ?string, exists: bool}>
     */
    public static function all(): array
    {
        $groups = Group::query()->orderBy('name')->get(['id', 'name']);
        $titles = $groups->map(fn (Group $g) => self::titleFor((string) $g->name))->filter()->values()->all();
        $existing = array_flip(StockPage::query()->whereIn('title', $titles)->pluck('title')->all());

        return $groups->map(function (Group $g) use ($existing) {
            $title = self::titleFor((string) $g->name);
            $exists = $title !== null && isset($existing[$title]);

            return [
                'id' => (int) $g->id,
                'name' => (string) $g->name,
                'groupUrl' => '/g'.$g->id,
                'title' => $title,
                'url' => $title === null ? null : StockTitle::url($title).($exists ? '' : '?action=edit&redlink=1'),
                'exists' => $exists,
            ];
        })->values()->all();
    }

    /**
     * グループの名前が変わったら、旧名のページを新しい名前へ移し、旧名に転送を残す。
     * 旧名のページが無い・転送のページ・新しい名前のページがもうある、ときは何もしない。
     */
    public static function followRename(Group $group, string $oldName, ?Member $actor): void
    {
        if (! config('priv8.stock')) {
            return;
        }
        $from = self::titleFor($oldName);
        $to = self::titleFor((string) $group->name);
        if ($from === null || $to === null || $from === $to || StockPublicList::isList($from) || StockPublicList::isList($to)) {
            return;
        }
        $page = StockPage::query()->where('title', $from)->first();
        if ($page === null || StockTitle::redirectTarget((string) $page->content) !== null) {
            return;
        }
        if (StockPage::query()->where('title', $to)->exists()) {
            return;
        }
        $actor ??= Member::query()->find($page->created_by);
        if ($actor === null) {
            return;
        }

        app(MoveStockPage::class)($actor, $page, $to, 'グループの名前が変わったため', true);
    }
}
