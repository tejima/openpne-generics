/**
 * priv8: Stock の見たまま編集（priv8-stock-visual-edit）の部品。Tiptap（ProseMirror）の上に、Wikipedia の本文と同じ HTML を
 * そのまま並べる。書けるのは見出し・段落・箇条書き・字下げ・太字・斜体・リンク・画像・単純な表（2026-12-19）。込み入った表やテンプレートなど書けないものは
 * 箱（stockRaw・stockAtom）にして、閲覧と同じ HTML をそのまま見せる（2026-12-15: 編集を押したときのショックを無くす）。
 */
import { Editor, Extension, Node, mergeAttributes } from '@tiptap/core';
import type { NodeViewRendererProps } from '@tiptap/core';
import type { Node as PmNode } from '@tiptap/pm/model';
import { NodeSelection } from '@tiptap/pm/state';
import type { EditorView } from '@tiptap/pm/view';
import { Table, TableCell, TableHeader, TableRow, TableView } from '@tiptap/extension-table';
import StarterKit from '@tiptap/starter-kit';
import { xsrfHeader } from '@/lib/csrf';
import { uploadStockImage } from '@/lib/priv8-stock-upload';
import { attrText, STOCK_IMAGE_SIZES, type StockEditSource, type StockImageAlign, type StockImageSize } from '@/lib/priv8-wikitext-serialize';

export interface StockEditModelResponse extends StockEditSource {
    revisionId: number | null;
    scope: 'public' | 'members';
    content: string;
    tail: string;
}


/** かたまりの番号（data-block）。分けた先には引き継がない（引き継ぐと、元のかたまりを触ったことになる） */
const BlockAttribute = Extension.create({
    name: 'stockBlockAttribute',
    addGlobalAttributes() {
        return [
            {
                types: ['paragraph', 'heading', 'bulletList', 'orderedList', 'stockIndent', 'stockRaw', 'table'],
                attributes: {
                    block: {
                        default: null,
                        keepOnSplit: false,
                        parseHTML: (el: HTMLElement) => {
                            const v = el.getAttribute('data-block');
                            return v === null || v === '' ? null : Number(v);
                        },
                        renderHTML: (attrs: Record<string, unknown>) => (attrs.block === null || attrs.block === undefined ? {} : { 'data-block': attrText(attrs.block) }),
                    },
                },
            },
            {
                // 見出しの id（目次から跳ぶ先。閲覧と同じにしておく）
                types: ['heading'],
                attributes: {
                    id: {
                        default: null,
                        keepOnSplit: false,
                        parseHTML: (el: HTMLElement) => el.getAttribute('id'),
                        renderHTML: (attrs: Record<string, unknown>) => (attrs.id ? { id: attrText(attrs.id) } : {}),
                    },
                },
            },
        ];
    },
});

/** セルの書式（「align="right" | 字」の | の手前）のうち、見た目に効くもの。閲覧と同じ見た目にする（書き戻しは元の字のまま） */
const CELL_LOOKS = ['style', 'align', 'valign', 'class', 'width', 'bgcolor'];

export function stockCellLooks(stockAttrs: string): Record<string, string> {
    const out: Record<string, string> = {};
    for (const m of stockAttrs.matchAll(/([A-Za-z][\w-]*)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'|=]+))/g)) {
        const name = (m[1] ?? '').toLowerCase();
        if (CELL_LOOKS.includes(name)) out[name] = m[2] ?? m[3] ?? m[4] ?? '';
    }
    return out;
}

/** セル（見出しのセル・ふつうのセル）に、ウィキテキストのセルの書式（stockAttrs）を持たせる。結合は Tiptap の colspan・rowspan のまま（2026-12-23） */
const stockCellAttrs = {
    stockAttrs: {
        default: '',
        parseHTML: (el: HTMLElement) => el.getAttribute('data-stock-attrs') ?? '',
        renderHTML: ({ stockAttrs }: { stockAttrs?: string }) => (stockAttrs ? { 'data-stock-attrs': stockAttrs, ...stockCellLooks(stockAttrs) } : {}),
    },
};

export const StockTableCell = TableCell.extend({
    addAttributes() {
        return { ...this.parent?.(), ...stockCellAttrs };
    },
});

/** 行に元のソース（stockSrc）を持たせる。触っていない行は書き直さずにこのまま戻す（2026-12-23） */
export const StockTableRow = TableRow.extend({
    addAttributes() {
        return {
            ...this.parent?.(),
            stockSrc: {
                default: '',
                parseHTML: (el: HTMLElement) => el.getAttribute('data-stock-src') ?? '',
                renderHTML: () => ({}),
            },
        };
    },
});

export const StockTableHeader = TableHeader.extend({
    addAttributes() {
        return { ...this.parent?.(), ...stockCellAttrs };
    },
});

/** 表のクラス（「{| class="wikitable"」の class）。見た目を閲覧と同じにする */
function tableClass(stockAttrs: string): string | null {
    return /class\s*=\s*"([^"]*)"/.exec(stockAttrs)?.[1] ?? /class\s*=\s*'([^']*)'/.exec(stockAttrs)?.[1] ?? null;
}

