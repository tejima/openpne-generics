<?php

namespace App\Features\Priv8Maps;

use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use Normalizer;

/**
 * priv8: 本文の `#map:名前`（resources/js/lib/priv8-map-tags.ts）が指す場所を探す（2026-12-09、仮の記法）。
 * 見られるマップのうち、名前が同じもの（空白・大文字小文字・全角半角を無視）を、オブジェクト → グループ → メンバーの順に、
 * 新しいマップから探す。同じ名前が無ければ、名前を含むものを同じ順で探す。
 * グループ・メンバーは、どこにも置かれていなければ一番新しいマップで開く（そこで「地図に置く」ができる）。
 */
class MapTagResolver
{
    /** 一度に見るオブジェクトの数の上限（名前のあるものだけ） */
    private const MAX_FEATURES = 20000;

    /** @return array{mapId: int, feature?: int, pin?: string}|null */
    public function resolve(Member $member, string $name): ?array
    {
        $needle = self::normalize($name);
        if ($needle === '') {
            return null;
        }
        $maps = MapAccess::visible($member)->orderByDesc('updated_at')->orderByDesc('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($maps === []) {
            return null;
        }
        $rank = array_flip($maps);

        foreach ([true, false] as $exact) {
            $hit = $this->feature($maps, $rank, $needle, $exact)
                ?? $this->group($maps, $rank, $needle, $exact)
                ?? $this->member($maps, $rank, $needle, $exact);
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    public static function normalize(string $name): string
    {
        $name = Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name;

        return mb_strtolower((string) preg_replace('/[\s\x{3000}]+/u', '', $name));
    }

    private static function matches(string $candidate, string $needle, bool $exact): bool
    {
        $c = self::normalize($candidate);

        return $exact ? $c === $needle : ($c !== '' && str_contains($c, $needle));
    }

    /**
     * @param  list<int>  $maps
     * @param  array<int, int>  $rank
     * @return array{mapId: int, feature: int}|null
     */
    private function feature(array $maps, array $rank, string $needle, bool $exact): ?array
    {
        $best = null;
        MapFeature::query()->whereIn('map_id', $maps)->whereNotNull('name')->where('name', '!=', '')
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(self::MAX_FEATURES)->get(['id', 'map_id', 'name'])
            ->each(function (MapFeature $f) use (&$best, $rank, $needle, $exact) {
                if (self::matches((string) $f->name, $needle, $exact) && ($best === null || $rank[(int) $f->map_id] < $rank[(int) $best->map_id])) {
                    $best = $f;
                }
            });

        return $best ? ['mapId' => (int) $best->map_id, 'feature' => (int) $best->id] : null;
    }

    /**
     * @param  list<int>  $maps
     * @param  array<int, int>  $rank
     * @return array{mapId: int, pin: string}|null
     */
    private function group(array $maps, array $rank, string $needle, bool $exact): ?array
    {
        if (! Feature::Group->enabled()) {
            return null;
        }
        $group = Group::query()->get(['id', 'name'])->first(fn (Group $g) => self::matches((string) $g->name, $needle, $exact));

        return $group ? $this->placed(MapGroupPin::class, 'group_id', 'group', (int) $group->id, $maps, $rank) : null;
    }

    /**
     * @param  list<int>  $maps
     * @param  array<int, int>  $rank
     * @return array{mapId: int, pin: string}|null
     */
    private function member(array $maps, array $rank, string $needle, bool $exact): ?array
    {
        $found = Member::query()->where('is_login_rejected', false)->get(['id', 'name'])
            ->first(fn (Member $m) => self::matches((string) $m->name, $needle, $exact));

        return $found ? $this->placed(MapMemberPin::class, 'member_id', 'member', (int) $found->getKey(), $maps, $rank) : null;
    }

    /**
     * 置かれているうちで一番新しいマップ。どこにも置かれていなければ、見られる一番新しいマップ。
     *
     * @param  class-string<MapGroupPin|MapMemberPin>  $model
     * @param  list<int>  $maps
     * @param  array<int, int>  $rank
     * @return array{mapId: int, pin: string}
     */
    private function placed(string $model, string $column, string $kind, int $id, array $maps, array $rank): array
    {
        $on = $model::query()->whereIn('map_id', $maps)->where($column, $id)->pluck('map_id')->map(fn ($m) => (int) $m)->all();
        usort($on, fn (int $a, int $b) => $rank[$a] <=> $rank[$b]);

        return ['mapId' => $on[0] ?? $maps[0], 'pin' => "{$kind}:{$id}"];
    }
}
