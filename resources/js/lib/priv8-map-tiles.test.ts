import assert from "node:assert/strict";
import { test } from "node:test";
import { tileOf, tileUrl } from "./priv8-map-tiles.ts";

test("tileOf finds the tile of a point and where the point sits in the 3x3 block", () => {
    const t = tileOf(36.587203, 138.508869, 17);
    assert.equal(t.tx, 115965);
    assert.equal(t.ty, 51204);
    // 3x3 の真ん中のタイルの中（256〜512px）
    assert.ok(t.px >= 256 && t.px < 512);
    assert.ok(t.py >= 256 && t.py < 512);
});

test("tileUrl fills the template and picks one subdomain", () => {
    assert.equal(
        tileUrl("https://{s}.tile.example/{z}/{x}/{y}{r}.png", 17, 1, 2),
        "https://a.tile.example/17/1/2.png",
    );
    assert.equal(
        tileUrl("https://tile.openstreetmap.org/{z}/{x}/{y}.png", 3, 4, 5),
        "https://tile.openstreetmap.org/3/4/5.png",
    );
});
