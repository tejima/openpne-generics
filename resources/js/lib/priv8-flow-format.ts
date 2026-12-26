/**
 * priv8: Flow の本文の書式（Discord と同じ書き方。priv8-flow-format、2026-12-23）。
 * 保存は打った字のまま。/flow の表示のときだけ、ここで組み立てた木を書式にする（上流のトークの画面では字のまま）。
 *
 * - `**太字**`・`*斜体*`・`~~取消~~`・`||スポイラー||`（中にさらに書式を書ける）
 * - `` `コード` ``（中は字のまま）、```` ```コードブロック``` ````（複数行、最初の行の言語名は落とす）
 * - 行頭の `> ` は引用（続く行はまとめる）
 * - `\*` のように `\` を前に付けると記号のまま
 *
 * 位置はすべて「文字（コードポイント）」で数える。@メンションの位置（offset・length）と同じ数え方。
 * @メンションと URL の範囲は書式の記号として読まない（名前や URL の中の `*` で崩れない）。
 * 字の部分は位置（from・to）だけを持ち、描くときにメンション・URL・#グループと一緒に切り出す。
 */

export type FlowInline =
    | { t: 'text'; from: number; to: number }
    | { t: 'bold' | 'italic' | 'strike' | 'spoiler'; children: FlowInline[] }
    | { t: 'code'; text: string };

export type FlowBlock =
    | { t: 'para'; children: FlowInline[] }
    | { t: 'quote'; children: FlowInline[] }
    | { t: 'codeblock'; text: string };

type Range = [number, number];

const URL_RE = /https?:\/\/[^\s<>]+/g;

/** 書式の記号として読まない範囲（@メンションと URL）。文字（コードポイント）の位置で返す */
function protectedRanges(chars: string[], mentions: { offset: number; length: number }[]): Range[] {
    const out: Range[] = mentions.map((m) => [m.offset, m.offset + m.length]);
    const text = chars.join('');
    for (const match of text.matchAll(URL_RE)) {
        // matchAll の位置は UTF-16 なので、文字の位置に直す
        const from = [...text.slice(0, match.index)].length;
        out.push([from, from + [...match[0]].length]);
    }
    return out.sort((a, b) => a[0] - b[0]);
}

const MARKERS: { mark: string; t: 'bold' | 'strike' | 'spoiler' | 'italic' | 'code' }[] = [
    { mark: '`', t: 'code' },
    { mark: '||', t: 'spoiler' },
    { mark: '**', t: 'bold' },
    { mark: '~~', t: 'strike' },
    { mark: '*', t: 'italic' },
];
const ESCAPABLE = new Set(['*', '~', '`', '|', '>', '\\']);

