import type {
    FeatureKind,
    Geometry,
    MapFeature,
    MapLayer,
    Position,
} from "./types";
import { FALLBACK_COLOR } from "./types.ts";

/**
 * priv8: マップの形の計算。保存する形は GeoJSON（[経度, 緯度]）で、Leaflet の [緯度, 経度] とは
 * ここで行き来する（表示のライブラリを変えても保存の形は変えない）。
 */

export type LatLng = [number, number];

export function toLatLng(p: Position): LatLng {
    return [p[1], p[0]];
}

export function toPosition(lat: number, lng: number): Position {
    return [round7(lng), round7(lat)];
}

function round7(n: number): number {
    return Math.round(n * 1e7) / 1e7;
}

export function geometryKind(geometry: Geometry): FeatureKind {
    return geometry.type === "Point"
        ? "point"
        : geometry.type === "LineString"
          ? "line"
          : "polygon";
}

/** Leaflet の toGeoJSON() の geometry を、保存する形に揃える（Polygon の外周だけ、閉じた輪）。 */
export function normalizeGeometry(
    kind: FeatureKind,
    raw: { type: string; coordinates: unknown },
): Geometry | null {
    const pos = (v: unknown): Position | null =>
        Array.isArray(v) && typeof v[0] === "number" && typeof v[1] === "number"
            ? [round7(v[0]), round7(v[1])]
            : null;
    const list = (v: unknown): Position[] =>
        Array.isArray(v)
            ? v.map(pos).filter((p): p is Position => p !== null)
            : [];

    if (kind === "point" && raw.type === "Point") {
        const p = pos(raw.coordinates);
        return p ? { type: "Point", coordinates: p } : null;
    }
    if (kind === "line" && raw.type === "LineString") {
        const points = list(raw.coordinates);
        return points.length >= 2
            ? { type: "LineString", coordinates: points }
            : null;
    }
    if (
        kind === "polygon" &&
        raw.type === "Polygon" &&
        Array.isArray(raw.coordinates)
    ) {
        const ring = list(raw.coordinates[0]);
        const first = ring[0];
        const last = ring[ring.length - 1];
        if (ring.length > 1 && first && last && samePosition(first, last)) {
            ring.pop();
        }
        if (ring.length < 3 || !first) {
            return null;
        }
        return { type: "Polygon", coordinates: [[...ring, first]] };
    }
    return null;
}

function samePosition(a: Position, b: Position): boolean {
    return a[0] === b[0] && a[1] === b[1];
}

/** 詳細や一覧から飛ぶときの中心（ピンはその点、線・面は頂点の範囲の真ん中）。 */
export function geometryCenter(geometry: Geometry): LatLng {
    const b = geometryBounds(geometry);
    return [(b[0][0] + b[1][0]) / 2, (b[0][1] + b[1][1]) / 2];
}

/** [[南, 西], [北, 東]] */
export function geometryBounds(geometry: Geometry): [LatLng, LatLng] {
    const points: Position[] =
        geometry.type === "Point"
            ? [geometry.coordinates]
            : geometry.type === "LineString"
              ? geometry.coordinates
              : (geometry.coordinates[0] ?? []);
    let south = Infinity;
    let west = Infinity;
    let north = -Infinity;
    let east = -Infinity;
    for (const [lng, lat] of points) {
        south = Math.min(south, lat);
        north = Math.max(north, lat);
        west = Math.min(west, lng);
        east = Math.max(east, lng);
    }
    return [
        [south, west],
        [north, east],
    ];
}

/** オブジェクトの色。自分の色が無ければレイヤーの色。 */
export function featureColor(
    feature: Pick<MapFeature, "color" | "layerId">,
    layers: Map<number, MapLayer>,
): string {
    if (feature.color) {
        return feature.color;
    }
    const layer =
        feature.layerId !== null ? layers.get(feature.layerId) : undefined;
    return layer?.color ?? FALLBACK_COLOR;
}

export function featureIcon(
    feature: Pick<MapFeature, "icon" | "layerId"> & {
        group?: MapFeature["group"];
    },
    layers: Map<number, MapLayer>,
): string {
    if (feature.icon) {
        return feature.icon;
    }
    const layer =
        feature.layerId !== null ? layers.get(feature.layerId) : undefined;
    // priv8: 場所にもレイヤーにもアイコンが無ければ、グループのアイコンの絵文字
    return layer?.icon || feature.group?.emoji || "";
}

