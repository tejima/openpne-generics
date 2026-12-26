<?php

namespace App\Features\Priv8Maps;

use App\Features\Priv8Kit\KitCard;
use App\Features\Priv8Kit\KitSource;
use App\Features\Priv8Kit\KitSources;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Collection;

/** priv8: マップを SNS に出す口（kit-fusion）。物はマップそのもの。中の場所のカードは MapLinkCard が持つ */
final class MapKitSource implements KitSource
{
    public function kind(): string
    {
        return 'map';
    }

    public function enabled(): bool
    {
        return (bool) config('priv8.maps');
    }

    public function idOf(string $path): ?int
    {
        return KitSources::numberIn($path, 'map');
    }

    public function cards(Member $viewer, array $ids): array
    {
        return $this->build($viewer, MapAccess::visible($viewer)->with('group')->withCount('features')->findMany($ids));
    }

    public function ofGroup(Member $viewer, Group $group): array
    {
        return $this->listed($viewer, 'group_id', (int) $group->getKey(), Map::SCOPE_GROUP);
    }

    public function byMember(Member $viewer, Member $member): array
    {
        return $this->listed($viewer, 'owner_id', (int) $member->getKey(), null);
    }

    /** @return list<KitCard> */
    private function listed(Member $viewer, string $column, int $id, ?string $scope): array
    {
        return array_values($this->build($viewer, MapAccess::visible($viewer)->with('group')->withCount('features')
            ->where($column, $id)->when($scope !== null, fn ($q) => $q->where('scope', $scope))
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(self::LIMIT)->get()));
    }

    /**
     * @param  Collection<int, Map>  $maps
     * @return array<int, KitCard>
     */
    private function build(Member $viewer, Collection $maps): array
    {
        return $maps->mapWithKeys(fn (Map $map): array => [(int) $map->id => new KitCard(
            kind: 'map',
            id: (int) $map->id,
            href: '/map/'.$map->id,
            title: (string) $map->title,
            line: '場所 '.(int) $map->getAttribute('features_count'),
            group: $map->scope === Map::SCOPE_GROUP ? $map->group : null,
        )])->all();
    }
}
