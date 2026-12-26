<?php

namespace App\Features\Priv8Maps\Actions;

use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapHistory;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: マップを作る。初期の表示位置と既定のレイヤーは config('priv8.map') から。
 */
class CreateMap
{
    public function __invoke(Member $owner, string $title, ?int $groupId): Map
    {
        return DB::transaction(function () use ($owner, $title, $groupId) {
            $map = Map::query()->create([
                'owner_id' => $owner->getKey(),
                'title' => $title,
                'scope' => $groupId !== null ? Map::SCOPE_GROUP : Map::SCOPE_MEMBERS,
                'group_id' => $groupId,
                'edit_scope' => Map::EDIT_VIEWERS,
                'center_lat' => (float) config('priv8.map.center_lat'),
                'center_lng' => (float) config('priv8.map.center_lng'),
                'zoom' => (int) config('priv8.map.zoom'),
            ]);
            foreach ((array) config('priv8.map.default_layers') as $i => $layer) {
                $map->layers()->create([
                    'name' => (string) $layer['name'],
                    'color' => (string) $layer['color'],
                    'icon' => $layer['icon'] ?? null,
                    'visible' => true,
                    'position' => $i,
                ]);
            }
            MapHistory::record($map, 'map', (int) $map->id, $map->title, 'create', $owner, [], MapHistory::mapSnapshot($map));

            return $map;
        });
    }
}