/** レイヤーの表示の切り替えで出すオブジェクト。レイヤーなし（0）も一つの切り替えとして扱う。 */
export function visibleFeatures<T extends Pick<MapFeature, "layerId">>(
    features: T[],
    hidden: ReadonlySet<number>,
): T[] {
    return features.filter((f) => !hidden.has(f.layerId ?? 0));
}

/** 線の長さ（m）と面の広さ（㎡）。詳細に出す目安（球面の近似）。 */
export function measure(geometry: Geometry): {
    length?: number;
    area?: number;
} {
    const R = 6371008.8;
    const rad = (d: number) => (d * Math.PI) / 180;
    const dist = (a: Position, b: Position) => {
        const dLat = rad(b[1] - a[1]);
        const dLng = rad(b[0] - a[0]);
        const h =
            Math.sin(dLat / 2) ** 2 +
            Math.cos(rad(a[1])) * Math.cos(rad(b[1])) * Math.sin(dLng / 2) ** 2;
        return 2 * R * Math.asin(Math.min(1, Math.sqrt(h)));
    };
    if (geometry.type === "LineString") {
        let length = 0;
        const points = geometry.coordinates;
        for (let i = 1; i < points.length; i++) {
            const a = points[i - 1];
            const b = points[i];
            if (a && b) {
                length += dist(a, b);
            }
        }
        return { length };
    }
    if (geometry.type === "Polygon") {
        const ring = geometry.coordinates[0] ?? [];
        let sum = 0;
        for (let i = 0; i < ring.length - 1; i++) {
            const a = ring[i];
            const b = ring[i + 1];
            if (a && b) {
                sum +=
                    rad(b[0] - a[0]) *
                    (2 + Math.sin(rad(a[1])) + Math.sin(rad(b[1])));
            }
        }
        return { area: Math.abs((sum * R * R) / 2) };
    }
    return {};
}

export function formatMeasure(geometry: Geometry): string | null {
    const m = measure(geometry);
    if (m.length !== undefined) {
        return m.length >= 1000
            ? `長さ 約 ${(m.length / 1000).toFixed(2)} km`
            : `長さ 約 ${Math.round(m.length)} m`;
    }
    if (m.area !== undefined) {
        return m.area >= 10000
            ? `広さ 約 ${(m.area / 10000).toFixed(2)} ha`
            : `広さ 約 ${Math.round(m.area)} ㎡`;
    }
    return null;
}

/**
 * 「全部並べる」の位置（画面の点、map-arrange-polish）。見ている画面（width×height）の内側（端から 15%）に
 * cell の間隔の格子を作り、置いてあるもの（occupied）から横・縦ともに cell の 9 割より近いマスを外して、
 * 空いているマスに左上から右へ、行ごとに下へ n 個。画面の中で足りなければ、下へ行を足して続ける（overflow）。
 */
export function freeSpots(
    n: number,
    view: { width: number; height: number },
    occupied: { x: number; y: number }[],
    cell: { w: number; h: number },
): { spots: { x: number; y: number }[]; overflow: boolean } {
    const spots: { x: number; y: number }[] = [];
    if (n <= 0) {
        return { spots, overflow: false };
    }
    const left = Math.max(view.width * 0.15, cell.w / 2);
    const top = Math.max(view.height * 0.15, cell.h / 2);
    const right = Math.max(left, view.width - left);
    const bottom = Math.max(top, view.height - top);
    const cols = Math.max(1, Math.floor((right - left) / cell.w) + 1);
    const near = (x: number, y: number) =>
        occupied.some(
            (o) =>
                Math.abs(o.x - x) < cell.w * 0.9 &&
                Math.abs(o.y - y) < cell.h * 0.9,
        );
    let overflow = false;
    for (let r = 0; spots.length < n; r++) {
        const y = top + r * cell.h;
        for (let c = 0; c < cols && spots.length < n; c++) {
            const x = left + c * cell.w;
            if (!near(x, y)) {
                spots.push({ x, y });
                if (y > bottom) {
                    overflow = true;
                }
            }
        }
    }
    return { spots, overflow };
}
