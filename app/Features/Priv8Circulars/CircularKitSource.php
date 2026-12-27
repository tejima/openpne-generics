<?php

namespace App\Features\Priv8Circulars;

use App\Features\Priv8Kit\KitCard;
use App\Features\Priv8Kit\KitSource;
use App\Features\Priv8Kit\KitSources;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** priv8: 回覧を SNS に出す口（kit-fusion） */
final class CircularKitSource implements KitSource
{
    public function kind(): string
    {
        return 'circular';
    }

    public function enabled(): bool
    {
        return CircularAccess::enabled();
    }

    public function idOf(string $path): ?int
    {
        return KitSources::numberIn($path, 'circulars');
    }

    public function cards(Member $viewer, array $ids): array
    {
        return $this->build($viewer, CircularAccess::visible($viewer)->whereIntegerInRaw('id', $ids));
    }

    public function ofGroup(Member $viewer, Group $group): array
    {
        return array_values($this->build($viewer, CircularAccess::visible($viewer)->where('group_id', $group->getKey())->orderByDesc('id')->limit(self::LIMIT)));
    }

    public function byMember(Member $viewer, Member $member): array
    {
        return array_values($this->build($viewer, CircularAccess::visible($viewer)->where('owner_id', $member->getKey())->orderByDesc('id')->limit(self::LIMIT)));
    }

    /**
     * @param  Builder<Circular>  $query
     * @return array<int, KitCard>
     */
    private function build(Member $viewer, Builder $query): array
    {
        /** @var Collection<int, Circular> $circulars */
        $circulars = $query->with(['group', 'owner'])->withCount(['recipients as seen_count' => fn ($q) => $q->whereNotNull('seen_at')])->get();
        $mine = CircularRecipient::query()->where('member_id', $viewer->getKey())->whereIn('circular_id', $circulars->pluck('id'))->get()->keyBy('circular_id');

        return $circulars->mapWithKeys(fn (Circular $c): array => [(int) $c->id => new KitCard(
            kind: $this->kind(),
            id: (int) $c->id,
            href: $c->url(),
            title: $c->title,
            line: KitCard::line([$c->group === null ? 'メンバー全員へ' : $c->group->name.' へ', (int) $c->getAttribute('seen_count').'人が見ました']),
            action: match (true) {
                ! $mine->has($c->id) => null,
                $mine[$c->id]->seen_at === null => ['label' => '読む', 'primary' => true],
                default => ['label' => '見ました', 'primary' => false],
            },
            status: 'open',
            group: $c->group,
        )])->all();
    }
}
