/**
 * priv8: 本文の `#map:名前`（`＃map：名前` も）を、マップの上のその場所へのリンクにする（2026-12-09、仮の記法）。
 * 名前は空白・句読点・かっこまでの一続き（末尾の . ! ? も含めない）。名前の空白は書けないので、探すときは空白を無視して比べる
 * （App\Features\Priv8Maps\MapTagResolver）。
 */

export type MapTagSegment =
    | { type: "text"; value: string }
    | { type: "map"; value: string; name: string };

/** 書いたときの形。行頭か空白の後の `#map:`、そのあと名前 */
const PATTERN =
    /(^|\s)([#＃][mMｍＭ][aAａＡ][pPｐＰ][:：])([^\s#＃、。，,！!？?「」『』（）()［］[\]【】<>＜＞]+)/gu;

/** 名前の末尾に付いた句読点・閉じかっこは文の一部として残す */
const TRAILING = /[.．…]+$/u;

export function splitMapTags(text: string): MapTagSegment[] {
    const out: MapTagSegment[] = [];
    let cursor = 0;
    for (const m of text.matchAll(PATTERN)) {
        const lead = m[1] ?? "";
        const marker = m[2] ?? "";
        const raw = m[3] ?? "";
        const name = raw.replace(TRAILING, "");
        if (name === "") {
            continue;
        }
        const start = (m.index ?? 0) + lead.length;
        out.push({ type: "text", value: text.slice(cursor, start) });
        out.push({ type: "map", value: marker + name, name });
        cursor = start + marker.length + name.length;
    }
    out.push({ type: "text", value: text.slice(cursor) });
    return out.filter((s) => s.type === "map" || s.value !== "");
}

export function hasMapTag(text: string): boolean {
    PATTERN.lastIndex = 0;
    const found = PATTERN.test(text);
    PATTERN.lastIndex = 0;
    return found;
}

/** そのピンを SNS で書くときの形（名前の空白は外す） */
export function mapTagOf(name: string): string {
    return `#map:${name.replace(/\s+/gu, "")}`;
}

export function mapTagHref(name: string): string {
    return `/map/go?name=${encodeURIComponent(name)}`;
}

/**
 * 上流のハッシュタグ（タイムライン・グループのトーク）は `#map` までをタグにしてしまうので、
 * `#map` のタグのすぐ後が `:` なら、タグをやめて文字に戻す（あとで splitMapTags がリンクにする）。
 */
export function joinMapHashtags<
    T extends { kind: string; text: string; tag?: string },
>(segments: T[]): (T | { kind: "text"; text: string })[] {
    const out: (T | { kind: "text"; text: string })[] = [];
    for (let i = 0; i < segments.length; i++) {
        const s = segments[i]!;
        const next = segments[i + 1];
        if (
            s.kind === "hashtag" &&
            s.tag === "map" &&
            next?.kind === "text" &&
            /^[:：]/u.test(next.text)
        ) {
            const prev = out[out.length - 1];
            const text = s.text + next.text;
            if (prev && prev.kind === "text") {
                out[out.length - 1] = { kind: "text", text: prev.text + text };
            } else {
                out.push({ kind: "text", text });
            }
            i++;
            continue;
        }
        out.push(s);
    }
    return out;
}
