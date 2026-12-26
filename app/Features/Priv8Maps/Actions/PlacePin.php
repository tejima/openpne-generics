<?php

namespace App\Features\Priv8Maps\Actions;

use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapGroupPin;
use App\Features\Priv8Maps\MapHistory;
use App\Features\Priv8Maps\MapMemberPin;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: グループ・メンバーのピンを地図に置く・動かす（lat・lng が null なら「未配置」に戻す）。
 * 履歴の対象は group／member。
 */
class PlacePin
{
    public const GROUP = 'group';

    public const MEMBER = 'member';

    public const KINDS = [self::GROUP, self::MEMBER];

    /** @return class-string<MapGroupPin|MapMemberPin> */
    public static function model(string $kind): string
    {
        return $kind === self::MEMBER ? MapMemberPin::class : MapGroupPin::class;
    }

    public static function column(string $kind): string
    {
        return $kind === self::MEMBER ? 'member_id' : 'group_id';
    }

    public function __invoke(Map $map, string $kind, int $targetId, string $name, Member $by, ?float $lat, ?float $lng): MapGroupPin|MapMemberPin|null
    {
        $model = self::model($kind);
        $column = self::column($kind);

        return DB::transaction(function () use ($map, $kind, $targetId, $name, $by, $lat, $lng, $model, $column) {
            $pin = $model::query()->where('map_id', $map->id)->where($column, $targetId)->lockForUpdate()->first();
            $before = $pin ? ['position' => [$pin->lng, $pin->lat]] : [];

            if ($lat === null || $lng === null) {
                if ($pin === null) {
                    return null;
                }
                $pin->delete();
                MapHistory::record($map, $kind, $targetId, $name, 'unplace', $by, $before);
                $map->touch();

                return null;
            }

            $position = [round($lng, 7), round($lat, 7)];
            $pin ??= new $model(['map_id' => $map->id, $column => $targetId]);
            $pin->fill(['lat' => $position[1], 'lng' => $position[0], 'placed_by' => $by->getKey()])->save();
            MapHistory::record($map, $kind, $targetId, $name, $before === [] ? 'place' : 'move', $by, $before, ['position' => $position]);
            $map->touch();

            return $pin;
        });
    }
}
