<?php

namespace App\Features\Priv8Maps\Actions;

use App\Features\Priv8Maps\Map;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 未配置のグループ・メンバーを、まとめて地図に置く（「全部いまの地図に並べる」）。
 * 置けないもの（MapController::pinTargets が外したもの）と、もう置いてあるものは飛ばす。
 */
class ArrangePins
{
    public function __construct(private PlacePin $place) {}

    /**
     * @param  array<int, string>  $names  置いてよい相手の id → 名前
     * @param  list<array{id: int, lat: float, lng: float}>  $pins
     * @return list<array{id: int, lat: float, lng: float}>
     */
    public function __invoke(Map $map, string $kind, Member $by, array $names, array $pins): array
    {
        $model = PlacePin::model($kind);
        $placed = array_flip($model::query()->where('map_id', $map->id)->whereIn(PlacePin::column($kind), array_keys($names))->pluck(PlacePin::column($kind))->all());

        return DB::transaction(function () use ($map, $kind, $by, $names, $pins, $placed) {
            $done = [];
            foreach ($pins as $p) {
                if (! isset($names[$p['id']]) || isset($placed[$p['id']])) {
                    continue;
                }
                $placed[$p['id']] = true;
                $pin = ($this->place)($map, $kind, $p['id'], $names[$p['id']], $by, $p['lat'], $p['lng']);
                if ($pin !== null) {
                    $done[] = ['id' => $p['id'], 'lat' => (float) $pin->lat, 'lng' => (float) $pin->lng];
                }
            }

            return $done;
        });
    }
}
