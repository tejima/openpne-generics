import assert from "node:assert/strict";
import { test } from "node:test";
import { mapLinkKey, mapLinkOf } from "./priv8-map-links.ts";

const origin = "https://sns.example";

test("mapLinkOf reads a map, a feature and a pin on our own site", () => {
    assert.deepEqual(mapLinkOf("https://sns.example/map/3", origin), {
        mapId: 3,
        featureId: null,
        pin: null,
        noteId: null,
    });
    assert.deepEqual(mapLinkOf("https://sns.example/map/3?f=12", origin), {
        mapId: 3,
        featureId: 12,
        pin: null,
        noteId: null,
    });
    assert.deepEqual(
        mapLinkOf("https://sns.example/map/3?pin=group%3A5", origin),
        { mapId: 3, featureId: null, pin: "group:5", noteId: null },
    );
    assert.deepEqual(mapLinkOf("/map/3?pin=member:7", origin), {
        mapId: 3,
        featureId: null,
        pin: "member:7",
        noteId: null,
    });
});

test("mapLinkOf reads a sticky note, which is not the map itself", () => {
    const note = mapLinkOf("https://sns.example/map/3?note=8", origin);
    assert.deepEqual(note, { mapId: 3, featureId: null, pin: null, noteId: 8 });
    assert.notEqual(
        note && mapLinkKey(note),
        mapLinkKey({ mapId: 3, featureId: null, pin: null, noteId: null }),
    );
});

test("mapLinkOf leaves other links alone", () => {
    assert.equal(mapLinkOf("https://other.example/map/3", origin), null);
    assert.equal(mapLinkOf("https://sns.example/map", origin), null);
    assert.equal(mapLinkOf("https://sns.example/map/3/history", origin), null);
    assert.equal(mapLinkOf("https://sns.example/map/go?name=x", origin), null);
    assert.equal(mapLinkOf("https://sns.example/map/3#x", origin), null);
    // 読めない pin は地図のリンクとして扱う
    assert.deepEqual(mapLinkOf("https://sns.example/map/3?pin=evil", origin), {
        mapId: 3,
        featureId: null,
        pin: null,
        noteId: null,
    });
});

test("mapLinkKey tells links apart", () => {
    assert.notEqual(
        mapLinkKey({ mapId: 1, featureId: 2, pin: null, noteId: null }),
        mapLinkKey({ mapId: 1, featureId: null, pin: null, noteId: null }),
    );
});