/** 表の上に表見出し（書けない字）を出す。表そのものは Tiptap の TableView のまま */
class StockTableView extends TableView {
    caption: HTMLElement;

    constructor(node: PmNode, cellMinWidth: number, view: EditorView, attrs?: Record<string, unknown>) {
        super(node, cellMinWidth, view, attrs as never);
        this.caption = document.createElement('caption');
        this.caption.className = 'stock-table-caption';
        this.caption.contentEditable = 'false';
        this.table.insertBefore(this.caption, this.table.firstChild);
        this.showCaption(node);
    }

    override update(node: PmNode): boolean {
        const ok = super.update(node);
        if (ok) this.showCaption(node);
        return ok;
    }

    private showCaption(node: PmNode) {
        const text = String(node.attrs.stockCaptionText ?? '') || String(node.attrs.stockCaption ?? '');
        this.caption.textContent = text;
        this.caption.hidden = text === '';
    }
}

/**
 * 見たまま書ける表（サーバーの StockBlocks::simpleTable）。「{|」の後ろの書式（stockAttrs）を持ち、書き直すときにそのまま戻す。
 * 新しく入れた表は class="wikitable"。表見出し（|+）は属性で持ち（元の字 stockCaption・見せる字 stockCaptionText）、表の上に
 * 書けない字として出す。直すのは道具の「表見出し」の欄
 */
export const StockTable = Table.extend({
    addAttributes() {
        return {
            ...this.parent?.(),
            stockCaption: {
                default: '',
                parseHTML: (el: HTMLElement) => el.getAttribute('data-stock-caption') ?? '',
                renderHTML: () => ({}),
            },
            stockCaptionText: {
                default: '',
                parseHTML: (el: HTMLElement) => el.getAttribute('data-stock-caption-text') ?? '',
                renderHTML: () => ({}),
            },
            stockAttrs: {
                default: 'class="wikitable"',
                parseHTML: (el: HTMLElement) => el.getAttribute('data-stock-attrs') ?? '',
                renderHTML: (attrs: Record<string, unknown>) => {
                    const stockAttrs = attrText(attrs.stockAttrs);
                    const cls = tableClass(stockAttrs);
                    return { 'data-stock-attrs': stockAttrs, ...(cls ? { class: cls } : {}) };
                },
            },
        };
    },
}).configure({ resizable: false, View: StockTableView });

/** 書けない箱（込み入った表・テンプレート・整形済みなど）。閲覧と同じ HTML。選ぶと「ソースで直す」 */
export const StockRaw = Node.create<{ title: string }>({
    name: 'stockRaw',
    group: 'block',
    atom: true,
    selectable: true,
    draggable: false,
    addOptions() {
        return { title: '' };
    },
    addAttributes() {
        return {
            src: { default: '', parseHTML: (el) => el.getAttribute('data-src') ?? '', renderHTML: () => ({}) },
            html: { default: '', parseHTML: (el) => el.innerHTML, renderHTML: () => ({}) },
        };
    },
    parseHTML() {
        return [{ tag: 'div[data-stock-raw]' }];
    },
    renderHTML({ HTMLAttributes, node }) {
        return ['div', mergeAttributes(HTMLAttributes, { 'data-stock-raw': '', 'data-src': attrText(node.attrs.src) })];
    },
    addNodeView() {
        const title = this.options.title;
        return (props: NodeViewRendererProps) => rawView(props, title);
    },
});

