import assert from "node:assert/strict";
import { test } from "node:test";
import { listNotes } from "./note-list.ts";
import type { MapNote } from "./types.ts";

const note = (
    id: number,
    createdAt: string,
    replies: number,
    resolvedAt: string | null = null,
) =>
    ({
        id,
        createdAt,
        resolvedAt,
        replies: Array.from({ length: replies }, (_, i) => ({ id: i })),
    }) as MapNote;

const notes = [
    note(1, "2026-12-01T10:00:00+09:00", 3),
    note(2, "2026-12-03T10:00:00+09:00", 0),
    note(3, "2026-12-02T10:00:00+09:00", 3),
    note(4, "2026-12-04T10:00:00+09:00", 9, "2026-12-05T10:00:00+09:00"),
];
const ids = (list: MapNote[]) => list.map((n) => n.id);

test("まだの付箋だけを新しい順に並べる", () => {
    assert.deepEqual(ids(listNotes(notes, "open", "new")), [2, 3, 1]);
});

test("返信の多い順。同じ数なら新しい順", () => {
    assert.deepEqual(ids(listNotes(notes, "open", "replies")), [3, 1, 2]);
});

test("解決した付箋は分けて出し、元の並びは変えない", () => {
    assert.deepEqual(ids(listNotes(notes, "resolved", "new")), [4]);
    assert.deepEqual(ids(notes), [1, 2, 3, 4]);
});
