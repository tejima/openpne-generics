<?php

namespace App\Features\Priv8Maps\Actions;

use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapFeature;
use App\Features\Priv8Maps\MapHistory;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: オブジェクトを置く・直す。変更を履歴に残す
 * （形だけが変わったら move、ほかは update）。
 */
class SaveFeature
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(Map $map, Member $member, array $attributes): MapFeature
    {
        return DB::transaction(function () use ($map, $member, $attributes) {
            $feature = $map->features()->create($attributes + [
                'created_by' => $member->getKey(),
                'updated_by' => $member->getKey(),
            ]);
            MapHistory::record($map, 'feature', (int) $feature->id, $feature->name, 'create', $member, [], MapHistory::featureSnapshot($feature));
            $map->touch();

            return $feature;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Map $map, MapFeature $feature, Member $member, array $attributes): MapFeature
    {
        return DB::transaction(function () use ($map, $feature, $member, $attributes) {
            $before = MapHistory::featureSnapshot($feature);
            $feature->fill($attributes + ['updated_by' => $member->getKey()]);
            $feature->save();
            $after = MapHistory::featureSnapshot($feature);
            [$changed] = MapHistory::diff($before, $after);
            $action = array_keys($changed) === ['geometry'] ? 'move' : 'update';
            MapHistory::record($map, 'feature', (int) $feature->id, $feature->name, $action, $member, $before, $after);
            $map->touch();

            return $feature;
        });
    }
}
