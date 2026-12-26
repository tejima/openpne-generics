<?php

namespace App\Features\Priv8Maps;

use App\Features\Priv8Maps\Actions\PlacePin;
use App\Models\Member;
use App\Support\Feature;

/**
 * priv8: グループ・メンバーのページに出す「マップの上の場所」（map-sns-where-card、2026-12-09）。
 * 見る人が見られるマップのうち、そのグループ・メンバーが置かれているもの（新しい順）と、
 * 置かれていなければ置きに行く先（見られる一番新しいマップ）。小さな地図の窓のために、
 * 窓は MapWindow。
 */
class MapPlaces
{
    /** ページに出すマップの数の上限 */
    private const LIMIT = 3;

    /** @return array<string, mixed>|null マップが切られている・見られるマップが無いときは null */
    public static function for(Member $viewer, string $kind, int $id): ?array
    {
        if (! config('priv8.maps') || ($kind === PlacePin::GROUP && ! Feature::Group->enabled())) {
            return null;
        }
        $maps = MapAccess::visible($viewer)->orderByDesc('updated_at')->orderByDesc('id')->get();
        if ($maps->isEmpty()) {
            return null;
        }
        $model = PlacePin::model($kind);
        $pins = $model::query()->whereIn('map_id', $maps->pluck('id'))->where(PlacePin::column($kind), $id)->get()->keyBy('map_id');
        $key = "{$kind}:{$id}";

        $places = $maps->filter(fn (Map $m) => $pins->has($m->id))->take(self::LIMIT)->map(function (Map $m) use ($pins, $key) {
            $pin = $pins->get($m->id);

            return [
                'mapId' => (int) $m->id,
                'title' => $m->title,
                'href' => "/map/{$m->id}?".http_build_query(['pin' => $key]),
            ] + MapWindow::at($m, (float) $pin->lat, (float) $pin->lng);
        })->values()->all();

        $canPlace = MapAccess::canEdit($viewer, $maps->first())
            || ($kind === PlacePin::GROUP ? MapAccess::inGroup($viewer, $id) : (int) $viewer->getKey() === $id);

        return [
            'places' => $places,
            'more' => max(0, $maps->filter(fn (Map $m) => $pins->has($m->id))->count() - self::LIMIT),
            // 置かれていないとき、置きに行く先（そこで「地図に置く」ができる）
            'placeHref' => $places === [] && $canPlace ? "/map/{$maps->first()->id}?".http_build_query(['pin' => $key]) : null,
        ];
    }
}
