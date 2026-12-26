/**
 * priv8: 見たまま編集（priv8-stock-visual-edit）の中身（ProseMirror の JSON）をウィキテキストに戻す。
 *
 * 触っていないかたまり（読み込んだときと同じ JSON）は、元のウィキテキストをそのまま使う。書き換えたかたまりだけを
 * ここで書き直すので、何も直さずに保存しても差分は出ず、直したところだけが差分になる。
 * DOM を使わない（node:test で確かめる）。
 */

export interface StockJsonMark {
    type: string;
    attrs?: Record<string, unknown>;
}

export interface StockJsonNode {
    type: string;
    attrs?: Record<string, unknown>;
    content?: StockJsonNode[];
    marks?: StockJsonMark[];
    text?: string;
}

export interface StockEditBlock {
    kind: 'text' | 'raw';
    src: string;
    html: string;
}

export interface StockEditSource {
    prefix: string;
    blocks: StockEditBlock[];
}

/** 見たまま編集の画像の大きさ（Wikipedia の thumb は 220px） */
export const STOCK_IMAGE_SIZES = { small: 150, thumb: 220, large: 400 } as const;
export type StockImageSize = keyof typeof STOCK_IMAGE_SIZES;
export type StockImageAlign = 'right' | 'left' | 'center';

/** 属性の値を文字にする（文字・数でなければ空） */
export function attrText(value: unknown): string {
    return typeof value === 'string' ? value : typeof value === 'number' ? String(value) : '';
}

function blockOf(node: StockJsonNode): number | null {
    const b = node.attrs?.block;
    return typeof b === 'number' ? b : typeof b === 'string' && b !== '' && !Number.isNaN(Number(b)) ? Number(b) : null;
}

/** かたまりごとの、読み込んだときの JSON（触ったかを見分ける） */
export function snapshotBlocks(doc: StockJsonNode): Map<number, string> {
    const runs = new Map<number, StockJsonNode[]>();
    for (const node of doc.content ?? []) {
        const b = blockOf(node);
        if (b === null) continue;
        runs.set(b, [...(runs.get(b) ?? []), node]);
    }
    return new Map([...runs].map(([b, nodes]) => [b, JSON.stringify(nodes)]));
}

/** 中身全体をウィキテキストにする */
export function serializeDoc(doc: StockJsonNode, source: StockEditSource, initial: Map<number, string>): string {
    const nodes = doc.content ?? [];
    let out = source.prefix;
    let prevType: string | null = null;

    const ensureBreak = (nextType: string) => {
        if (out === '' || out === source.prefix) return;
        if (!out.endsWith('\n')) out += '\n';
        // 段落が続くときは空の行を挟む（挟まないと1つの段落になる）
        if (nextType === 'paragraph' && prevType === 'paragraph' && !out.endsWith('\n\n')) out += '\n';
    };

    for (let i = 0; i < nodes.length; ) {
        const b = blockOf(nodes[i]!);
        let j = i + 1;
        while (b !== null && j < nodes.length && blockOf(nodes[j]!) === b) j++;
        const run = nodes.slice(i, j);
        const original = b !== null ? source.blocks[b] : undefined;

        if (original && initial.get(b as number) === JSON.stringify(run) && countBlock(nodes, b as number) === run.length) {
            ensureBreak(run[0]!.type);
            out += original.src;
            prevType = run[run.length - 1]!.type;
        } else {
            // 直した表は、触っていない行を元のソースのまま戻す（最初の中身の行と比べる。2026-12-23）
            const initialRun = b !== null && initial.has(b) ? (JSON.parse(initial.get(b)!) as StockJsonNode[]) : [];
            for (const [k, node] of run.entries()) {
                const text = node.type === 'table' ? serializeTable(node, initialRun[k]?.type === 'table' ? initialRun[k] : undefined, original?.src) : serializeNode(node);
                if (text === '') continue;
                ensureBreak(node.type);
                out += text;
                prevType = node.type;
            }
            // 書き直したかたまりは、元の後ろの空の行を残す（前後の差分を小さくする）
            if (original) {
                const trailing = /\n*$/.exec(original.src)?.[0] ?? '';
                if (trailing.length > 1 && out.endsWith('\n')) out += trailing.slice(1);
            }
        }
        i = j;
    }

    return out;
}

