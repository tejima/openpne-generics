import assert from "node:assert/strict";
import { test } from "node:test";
import {
    freeSpots,
    featureColor,
    formatMeasure,
    geometryCenter,
    normalizeGeometry,
    toLatLng,
    toPosition,
    visibleFeatures,
} from "./geometry.ts";
import type { MapLayer } from "./types";
import { pinScale } from "./types.ts";

test("swaps between GeoJSON [lng, lat] and Leaflet [lat, lng], rounding to 7 places", () => {
    assert.deepEqual(
        toPosition(36.587203123456, 138.508869),
        [138.508869, 36.5872031],
    );
    assert.deepEqual(toLatLng([138.5, 36.5]), [36.5, 138.5]);
});

test("keeps one closed outer ring for a polygon and drops holes", () => {
    const g = normalizeGeometry("polygon", {
        type: "Polygon",
        coordinates: [
            [
                [1, 1],
                [2, 1],
                [2, 2],
                [1, 1],
            ],
            [
                [1.5, 1.2],
                [1.6, 1.2],
                [1.6, 1.3],
            ],
        ],
    });
    assert.deepEqual(g, {
        type: "Polygon",
        coordinates: [
            [
                [1, 1],
                [2, 1],
                [2, 2],
                [1, 1],
            ],
        ],
    });
});

test("refuses shapes that are too small or of the wrong kind", () => {
    assert.equal(
        normalizeGeometry("line", {
            type: "LineString",
            coordinates: [[1, 1]],
        }),
        null,
    );
    assert.equal(
        normalizeGeometry("polygon", {
            type: "Polygon",
            coordinates: [
                [
                    [1, 1],
                    [2, 2],
                    [1, 1],
                ],
            ],
        }),
        null,
    );
    assert.equal(
        normalizeGeometry("point", {
            type: "LineString",
            coordinates: [
                [1, 1],
                [2, 2],
            ],
        }),
        null,
    );
});

test("centres on the middle of the bounds", () => {
    assert.deepEqual(
        geometryCenter({
            type: "LineString",
            coordinates: [
                [138, 36],
                [139, 37],
            ],
        }),
        [36.5, 138.5],
    );
});

test("falls back to the layer colour, then grey", () => {
    const layers = new Map<number, MapLayer>([
        [
            1,
            {
                id: 1,
                name: "設備",
                description: "",
                color: "#d97706",
                icon: "⚡",
                visible: true,
                position: 0,
            },
        ],
    ]);
    assert.equal(
        featureColor({ color: "#000000", layerId: 1 }, layers),
        "#000000",
    );
    assert.equal(featureColor({ color: "", layerId: 1 }, layers), "#d97706");
    assert.equal(featureColor({ color: "", layerId: null }, layers), "#475569");
});

test("hides the features of hidden layers, with 0 for no layer", () => {
    const fs = [{ layerId: 1 }, { layerId: null }, { layerId: 2 }];
    assert.deepEqual(visibleFeatures(fs, new Set([0, 2])), [{ layerId: 1 }]);
});

test("measures a line in metres and a polygon in square metres", () => {
    // 緯度 1/1000 度 ≒ 111 m
    assert.equal(
        formatMeasure({
            type: "LineString",
            coordinates: [
                [138.5, 36.5],
                [138.5, 36.501],
            ],
        }),
        "長さ 約 111 m",
    );
    const area = formatMeasure({
        type: "Polygon",
        coordinates: [
            [
                [138.5, 36.5],
                [138.501, 36.5],
                [138.501, 36.501],
                [138.5, 36.501],
                [138.5, 36.5],
            ],
        ],
    });
    assert.match(area ?? "", /^広さ 約 99\d\d ㎡$/);
    assert.equal(formatMeasure({ type: "Point", coordinates: [1, 2] }), null);
});

test("freeSpots fills free cells left to right, then down, skipping what is already placed", () => {
    const view = { width: 1000, height: 600 };
    const cell = { w: 100, h: 80 };
    assert.deepEqual(freeSpots(0, view, [], cell), { spots: [], overflow: false });
    const plain = freeSpots(3, view, [], cell);
    assert.deepEqual(plain.spots, [
        { x: 150, y: 90 },
        { x: 250, y: 90 },
        { x: 350, y: 90 },
    ]);
    assert.equal(plain.overflow, false);
    // 2つ目のマスの近くに置いてあるものがあれば、そこを飛ばす
    const avoided = freeSpots(3, view, [{ x: 260, y: 100 }], cell);
    assert.deepEqual(avoided.spots.map((p) => p.x), [150, 350, 450]);
    for (const p of avoided.spots) {
        assert.ok(Math.abs(p.x - 260) >= 90 || Math.abs(p.y - 100) >= 72);
    }
});

test("freeSpots keeps going below the view instead of overlapping", () => {
    const view = { width: 400, height: 300 };
    const cell = { w: 100, h: 80 };
    // 画面の中のマス（3列×3行）を全部ふさぐ
    const occupied = [];
    for (const x of [60, 160, 260]) {
        for (const y of [45, 125, 205]) {
            occupied.push({ x, y });
        }
    }
    const res = freeSpots(4, view, occupied, cell);
    assert.equal(res.spots.length, 4);
    assert.equal(res.overflow, true);
    assert.ok(res.spots.every((p) => p.y > 205));
    assert.equal(new Set(res.spots.map((p) => `${p.x},${p.y}`)).size, 4);
});

test("pinScale keeps a fixed size on screen, or grows and shrinks with the map", () => {
    const fixed = { mode: "screen", size: "large", zoom: null } as const;
    assert.equal(pinScale(fixed, 3, 0), 1.4);
    const map = { mode: "map", size: "medium", zoom: 2 } as const;
    assert.equal(pinScale(map, 2, 2), 1);
    assert.equal(pinScale(map, 3, 2), 2);
    assert.equal(pinScale(map, 1, 2), 0.5);
    // 小さすぎ・大きすぎにはしない
    assert.equal(pinScale(map, -10, 2), 0.1);
    assert.equal(pinScale({ ...fixed, size: "xxxsmall" }, 3, 0), 0.25);
    assert.equal(pinScale(map, 12, 2), 6);
    assert.equal(pinScale({ ...map, size: "xlarge" }, 2.5, 2), 2.83);
});
