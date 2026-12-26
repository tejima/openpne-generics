import type { MapNote } from "./types";

export type NoteTab = "open" | "resolved";
export type NoteSort = "new" | "replies";

/** 付箋の一覧（map-note-list）: まだ／解決済みで分け、新しい順か返信の多い順（同じ数なら新しい順）に並べる */
export function listNotes(
    notes: readonly MapNote[],
    tab: NoteTab,
    sort: NoteSort,
): MapNote[] {
    // 日時の文字列は時差の書き方が揃っているとは限らないので、時刻にして比べる
    const time = (n: MapNote) => (n.createdAt ? Date.parse(n.createdAt) : 0);
    return notes
        .filter((n) => (n.resolvedAt !== null) === (tab === "resolved"))
        .sort(
            (a, b) =>
                (sort === "replies" ? b.replies.length - a.replies.length : 0) ||
                time(b) - time(a) ||
                b.id - a.id,
        );
}