function countBlock(nodes: StockJsonNode[], b: number): number {
    return nodes.filter((n) => blockOf(n) === b).length;
}

/** 1つの上の階のノード */
export function serializeNode(node: StockJsonNode): string {
    switch (node.type) {
        case 'heading': {
            const level = Math.min(6, Math.max(1, Number(node.attrs?.level ?? 2)));
            const eq = '='.repeat(level);
            const text = serializeInline(node.content ?? [], false).trim();
            return text === '' ? '' : `${eq} ${text} ${eq}\n`;
        }
        case 'paragraph': {
            const text = serializeInline(node.content ?? [], true).trim();
            return text === '' ? '' : `${text}\n`;
        }
        case 'bulletList':
        case 'orderedList':
            return serializeList(node, '');
        case 'stockIndent':
            return (node.content ?? [])
                .map((line) => `: ${serializeInline(line.content ?? [], false).trim()}\n`)
                .join('');
        case 'stockRaw': {
            const src = attrText(node.attrs?.src);
            return src === '' || src.endsWith('\n') ? src : `${src}\n`;
        }
        case 'stockImage':
            return `${serializeImage(node)}\n`;
        case 'table':
            return serializeTable(node);
        default:
            return '';
    }
}

/**
 * 表（2026-12-19）。「{|」の後ろの書式はそのまま。行は「|-」で区切り、行のセルが全部見出しなら「! a !! b」、全部ふつうのセルなら
 * 「| a || b」の1行、混ざっていれば1セル1行。
 * セルの書式（stockAttrs）と結合（colspan・rowspan）は「| align="right" colspan="2" | 字」。書式・結合・続きの行のあるセルがある行は
 * 1セル1行にする（2026-12-23）
 */
function serializeTable(table: StockJsonNode, initialTable?: StockJsonNode, originalSrc?: string): string {
    const attrs = attrText(table.attrs?.stockAttrs).trim();
    let out = `{|${attrs === '' ? '' : ` ${attrs}`}\n`;
    const caption = attrText(table.attrs?.stockCaption).trim();
    if (caption !== '') out += `|+ ${caption}\n`;
    // 表の書式と表見出しが元のままなら、「{|」と「|+」の行も元の字のまま
    if (initialTable && originalSrc && JSON.stringify({ ...initialTable.attrs, block: null }) === JSON.stringify({ ...table.attrs, block: null })) {
        const lines = originalSrc.split('\n');
        const head = [lines[0]!];
        if (lines[1]?.startsWith('|+')) head.push(lines[1]);
        out = head.join('\n') + '\n';
    }
    const untouched = new Set((initialTable?.content ?? []).map((row) => JSON.stringify(row)));
    (table.content ?? []).forEach((row, i) => {
        if (i > 0) out += '|-\n';
        const src = attrText(row.attrs?.stockSrc);
        if (src !== '' && untouched.has(JSON.stringify(row))) {
            out += `${src}\n`;
            return;
        }
        const cells = (row.content ?? []).map((c) => ({ mark: c.type === 'tableHeader' ? '!' : '|', attrs: cellAttrs(c), text: cellText(c) }));
        const plain = cells.every((c) => c.attrs === '' && !c.text.includes('\n'));
        const allHead = cells.length > 0 && cells.every((c) => c.mark === '!');
        const allData = cells.every((c) => c.mark === '|');
        if (plain && (allHead || allData)) {
            const m = allHead ? '!' : '|';
            out += `${m} ${cells.map((c) => c.text).join(` ${m}${m} `)}`.trimEnd() + '\n';
        } else {
            for (const c of cells) out += `${c.mark}${c.attrs === '' ? '' : ` ${c.attrs} |`} ${c.text}`.trimEnd() + '\n';
        }
    });
    return `${out}|}\n`;
}