function rawView({ node, editor, getPos }: NodeViewRendererProps, title: string) {
    const dom = document.createElement('div');
    dom.className = 'stock-raw';
    const shown = document.createElement('div');
    shown.className = 'stock-raw-content';
    shown.innerHTML = String(node.attrs.html ?? '');
    if (shown.innerHTML.trim() === '') dom.classList.add('stock-raw-empty');
    dom.append(shown);

    const tools = document.createElement('div');
    tools.className = 'stock-raw-tools';
    tools.contentEditable = 'false';
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = 'ソースで直す';
    tools.append(button);
    dom.append(tools);

    let panel: HTMLDivElement | null = null;
    let current = node;

    const close = () => {
        panel?.remove();
        panel = null;
        dom.classList.remove('is-editing');
    };
    const open = () => {
        if (panel) return;
        dom.classList.add('is-editing');
        panel = document.createElement('div');
        panel.className = 'stock-raw-source';
        panel.contentEditable = 'false';
        const area = document.createElement('textarea');
        area.value = String(current.attrs.src ?? '').replace(/\n+$/, '');
        area.spellcheck = false;
        area.rows = Math.min(24, Math.max(3, area.value.split('\n').length + 1));
        const actions = document.createElement('div');
        const apply = document.createElement('button');
        apply.type = 'button';
        apply.className = 'stock-button-primary';
        apply.textContent = '反映';
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.textContent = 'やめる';
        actions.append(apply, cancel);
        panel.append(area, actions);
        dom.append(panel);
        area.focus();

        cancel.addEventListener('click', close);
        apply.addEventListener('click', async () => {
            const trailing = /\n*$/.exec(String(current.attrs.src ?? ''))?.[0] || '\n';
            const src = area.value.replace(/\n+$/, '') + trailing;
            apply.disabled = true;
            const html = await previewHtml(title, src);
            const pos = typeof getPos === 'function' ? getPos() : null;
            if (typeof pos === 'number') {
                editor.view.dispatch(editor.state.tr.setNodeMarkup(pos, undefined, { ...current.attrs, src, html: html ?? attrText(current.attrs.html) }));
            }
            close();
        });
    };
    button.addEventListener('mousedown', (e) => e.preventDefault());
    button.addEventListener('click', open);
    dom.addEventListener('dblclick', (e) => {
        if (editor.isEditable && !(e.target as HTMLElement).closest('.stock-raw-source')) open();
    });

    return {
        dom,
        update(updated: PmNode) {
            if (updated.type !== current.type) return false;
            if (updated.attrs.html !== current.attrs.html) shown.innerHTML = String(updated.attrs.html ?? '');
            current = updated;
            return true;
        },
        selectNode() {
            dom.classList.add('is-selected');
        },
        deselectNode() {
            dom.classList.remove('is-selected');
        },
        stopEvent(event: Event) {
            return !!(event.target as HTMLElement | null)?.closest?.('.stock-raw-source, .stock-raw-tools');
        },
        ignoreMutation() {
            return true;
        },
    };
}

/** 段落の中の書けない部分（脚注・テンプレート・@ のメンバー・# のグループなど）。閲覧と同じ HTML */
export const StockAtom = Node.create({
    name: 'stockAtom',
    group: 'inline',
    inline: true,
    atom: true,
    selectable: true,
    addAttributes() {
        return {
            src: { default: '', parseHTML: (el) => el.getAttribute('data-src') ?? '', renderHTML: () => ({}) },
            html: { default: '', parseHTML: (el) => el.innerHTML, renderHTML: () => ({}) },
        };
    },
    parseHTML() {
        return [{ tag: 'span[data-stock-atom]' }];
    },
    renderHTML({ HTMLAttributes, node }) {
        return ['span', mergeAttributes(HTMLAttributes, { 'data-stock-atom': '', 'data-src': attrText(node.attrs.src) })];
    },
    addNodeView() {
        return ({ node }) => {
            const dom = document.createElement('span');
            dom.className = 'stock-atom';
            dom.contentEditable = 'false';
            dom.innerHTML = String(node.attrs.html ?? '');
            return {
                dom,
                selectNode: () => dom.classList.add('is-selected'),
                deselectNode: () => dom.classList.remove('is-selected'),
                ignoreMutation: () => true,
            };
        };
    },
});

/** 字下げ（: 文）。<dl><dd> */
export const StockIndent = Node.create({
    name: 'stockIndent',
    group: 'block',
    content: 'stockIndentLine+',
    defining: true,
    parseHTML() {
        return [{ tag: 'dl' }];
    },
    renderHTML({ HTMLAttributes }) {
        return ['dl', HTMLAttributes, 0];
    },
});

export const StockIndentLine = Node.create({
    name: 'stockIndentLine',
    content: 'inline*',
    defining: true,
    parseHTML() {
        return [{ tag: 'dd' }];
    },
    renderHTML() {
        return ['dd', 0];
    },
});

