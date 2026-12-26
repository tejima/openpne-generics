<?php

namespace App\Features\Priv8Stock;

use App\Features\Priv8Kit\KitCard;
use App\Features\Priv8Kit\KitSource;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Collection;

/** priv8: Stock のページを SNS に出す口（kit-fusion）。まだ無いページ・特別ページは物として扱わない */
final class StockKitSource implements KitSource
{
    public function kind(): string
    {
        return 'stock';
    }

    public function enabled(): bool
    {
        return (bool) config('priv8.stock');
    }

    public function idOf(string $path): ?int
    {
        // 前の名前（/wiki/…）で貼られたリンクも同じページを指す
        if (preg_match('~^/(?:stock|wiki)/(.+)$~s', $path, $m) !== 1) {
            return null;
        }
        $title = StockTitle::normalize($m[1]);
        if (! StockTitle::isValid($title) || StockTitle::isSpecial($title)) {
            return null;
        }
        $page = StockPage::query()->where('title', $title)->first(['id', 'content']);
        // 名前を変えたページの古いリンクは、転送の先（1回だけ）
        $moved = $page === null ? null : StockTitle::redirectTarget((string) $page->content);
        if ($moved !== null) {
            $page = StockPage::query()->where('title', $moved[0])->first(['id']) ?? $page;
        }

        return $page === null ? null : (int) $page->id;
    }

    public function cards(Member $viewer, array $ids): array
    {
        return $this->build(StockAccess::readable($viewer)->findMany($ids, self::COLUMNS));
    }

    public function ofGroup(Member $viewer, Group $group): array
    {
        $title = StockGroupPages::titleFor((string) $group->name);

        return $title === null ? []
            : array_values($this->build(StockAccess::readable($viewer)->where('title', $title)->get(self::COLUMNS)));
    }

    /** そのメンバーが直したページ（最近動いた順） */
    public function byMember(Member $viewer, Member $member): array
    {
        return array_values($this->build(StockAccess::readable($viewer)
            ->whereIn('id', StockRevision::query()->where('member_id', $member->getKey())->select('page_id'))
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(self::LIMIT)->get(self::COLUMNS)));
    }

    private const COLUMNS = ['id', 'title', 'updated_at'];

    /**
     * @param  Collection<int, StockPage>  $pages
     * @return array<int, KitCard>
     */
    private function build(Collection $pages): array
    {
        return $pages->mapWithKeys(fn (StockPage $page): array => [(int) $page->id => new KitCard(
            kind: 'stock',
            id: (int) $page->id,
            href: StockTitle::url((string) $page->title),
            title: (string) $page->title,
            line: $page->updated_at === null ? null : KitCard::time($page->updated_at).' に更新',
        )])->all();
    }
}