/** セルの書式（元の字）に、結合（colspan・rowspan が 2 以上なら）を足す */
function cellAttrs(cell: StockJsonNode): string {
    const parts = [attrText(cell.attrs?.stockAttrs).trim()];
    for (const name of ['colspan', 'rowspan'] as const) {
        const n = Number(cell.attrs?.[name] ?? 1);
        if (n > 1) parts.push(`${name}="${n}"`);
    }
    return parts.filter((p) => p !== '').join(' ');
}

/**
 * セルの字。段落が2つ以上なら、元の表の「続きの行」と同じく空の行でつなぐ（表示はそれぞれ段落になる）。続きの行の頭が表や
 * ほかの書き方の印（! | * # : ; = { - 空白）になるときは、空の行の代わりに <br /> でつなぐ
 */
function cellText(cell: StockJsonNode): string {
    const paras = (cell.content ?? [])
        .map((p) => serializeInline(escapePipes(p.content ?? []), false).trim().replace(/\uE000/g, '&#124;'))
        .filter((s) => s !== '');
    return paras.join(paras.slice(1).some((p) => /^[!|*#:;={\- ]/.test(p)) ? '<br />' : '\n\n');
}

/**
 * セルの中の字の「|」は、セルの区切りにならないよう &#124; にする（リンクの [[a|b]] は字ではないので触らない）。
 * escapeText が & を書き換えないよう、いったん私用の字（U+E000）にしておき、最後に &#124; にする
 */
function escapePipes(nodes: StockJsonNode[]): StockJsonNode[] {
    return nodes.map((n) => (n.type === 'text' && n.text?.includes('|') ? { ...n, text: n.text.replace(/\|/g, '\uE000') } : n));
}

function serializeList(list: StockJsonNode, prefix: string): string {
    const mark = prefix + (list.type === 'orderedList' ? '#' : '*');
    let out = '';
    for (const item of list.content ?? []) {
        const parts: string[] = [];
        let nested = '';
        for (const child of item.content ?? []) {
            if (child.type === 'bulletList' || child.type === 'orderedList') {
                nested += serializeList(child, mark);
            } else if (child.type === 'paragraph') {
                parts.push(serializeInline(child.content ?? [], false).trim());
            }
        }
        out += `${mark} ${parts.filter((p) => p !== '').join('<br />')}\n` + nested;
    }
    return out;
}

export function serializeImage(node: StockJsonNode): string {
    const a = node.attrs ?? {};
    const parts = [`ファイル:${attrText(a.name)}`, 'thumb'];
    const size = (a.size as StockImageSize | undefined) ?? 'thumb';
    if (size !== 'thumb' && STOCK_IMAGE_SIZES[size]) parts.push(`${STOCK_IMAGE_SIZES[size]}px`);
    const align = (a.align as StockImageAlign | undefined) ?? 'right';
    if (align !== 'right') parts.push(align);
    const caption = attrText(a.caption).trim();
    if (caption !== '') parts.push(escapeText(caption, false).replace(/\|/g, '&#124;'));
    return `[[${parts.join('|')}]]`;
}

type Style = 'b' | 'i';

/** 段落・見出しの中（字・太字・斜体・リンク・改行・書けない箱） */
export function serializeInline(nodes: StockJsonNode[], paragraphStart: boolean): string {
    let out = '';
    const open: Style[] = [];

    const closeAll = () => {
        while (open.length) out += open.pop() === 'b' ? "'''" : "''";
    };
    const setStyles = (want: Set<Style>) => {
        // 外したいものが出るまで閉じ、足りないものを開く
        while (open.some((s) => !want.has(s))) out += open.pop() === 'b' ? "'''" : "''";
        for (const s of ['b', 'i'] as Style[]) {
            if (want.has(s) && !open.includes(s)) {
                out += s === 'b' ? "'''" : "''";
                open.push(s);
            }
        }
    };

    for (let k = 0; k < nodes.length; ) {
        const node = nodes[k]!;
        if (node.type === 'stockAtom') {
            closeAll();
            out += attrText(node.attrs?.src);
            k++;
            continue;
        }
        if (node.type === 'hardBreak') {
            closeAll();
            out += '<br />';
            k++;
            continue;
        }
        const link = node.marks?.find((m) => m.type === 'link');
        if (node.type === 'text' && link) {
            // 同じリンクの続きの字をまとめる
            const href = attrText(link.attrs?.href);
            const run: StockJsonNode[] = [];
            while (k < nodes.length && nodes[k]!.type === 'text' && nodes[k]!.marks?.find((m) => m.type === 'link')?.attrs?.href === href) {
                run.push(nodes[k]!);
                k++;
            }
            closeAll();
            out += serializeLink(href, run, out === '' && paragraphStart);
            continue;
        }
        if (node.type === 'text') {
            const want = new Set<Style>();
            for (const m of node.marks ?? []) {
                if (m.type === 'bold') want.add('b');
                if (m.type === 'italic') want.add('i');
            }
            setStyles(want);
            out += escapeText(String(node.text ?? '').replace(/\n/g, ' '), out === '' && paragraphStart);
        }
        k++;
    }
    closeAll();
    return out;
}

function serializeLink(href: string, run: StockJsonNode[], atStart: boolean): string {
    const label = serializeInline(
        run.map((n) => ({ ...n, marks: (n.marks ?? []).filter((m) => m.type !== 'link') })),
        atStart,
    );
    const plain = run.map((n) => n.text ?? '').join('');

    if (/^(https?:)?\/\//i.test(href)) {
        return plain === href ? href : `[${href} ${label}]`;
    }
    const target = stockTargetOf(href);
    if (target === null) return label;
    if (target.startsWith('#') ? plain === target.slice(1) : stockNormalize(plain) === target) {
        return `[[${target.startsWith('#') ? target : plain}]]`;
    }
    return `[[${target}|${label}]]`;
}

/** /stock/Foo_bar?action=edit&redlink=1 → Foo bar、#見出し → #見出し */
export function stockTargetOf(href: string): string | null {
    if (href.startsWith('#')) return href;
    const m = /^\/(?:stock|wiki)\/([^?#]*)(?:\?[^#]*)?(#.*)?$/.exec(href);
    if (!m) return null;
    let path = m[1] ?? '';
    try {
        path = decodeURIComponent(path);
    } catch {
        // そのまま
    }
    return stockNormalize(path) + (m[2] ?? '');
}

/** サーバーの StockTitle::normalize の主なところ（_ を空白、空白をまとめる、英字の頭を大文字） */
export function stockNormalize(title: string): string {
    const t = title.replace(/_/g, ' ').replace(/\s+/g, ' ').trim();
    return /^[a-z]/.test(t) ? t.charAt(0).toUpperCase() + t.slice(1) : t;
}

/** 字の中でウィキテキストとして読まれてしまうものを、そのままの字にする */
export function escapeText(text: string, lineStart: boolean): string {
    let out = text
        .replace(/&(?=[a-zA-Z#][a-zA-Z0-9]*;)/g, '&amp;')
        .replace(/<(?=[a-zA-Z/!])/g, '&lt;')
        .replace(/\[\[|\]\]|\{\{|\}\}|''+|~~~+|__[A-Z]+__|\[(?=(https?:)?\/\/)/g, (m) => (m === '[' ? '&#91;' : `<nowiki>${m}</nowiki>`));
    if (lineStart && /^([*#:; =]|-{4})/.test(out)) {
        out = `<nowiki>${out.charAt(0)}</nowiki>${out.slice(1)}`;
    }
    return out;
}