/** 画像。貼り付け・ドラッグ・選ぶだけで入る（質問・キャプション・ALT は求めない）。押すと大きさと位置の帯 */
export const StockImage = Node.create({
    name: 'stockImage',
    group: 'block',
    atom: true,
    selectable: true,
    draggable: true,
    addAttributes() {
        return {
            name: { default: '' },
            url: { default: '' },
            width: { default: null },
            height: { default: null },
            caption: { default: '' },
            size: { default: 'thumb' },
            align: { default: 'right' },
        };
    },
    parseHTML() {
        return [{ tag: 'figure[data-stock-image]', getAttrs: (el) => ({ name: (el).getAttribute('data-name') ?? '' }) }];
    },
    renderHTML({ node }) {
        return ['figure', { 'data-stock-image': '', 'data-name': attrText(node.attrs.name) }];
    },
    addNodeView() {
        return (props) => imageView(props);
    },
});

export function imageDisplaySize(attrs: { width?: unknown; height?: unknown; size?: unknown }): { width: number; height: number | undefined } {
    const want = STOCK_IMAGE_SIZES[(attrs.size as StockImageSize) ?? 'thumb'] ?? STOCK_IMAGE_SIZES.thumb;
    const w = Number(attrs.width) || want;
    const h = Number(attrs.height) || 0;
    const width = Math.min(w, want);
    return { width, height: h ? Math.round((h * width) / w) : undefined };
}

function imageView({ node, editor, getPos }: NodeViewRendererProps) {
    let current = node;
    const dom = document.createElement('figure');
    const img = document.createElement('img');
    img.className = 'mw-file-element';
    img.alt = '';
    const link = document.createElement('span');
    link.append(img);
    const caption = document.createElement('figcaption');
    const input = document.createElement('input');
    input.type = 'text';
    input.placeholder = '説明（なくてもよい）';
    input.className = 'stock-image-caption';
    caption.append(input);
    const bar = document.createElement('div');
    bar.className = 'stock-image-bar';
    bar.contentEditable = 'false';
    dom.append(link, caption, bar);

    const set = (attrs: Record<string, unknown>) => {
        const pos = typeof getPos === 'function' ? getPos() : null;
        if (typeof pos !== 'number') return;
        const tr = editor.state.tr.setNodeMarkup(pos, undefined, { ...current.attrs, ...attrs });
        tr.setSelection(NodeSelection.create(tr.doc, pos));
        editor.view.dispatch(tr);
    };
    const button = (label: string, title: string, active: () => boolean, onClick: () => void) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.textContent = label;
        b.title = title;
        b.addEventListener('mousedown', (e) => e.preventDefault());
        b.addEventListener('click', onClick);
        return { b, active };
    };
    const buttons = [
        button('小', '小さく', () => current.attrs.size === 'small', () => set({ size: 'small' })),
        button('中', 'ふつう', () => current.attrs.size === 'thumb', () => set({ size: 'thumb' })),
        button('大', '大きく', () => current.attrs.size === 'large', () => set({ size: 'large' })),
        button('左', '左に寄せる', () => current.attrs.align === 'left', () => set({ align: 'left' })),
        button('中央', '真ん中', () => current.attrs.align === 'center', () => set({ align: 'center' })),
        button('右', '右に寄せる', () => current.attrs.align === 'right', () => set({ align: 'right' })),
    ];
    for (const { b } of buttons) bar.append(b);

    const paint = () => {
        const a = current.attrs;
        const align = (a.align as StockImageAlign) ?? 'right';
        dom.className = `mw-file mw-file-thumb stock-image${align === 'right' ? '' : ` mw-halign-${align}`}`;
        const { width, height } = imageDisplaySize(a);
        img.src = String(a.url ?? '');
        img.width = width;
        if (height) img.height = height;
        else img.removeAttribute('height');
        if (document.activeElement !== input) input.value = String(a.caption ?? '');
        caption.classList.toggle('is-empty', String(a.caption ?? '') === '');
        for (const { b, active } of buttons) b.classList.toggle('is-active', active());
    };
    paint();

    const commit = () => {
        if (input.value !== String(current.attrs.caption ?? '')) set({ caption: input.value });
    };
    input.addEventListener('blur', commit);
    input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            commit();
            editor.commands.focus();
        }
    });

    return {
        dom,
        update(updated: PmNode) {
            if (updated.type !== current.type) return false;
            current = updated;
            paint();
            return true;
        },
        selectNode: () => dom.classList.add('is-selected'),
        deselectNode: () => dom.classList.remove('is-selected'),
        stopEvent: (event: Event) => !!(event.target as HTMLElement | null)?.closest?.('.stock-image-bar, .stock-image-caption'),
        ignoreMutation: () => true,
    };
}

