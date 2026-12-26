<?php

namespace App\Site\Lend;

use App\Features\Priv8Kit\KitCard;
use App\Features\Priv8Kit\KitSource;
use App\Features\Priv8Kit\KitSources;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * かしかり: 物を SNS に出す口。これ 1 つで、日記や Flow に貼ったリンクがカードになり、グループとプロフィールのページに並び、
 * 物の画面に「SNS での会話」が出る。
 */
final class LendKitSource implements KitSource
{
    public function kind(): string
    {
        return 'site-lend';
    }

    public function enabled(): bool
    {
        return true;
    }

    public function idOf(string $path): ?int
    {
        return KitSources::numberIn($path, 'lend');
    }

    public function cards(Member $viewer, array $ids): array
    {
        return $this->build($viewer, LendAccess::visible($viewer)->whereIntegerInRaw('id', $ids)->with(['group', 'owner'])->get());
    }

    public function ofGroup(Member $viewer, Group $group): array
    {
        return $this->listed($viewer, LendAccess::visible($viewer)->where('group_id', $group->getKey()));
    }

    public function byMember(Member $viewer, Member $member): array
    {
        return $this->listed($viewer, LendAccess::visible($viewer)->where('owner_id', $member->getKey()));
    }

    /**
     * @param  Builder<LendItem>  $query
     * @return list<KitCard> いま借りられる物を先に、新しい順
     */
    private function listed(Member $viewer, Builder $query): array
    {
        return array_values($this->build($viewer, $query->with(['group', 'owner'])
            ->orderByRaw('case when lent_at is null then 0 else 1 end')->orderByDesc('id')->limit(self::LIMIT)->get()));
    }

    /**
     * @param  Collection<int, LendItem>  $items
     * @return array<int, KitCard>
     */
    private function build(Member $viewer, Collection $items): array
    {
        $ids = $items->map(fn (LendItem $i): int => (int) $i->id)->all();
        $photos = LendPhoto::urls($ids);
        $asked = LendRequest::query()->whereIn('item_id', $ids)->where('member_id', $viewer->getKey())->pluck('item_id')->flip();

        return $items->mapWithKeys(fn (LendItem $item): array => [(int) $item->id => new KitCard(
            kind: $this->kind(),
            id: (int) $item->id,
            href: '/lend/'.$item->id,
            title: $item->title,
            // だれに貸したかは、持ち主と借りた人だけが知っていればよいので、カードには出さない
            line: KitCard::line([$item->isLent() ? '貸し出し中' : '借りられます', $item->owner?->name]),
            action: match (true) {
                LendAccess::isOwner($viewer, $item) => ['label' => '自分の物', 'primary' => false],
                $asked->has($item->id) => ['label' => '返事待ち', 'primary' => false],
                LendAccess::canAsk($viewer, $item) => ['label' => '借りたい', 'primary' => true],
                default => null,
            },
            imageUrl: $photos[(int) $item->id] ?? null,
            status: $item->isLent() ? 'closed' : 'open',
            group: $item->group,
        )])->all();
    }
}
