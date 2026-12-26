import assert from "node:assert/strict";
import { test } from "node:test";
import { joinMapHashtags, mapTagOf, splitMapTags } from "./priv8-map-tags.ts";

test("#map:名前 becomes a map link, up to a space and without trailing punctuation", () => {
    assert.deepEqual(
        splitMapTags(
            "発電機は #map:発電機A。ほかは #map：センターキャンプ にある",
        ),
        [
            { type: "text", value: "発電機は " },
            { type: "map", value: "#map:発電機A", name: "発電機A" },
            { type: "text", value: "。ほかは " },
            {
                type: "map",
                value: "#map：センターキャンプ",
                name: "センターキャンプ",
            },
            { type: "text", value: " にある" },
        ],
    );
    assert.deepEqual(splitMapTags("＃ＭＡＰ:受付"), [
        { type: "map", value: "＃ＭＡＰ:受付", name: "受付" },
    ]);
});

test("only at the start or after a space, and not an empty name", () => {
    assert.deepEqual(splitMapTags("abc#map:x"), [
        { type: "text", value: "abc#map:x" },
    ]);
    assert.deepEqual(splitMapTags("#map: 受付"), [
        { type: "text", value: "#map: 受付" },
    ]);
    assert.deepEqual(splitMapTags("#map:。"), [
        { type: "text", value: "#map:。" },
    ]);
});

test("mapTagOf drops spaces from the name", () => {
    assert.equal(mapTagOf("センター キャンプ"), "#map:センターキャンプ");
});

test("an upstream #map hashtag followed by a colon turns back into text", () => {
    const joined = joinMapHashtags([
        { kind: "text", text: "ここ " },
        { kind: "hashtag", text: "#map", tag: "map" },
        { kind: "text", text: ":受付 です" },
        { kind: "hashtag", text: "#キャンプ", tag: "キャンプ" },
    ]);
    assert.deepEqual(joined, [
        { kind: "text", text: "ここ #map:受付 です" },
        { kind: "hashtag", text: "#キャンプ", tag: "キャンプ" },
    ]);
});
