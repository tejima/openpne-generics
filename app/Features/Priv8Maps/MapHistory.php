<?php

namespace App\Features\Priv8Maps;

use App\Models\Member;

/**
 * priv8: マップの変更を履歴に残す。前後の値は変わった項目だけを持つ（作る・消すは全部）。
 * 将来、ある時点の配置を組み立て直せるよう、オブジェクトの形（geometry）も含める。
 */
final class MapHistory
{
    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function record(Map $map, string $type, ?int $targetId, string $name, string $action, ?Member $member, array $before = [], array $after = []): ?MapChange
    {
        if ($action === 'update' || $action === 'move') {
            [$before, $after] = self::diff($before, $after);
            if ($before === [] && $after === []) {
                return null;
            }
        }

        return MapChange::query()->create([
            'map_id' => $map->id,
            'target_kind' => $type,
            'target_id' => $targetId,
            'target_name' => mb_substr($name, 0, 200),
            'action' => $action,
            'member_id' => $member?->getKey(),
            'changes' => ($before === [] && $after === []) ? null : array_filter(['before' => $before, 'after' => $after], fn ($v) => $v !== []),
        ]);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function diff(array $before, array $after): array
    {
        $b = [];
        $a = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if (json_encode($old) !== json_encode($new)) {
                $b[$key] = $old;
                $a[$key] = $new;
            }
        }

        return [$b, $a];
    }

    /** @return array<string, mixed> */
    public static function featureSnapshot(MapFeature $feature): array
    {
        return [
            'name' => $feature->name,
            'category' => $feature->category,
            'description' => $feature->description,
            'color' => $feature->color,
            'icon' => $feature->icon,
            'layerId' => $feature->layer_id !== null ? (int) $feature->layer_id : null,
            'groupId' => $feature->group_id !== null ? (int) $feature->group_id : null,
            'geometry' => $feature->geometry,
        ];
    }

    /** @return array<string, mixed> */
    public static function layerSnapshot(MapLayer $layer): array
    {
        return [
            'name' => $layer->name,
            'description' => $layer->description,
            'color' => $layer->color,
            'icon' => $layer->icon,
            'visible' => $layer->visible,
            'position' => $layer->position,
        ];
    }

    /** @return array<string, mixed> */
    public static function mapSnapshot(Map $map): array
    {
        return [
            'title' => $map->title,
            'description' => $map->description,
            'scope' => $map->scope,
            'groupId' => $map->group_id,
            'editScope' => $map->edit_scope,
            'editGroupId' => $map->edit_group_id,
            'centerLat' => $map->center_lat,
            'centerLng' => $map->center_lng,
            'zoom' => $map->zoom,
            'background' => $map->background,
            'pinMode' => $map->pin_mode,
            'pinSize' => $map->pin_size,
            'pinZoom' => $map->pin_zoom,
            'tileUrl' => $map->tile_url,
            'tileAttribution' => $map->tile_attribution,
        ];
    }
}
