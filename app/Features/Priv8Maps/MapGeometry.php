<?php

namespace App\Features\Priv8Maps;

use Illuminate\Validation\ValidationException;

/**
 * priv8: オブジェクトの形を、表示のライブラリに依らない GeoJSON の geometry に揃える。
 * 座標は [経度, 緯度]（GeoJSON の決まり）で、小数 7 桁（約 1cm）に丸める。
 *
 * - point:   {"type": "Point", "coordinates": [lng, lat]}
 * - line:    {"type": "LineString", "coordinates": [[lng, lat], ...]}（2 点以上）
 * - polygon: {"type": "Polygon", "coordinates": [[[lng, lat], ..., 最初と同じ点]]}（外周だけ、3 点以上）
 */
final class MapGeometry
{
    public const MAX_POINTS = 5000;

    public const TYPES = [
        MapFeature::KIND_POINT => 'Point',
        MapFeature::KIND_LINE => 'LineString',
        MapFeature::KIND_POLYGON => 'Polygon',
    ];

    /** @return array{type: string, coordinates: mixed} */
    public static function normalize(string $kind, mixed $geometry): array
    {
        if (! is_array($geometry) || ! isset(self::TYPES[$kind]) || ($geometry['type'] ?? null) !== self::TYPES[$kind]) {
            self::fail('形の種類が合っていません');
        }
        $coordinates = $geometry['coordinates'] ?? null;

        return match ($kind) {
            MapFeature::KIND_POINT => ['type' => 'Point', 'coordinates' => self::position($coordinates)],
            MapFeature::KIND_LINE => ['type' => 'LineString', 'coordinates' => self::line($coordinates)],
            default => ['type' => 'Polygon', 'coordinates' => [self::ring(is_array($coordinates) ? ($coordinates[0] ?? null) : null)]],
        };
    }

    /** @return array{0: float, 1: float} */
    private static function position(mixed $value): array
    {
        if (! is_array($value) || count($value) < 2 || ! is_numeric($value[0] ?? null) || ! is_numeric($value[1] ?? null)) {
            self::fail('座標が正しくありません');
        }
        $lng = (float) $value[0];
        $lat = (float) $value[1];
        if (! is_finite($lng) || ! is_finite($lat) || $lng < -180 || $lng > 180 || $lat < -90 || $lat > 90) {
            self::fail('座標が地球の範囲を出ています');
        }

        return [round($lng, 7), round($lat, 7)];
    }

    /** @return list<array{0: float, 1: float}> */
    private static function positions(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > self::MAX_POINTS) {
            self::fail('座標の並びが正しくありません');
        }
        $out = [];
        foreach ($value as $point) {
            $p = self::position($point);
            // 続けて同じ点は一つにまとめる（ダブルクリックで同じ点が二度入ることがある）
            if ($out !== [] && $out[count($out) - 1] === $p) {
                continue;
            }
            $out[] = $p;
        }

        return $out;
    }

    /** @return list<array{0: float, 1: float}> */
    private static function line(mixed $value): array
    {
        $points = self::positions($value);
        if (count($points) < 2) {
            self::fail('線には 2 点以上が要ります');
        }

        return $points;
    }

    /** @return list<array{0: float, 1: float}> */
    private static function ring(mixed $value): array
    {
        $points = self::positions($value);
        if (count($points) > 1 && $points[0] === $points[count($points) - 1]) {
            array_pop($points);
        }
        if (count(array_unique(array_map(fn (array $p) => $p[0].','.$p[1], $points))) < 3) {
            self::fail('面には 3 点以上が要ります');
        }
        $points[] = $points[0];

        return $points;
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['geometry' => $message]);
    }
}
