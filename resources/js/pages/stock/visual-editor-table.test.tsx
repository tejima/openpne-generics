import { afterEach, expect, test } from 'vitest';
import { serializeDoc, snapshotBlocks, type StockJsonNode } from '@/lib/priv8-wikitext-serialize';
import { createStockEditor, type StockEditModelResponse } from './visual-editor';

// priv8: 見たまま書ける表（2026-12-19）。サーバー（StockEditModel）が渡す HTML のまま、触らなければ元の字、触れば書き直す
const src = '{| class="wikitable"\n! 名前 !! 場所\n|-\n| [[Main Page]] || 会場\n|}\n';
const html =
    '<table class="wikitable" data-block="0" data-stock-attrs="class=&quot;wikitable&quot;">\n<tbody><tr><th>名前</th><th>場所</th></tr>\n<tr>\n<td><a href="/stock/Main_Page" title="Main Page">Main Page</a></td><td>会場</td></tr>\n</tbody></table>';
const model: StockEditModelResponse = { revisionId: 1, scope: 'members', content: src, tail: '', prefix: '', blocks: [{ kind: 'text', src, html }] };

const editors: { destroy(): void }[] = [];
afterEach(() => editors.splice(0).forEach((e) => e.destroy()));

function open() {
    const editor = createStockEditor({ model, title: 'T', element: document.createElement('div'), onStatus: () => {}, onChange: () => {} });
    editors.push(editor);
    return editor;
}

test('an untouched table is saved as its exact source', () => {
    const editor = open();
    const doc = editor.getJSON() as StockJsonNode;
    expect(doc.content?.[0]?.type).toBe('table');
    expect(serializeDoc(doc, model, snapshotBlocks(doc))).toBe(src);
});

test('a row added in the table is written back as wikitext', () => {
    const editor = open();
    const initial = snapshotBlocks(editor.getJSON() as StockJsonNode);
    let cellPos = -1;
    editor.state.doc.descendants((node, pos) => {
        if (cellPos < 0 && node.textContent === '会場' && node.type.name === 'paragraph') cellPos = pos + 1;
    });
    editor.setEditable(true);
    editor.chain().setTextSelection(cellPos).addRowAfter().run();

    expect(serializeDoc(editor.getJSON() as StockJsonNode, model, initial)).toBe('{| class="wikitable"\n! 名前 !! 場所\n|-\n| [[Main Page]] || 会場\n|-\n|  ||\n|}\n');
});

test('a caption is kept as the source and written back with the table', () => {
    const csrc = '{| class="wikitable"\n|+ 2027年の[[Main Page|予定]]\n! 名前\n|-\n| a\n|}\n';
    const chtml =
        '<table class="wikitable" data-block="0" data-stock-attrs="class=&quot;wikitable&quot;" data-stock-caption="2027年の[[Main Page|予定]]" data-stock-caption-text="2027年の予定"><tbody><tr><th>名前</th></tr><tr><td>a</td></tr></tbody></table>';
    const cmodel: StockEditModelResponse = { ...model, content: csrc, blocks: [{ kind: 'text', src: csrc, html: chtml }] };
    const editor = createStockEditor({ model: cmodel, title: 'T', element: document.createElement('div'), onStatus: () => {}, onChange: () => {} });
    editors.push(editor);
    const initial = snapshotBlocks(editor.getJSON() as StockJsonNode);

    expect(serializeDoc(editor.getJSON() as StockJsonNode, cmodel, initial)).toBe(csrc);
    expect(editor.view.dom.querySelector('caption')?.textContent).toBe('2027年の予定');

    let cellPos = -1;
    editor.state.doc.descendants((node, pos) => {
        if (cellPos < 0 && node.textContent === 'a' && node.type.name === 'paragraph') cellPos = pos + 1;
    });
    editor.chain().setTextSelection(cellPos).updateAttributes('table', { stockCaption: '2028年の予定', stockCaptionText: '2028年の予定' }).run();
    expect(serializeDoc(editor.getJSON() as StockJsonNode, cmodel, initial)).toBe('{| class="wikitable"\n|+ 2028年の予定\n! 名前\n|-\n| a\n|}\n');
});