export function parseFlowFormat(body: string, mentions: { offset: number; length: number }[] = []): FlowBlock[] {
    const chars = [...body];
    const guard = protectedRanges(chars, mentions);
    const inGuard = (i: number) => guard.some(([a, b]) => i >= a && i < b);
    const at = (i: number, mark: string) => {
        for (let k = 0; k < mark.length; k++) if (chars[i + k] !== mark[k]) return false;
        return true;
    };
    const isSpace = (c: string | undefined) => c === undefined || /\s/u.test(c);

    /** from 以降で、閉じの記号の位置を探す（守る範囲は飛ばす）。見つからなければ -1 */
    const findClose = (mark: string, from: number, to: number): number => {
        for (let i = from; i + mark.length <= to; i++) {
            if (inGuard(i)) continue;
            if (chars[i] === '\\' && mark !== '`') {
                i++;
                continue;
            }
            if (!at(i, mark)) continue;
            if (mark === '*') {
                // 斜体の閉じは、太字の ** の一部でない * （ただし *** の終わりは斜体の閉じに使う）
                if (chars[i + 1] === '*' && chars[i + 2] !== '*') {
                    i++;
                    continue;
                }
            } else if (mark === '**' || mark === '~~' || mark === '||') {
                // 記号が3つ以上続くときは、最後の2つを閉じにする（***太字斜体*** の内側に * を残す）
                let end = i + mark.length;
                while (end < to && chars[end] === mark[0]) end++;
                return end - mark.length;
            }
            return i;
        }
        return -1;
    };

    const inline = (from: number, to: number): FlowInline[] => {
        const out: FlowInline[] = [];
        let textFrom = from;
        const flush = (until: number) => {
            if (until > textFrom) out.push({ t: 'text', from: textFrom, to: until });
        };
        let i = from;
        while (i < to) {
            if (inGuard(i)) {
                i++;
                continue;
            }
            const c = chars[i];
            if (c === '\\' && i + 1 < to && ESCAPABLE.has(chars[i + 1]!)) {
                flush(i);
                textFrom = i + 1;
                i += 2;
                continue;
            }
            let matched = false;
            for (const { mark, t } of MARKERS) {
                if (!at(i, mark)) continue;
                if (mark === '*' && chars[i + 1] === '*') continue;
                const start = i + mark.length;
                if (t !== 'code' && isSpace(chars[start])) continue;
                const close = findClose(mark, start + 1, to);
                if (close < 0) continue;
                if (t !== 'code' && isSpace(chars[close - 1])) continue;
                flush(i);
                out.push(t === 'code' ? { t, text: chars.slice(start, close).join('') } : { t, children: inline(start, close) });
                i = close + mark.length;
                textFrom = i;
                matched = true;
                break;
            }
            if (!matched) i++;
        }
        flush(to);
        return out;
    };

    const blocks: FlowBlock[] = [];
    const lineEnd = (i: number) => {
        let e = i;
        while (e < chars.length && chars[e] !== '\n') e++;
        return e;
    };
    let paraFrom = 0;
    const flushPara = (until: number) => {
        // 書式の区切り（引用・コードブロック）の前後の改行は、段落に残さない
        let a = paraFrom;
        let b = until;
        while (b > a && chars[b - 1] === '\n') b--;
        while (a < b && chars[a] === '\n') a++;
        if (b > a) blocks.push({ t: 'para', children: inline(a, b) });
    };
    let i = 0;
    while (i < chars.length) {
        const lineStart = i === 0 || chars[i - 1] === '\n';
        if (lineStart && at(i, '```') && !inGuard(i)) {
            // ``` から次の ``` まで（なければ書式にしない）
            const close = (() => {
                for (let k = i + 3; k + 3 <= chars.length; k++) if (at(k, '```')) return k;
                return -1;
            })();
            if (close > i + 3) {
                flushPara(i);
                let start = i + 3;
                const firstLineEnd = lineEnd(start);
                // 最初の行が言語名だけ（```js など）なら落とす
                if (firstLineEnd < close && /^[\w+-]*$/.test(chars.slice(start, firstLineEnd).join(''))) start = firstLineEnd + 1;
                let end = close;
                if (chars[end - 1] === '\n') end--;
                blocks.push({ t: 'codeblock', text: chars.slice(start, end).join('') });
                i = close + 3;
                if (chars[i] === '\n') i++;
                paraFrom = i;
                continue;
            }
        }
        if (lineStart && at(i, '> ') && !inGuard(i)) {
            flushPara(i);
            const children: FlowInline[] = [];
            let k = i;
            while (k < chars.length && at(k, '> ')) {
                const e = lineEnd(k);
                if (children.length > 0) children.push({ t: 'text', from: k - 1, to: k });
                children.push(...inline(k + 2, e));
                k = e < chars.length ? e + 1 : e;
            }
            blocks.push({ t: 'quote', children });
            i = k;
            paraFrom = i;
            continue;
        }
        const e = lineEnd(i);
        i = e < chars.length ? e + 1 : e;
    }
    flushPara(chars.length);
    return blocks;
}

/** 本文に書式の記号が一つも無ければ、組み立てずにそのまま描けばよい */
export function hasFlowFormat(body: string): boolean {
    return /[*~`|\\]|^> /m.test(body);
}
