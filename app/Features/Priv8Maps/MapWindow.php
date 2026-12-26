<?php

namespace App\Features\Priv8Maps;

/**
 * priv8: マップの一点のまわりを見せる小さな窓（グループ・メンバーのページの「マップの上の場所」、本文に貼ったリンクのカード）。
 * 画像のマップは画像の上の位置（割合）、地図のマップはタイルの URL のひな形とクレジットを渡す。
 */
final class MapWindow
{
    /** @return array<string, mixed> */
    public static function at(Map $map, float $lat, float $lng): array
    {
        $window = ['lat' => $lat, 'lng' => $lng];
        $bg = $map->background === Map::BACKGROUND_IMAGE ? MapImages::background($map) : null;
        if ($bg !== null && $bg->width > 0 && $bg->height > 0) {
            // 画像の上の座標（長い辺が 100、[緯度, 経度] = [-y, x]）を、画像の幅・高さに対する割合に
            $s = 100 / max($bg->width, $bg->height);

            return $window + ['image' => [
                'url' => MapImages::backgroundUrl($map, $bg),
                'x' => round($lng / ($bg->width * $s) * 100, 3),
                'y' => round(-$lat / ($bg->height * $s) * 100, 3),
                'aspect' => round($bg->width / $bg->height, 4),
            ]];
        }

        return $window + ['tiles' => [
            'url' => $map->tileUrl(),
            'attribution' => html_entity_decode(strip_tags($map->tileAttribution()), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        ]];
    }

    /**
     * オブジェクトの形の真ん中（囲む四角の中心）。[緯度, 経度]
     *
     * @param  array<string, mixed>  $geometry
     * @return array{0: float, 1: float}|null
     */
    public static function centerOf(array $geometry): ?array
    {
        $points = [];
        $walk = function (mixed $c) use (&$walk, &$points): void {
            if (is_array($c) && count($c) >= 2 && is_numeric($c[0] ?? null) && is_numeric($c[1] ?? null)) {
                $points[] = [(float) $c[0], (float) $c[1]];
            } elseif (is_array($c)) {
                foreach ($c as $inner) {
                    $walk($inner);
                }
            }
        };
        $walk($geometry['coordinates'] ?? null);
        if ($points === []) {
            return null;
        }
        $lngs = array_column($points, 0);
        $lats = array_column($points, 1);

        return [(min($lats) + max($lats)) / 2, (min($lngs) + max($lngs)) / 2];
    }
}
