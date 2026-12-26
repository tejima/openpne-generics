<?php

namespace App\Features\Priv8Maps\Actions;

use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapFeature;
use App\Features\Priv8Maps\MapHistory;
use App\Features\Priv8Maps\MapImages;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/** priv8: オブジェクトを消す。消す前の姿を履歴に残し、写真も消す。 */
class DeleteFeature
{
    public function __invoke(Map $map, MapFeature $feature, Member $member): void
    {
        DB::transaction(function () use ($map, $feature, $member) {
            MapHistory::record($map, 'feature', (int) $feature->id, $feature->name, 'delete', $member, MapHistory::featureSnapshot($feature));
            MapImages::purge([(int) $feature->id]);
            $feature->delete();
            $map->touch();
        });
    }
}