async function previewHtml(title: string, content: string): Promise<string | null> {
    try {
        const response = await fetch('/stock-api/preview', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...xsrfHeader() },
            body: JSON.stringify({ title, content }),
        });
        return response.ok ? ((await response.json()) as { html: string }).html : null;
    } catch {
        return null;
    }
}

function imageFiles(list: FileList | null | undefined): File[] {
    return Array.from(list ?? []).filter((f) => f.type.startsWith('image/'));
}

/** 画像を入れる（上げ終わったら、その場に入る） */
export async function insertImages(editor: Editor, files: File[], at: number | null, onStatus: (message: string | null) => void): Promise<void> {
    for (const file of files) {
        onStatus('画像を上げています…');
        const result = await uploadStockImage(file);
        if ('error' in result) {
            onStatus(result.error);
            return;
        }
        const node = { type: 'stockImage', attrs: { name: result.name, url: result.url, width: result.width, height: result.height } };
        if (at !== null) {
            editor.chain().insertContentAt(at, node).run();
        } else {
            editor.chain().focus().insertContent(node).run();
        }
    }
    onStatus(null);
}

/** 本文の HTML を組み立てる（かたまりごとに、書けるものは閲覧と同じ要素、書けないものは箱） */
export function initialHtml(model: StockEditModelResponse): string {
    const box = document.createElement('div');
    model.blocks.forEach((block, i) => {
        if (block.kind === 'text') {
            box.insertAdjacentHTML('beforeend', block.html);
        } else {
            const raw = document.createElement('div');
            raw.setAttribute('data-stock-raw', '');
            raw.setAttribute('data-block', String(i));
            raw.setAttribute('data-src', block.src);
            raw.innerHTML = block.html;
            box.append(raw);
        }
    });
    return box.innerHTML;
}

export function createStockEditor(options: {
    model: StockEditModelResponse;
    title: string;
    element: HTMLElement;
    onStatus: (message: string | null) => void;
    onChange: () => void;
}): Editor {
    const { model, title, element, onStatus, onChange } = options;
    let editor: Editor | null = null;

    const drop = (view: EditorView, event: DragEvent) => {
        const files = imageFiles(event.dataTransfer?.files);
        if (files.length === 0 || !editor) return false;
        event.preventDefault();
        const pos = view.posAtCoords({ left: event.clientX, top: event.clientY })?.pos ?? null;
        const $pos = pos !== null ? view.state.doc.resolve(pos) : null;
        // 段落の途中に落としたら、その段落の前に入れる
        const at = $pos && $pos.depth > 0 ? $pos.before(1) : pos;
        void insertImages(editor, files, at, onStatus);
        return true;
    };

    editor = new Editor({
        element,
        editable: false,
        content: initialHtml(model),
        extensions: [
            StarterKit.configure({
                blockquote: false,
                code: false,
                codeBlock: false,
                horizontalRule: false,
                strike: false,
                underline: false,
                heading: { levels: [1, 2, 3, 4, 5, 6] },
                link: { openOnClick: false, autolink: true, linkOnPaste: true, HTMLAttributes: { target: null, rel: null } },
                trailingNode: false,
            }),
            BlockAttribute,
            StockRaw.configure({ title }),
            StockAtom,
            StockIndent,
            StockIndentLine,
            StockImage,
            StockTable,
            StockTableRow,
            StockTableHeader,
            StockTableCell,
        ],
        editorProps: {
            attributes: { class: 'mw-parser-output stock-visual-editor', 'aria-label': '本文' },
            handleDOMEvents: {
                // 編集中は本文のリンクを押しても開かない（字を選べるように）
                click: (_view, event) => {
                    if ((event.target as HTMLElement).closest('a')) event.preventDefault();
                    return false;
                },
                drop,
            },
            handlePaste: (_view, event) => {
                const files = imageFiles(event.clipboardData?.files);
                if (files.length === 0 || !editor) return false;
                event.preventDefault();
                void insertImages(editor, files, null, onStatus);
                return true;
            },
        },
        onUpdate: onChange,
    });

    return editor;
}
