import assert from 'node:assert/strict';
import test from 'node:test';
import { escapeText, serializeDoc, serializeImage, serializeInline, snapshotBlocks, stockTargetOf, type StockJsonNode } from './priv8-wikitext-serialize.ts';

const txt = (text: string, ...marks: string[]): StockJsonNode => ({ type: 'text', text, marks: marks.map((m) => (m.startsWith('/') || m.startsWith('http') || m.startsWith('#') ? { type: 'link', attrs: { href: m } } : { type: m })) });
const p = (block: number | null, ...content: StockJsonNode[]): StockJsonNode => ({ type: 'paragraph', attrs: { block }, content });

test('untouched blocks keep their exact source', () => {
    const source = {
        prefix: '',
        blocks: [
            { kind: 'text' as const, src: "== 見出し==\n", html: '' },
            { kind: 'text' as const, src: "本文の'''太字'''\n\n", html: '' },
            { kind: 'raw' as const, src: '{{箱}}\n', html: '' },
        ],
    };
    const doc: StockJsonNode = {
        type: 'doc',
        content: [
            { type: 'heading', attrs: { level: 2, block: 0 }, content: [txt('見出し')] },
            p(1, txt('本文の'), txt('太字', 'bold')),
            { type: 'stockRaw', attrs: { block: 2, src: '{{箱}}\n' } },
        ],
    };
    const initial = snapshotBlocks(doc);
    assert.equal(serializeDoc(doc, source, initial), "== 見出し==\n本文の'''太字'''\n\n{{箱}}\n");

    // 段落だけ直すと、そこだけ書き直る（見出しの書き方は元のまま）
    const edited: StockJsonNode = { ...doc, content: [doc.content![0]!, p(1, txt('直した'), txt('太字', 'bold')), doc.content![2]!] };
    assert.equal(serializeDoc(edited, source, initial), "== 見出し==\n直した'''太字'''\n\n{{箱}}\n");
});

test('new paragraphs are separated by a blank line', () => {
    const source = { prefix: '', blocks: [{ kind: 'text' as const, src: 'あ\n', html: '' }] };
    const doc: StockJsonNode = { type: 'doc', content: [p(0, txt('あ'))] };
    const initial = snapshotBlocks(doc);
    const edited: StockJsonNode = { type: 'doc', content: [p(0, txt('あ')), p(null, txt('い'))] };
    assert.equal(serializeDoc(edited, source, initial), 'あ\n\nい\n');
});

test('links, styles and atoms', () => {
    assert.equal(serializeInline([txt('DBK', '/stock/DBK')], true), '[[DBK]]');
    assert.equal(serializeInline([txt('ディー', '/stock/DBK')], true), '[[DBK|ディー]]');
    assert.equal(serializeInline([txt('ない', '/stock/%E3%81%AA%E3%81%84?action=edit&redlink=1')], true), '[[ない]]');
    assert.equal(serializeInline([txt('サイト', 'https://example.com/')], true), '[https://example.com/ サイト]');
    assert.equal(serializeInline([txt('https://example.com/', 'https://example.com/')], true), 'https://example.com/');
    assert.equal(serializeInline([txt('a'), txt('b', 'bold', 'italic'), txt('c', 'bold')], true), "a'''''b''c'''");
    assert.equal(serializeInline([txt('本文'), { type: 'stockAtom', attrs: { src: '<ref>出典</ref>' } }], true), '本文<ref>出典</ref>');
    assert.equal(stockTargetOf('/stock/Foo_bar#x'), 'Foo bar#x');
});

test('text that looks like wikitext stays text', () => {
    assert.equal(escapeText('[[a]] と {{b}}', false), '<nowiki>[[</nowiki>a<nowiki>]]</nowiki> と <nowiki>{{</nowiki>b<nowiki>}}</nowiki>');
    assert.equal(escapeText('* 星', true), '<nowiki>*</nowiki> 星');
    assert.equal(escapeText('a<b', false), 'a&lt;b');
    assert.equal(escapeText('1 < 2', false), '1 < 2');
});

test('images', () => {
    assert.equal(serializeImage({ type: 'stockImage', attrs: { name: '地図.png' } }), '[[ファイル:地図.png|thumb]]');
    assert.equal(serializeImage({ type: 'stockImage', attrs: { name: '地図.png', size: 'large', align: 'left', caption: '会場|全体' } }), '[[ファイル:地図.png|thumb|400px|left|会場&#124;全体]]');
});

test('tables: an untouched table keeps its source, an edited one is written back', () => {
    const cell = (type: 'tableHeader' | 'tableCell', ...content: StockJsonNode[]): StockJsonNode => ({ type, content: [{ type: 'paragraph', content }] });
    const table = (block: number | null, ...rows: StockJsonNode[][]): StockJsonNode => ({ type: 'table', attrs: { block, stockAttrs: 'class="wikitable"' }, content: rows.map((cells) => ({ type: 'tableRow', content: cells })) });
    const src = '{| class="wikitable"\n!名前!!場所\n|-\n|[[会場]]||x\n|}\n';
    const source = { prefix: '', blocks: [{ kind: 'text' as const, src, html: '' }] };
    const doc = (t: StockJsonNode): StockJsonNode => ({ type: 'doc', content: [t] });
    const before = doc(table(0, [cell('tableHeader', txt('名前')), cell('tableHeader', txt('場所'))], [cell('tableCell', txt('会場', '/stock/%E4%BC%9A%E5%A0%B4')), cell('tableCell', txt('x'))]));
    const initial = snapshotBlocks(before);

    assert.equal(serializeDoc(before, source, initial), src);

    const after = doc(table(0, [cell('tableHeader', txt('名前')), cell('tableHeader', txt('場所'))], [cell('tableCell', txt('会場', '/stock/%E4%BC%9A%E5%A0%B4')), cell('tableCell', txt('a|b'))], [cell('tableHeader', txt('計')), cell('tableCell')]));
    assert.equal(
        serializeDoc(after, source, initial),
        '{| class="wikitable"\n! 名前 !! 場所\n|-\n| [[会場]] || a&#124;b\n|-\n! 計\n|\n|}\n',
    );
});

test('tables: cell styles, spans and continued lines are written back (2026-12-23)', () => {
    const para = (...content: StockJsonNode[]): StockJsonNode => ({ type: 'paragraph', content });
    const cell = (type: 'tableHeader' | 'tableCell', attrs: Record<string, unknown>, ...paras: StockJsonNode[]): StockJsonNode => ({ type, attrs, content: paras });
    const table: StockJsonNode = {
        type: 'table',
        attrs: { block: 0, stockAttrs: 'class="wikitable"' },
        content: [
            { type: 'tableRow', content: [cell('tableHeader', {}, para(txt('目的'))), cell('tableHeader', { stockAttrs: 'align="right"' }, para(txt('量')))] },
            { type: 'tableRow', content: [cell('tableCell', { colspan: 2 }, para(txt('終日')))] },
            { type: 'tableRow', content: [cell('tableCell', {}, para(txt('安全'))), cell('tableCell', { stockAttrs: 'style="color:red"' }, para(txt('救急箱')), para(txt('※提供なし')))] },
            { type: 'tableRow', content: [cell('tableCell', {}, para(txt('a'))), cell('tableCell', {}, para(txt('b')), para(txt('* 箇条書きではない')))] },
        ],
    };
    const doc: StockJsonNode = { type: 'doc', content: [table] };
    const source = { prefix: '', blocks: [{ kind: 'text' as const, src: '{| class="wikitable"\n| x\n|}\n', html: '' }] };

    assert.equal(
        serializeDoc(doc, source, snapshotBlocks({ type: 'doc', content: [{ ...table, content: [] }] })),
        [
            '{| class="wikitable"',
            '! 目的',
            '! align="right" | 量',
            '|-',
            '| colspan="2" | 終日',
            '|-',
            '| 安全',
            '| style="color:red" | 救急箱',
            '',
            '※提供なし',
            '|-',
            // 続きの行の頭が書き方の印になるときは <br /> でつなぐ（1行に収まるので「||」の並びのまま）
            '| a || b<br />* 箇条書きではない',
            '|}',
            '',
        ].join('\n'),
    );
});

test('tables: rows nobody touched keep their source (2026-12-23)', () => {
    const para = (...content: StockJsonNode[]): StockJsonNode => ({ type: 'paragraph', content });
    const cell = (type: 'tableHeader' | 'tableCell', ...paras: StockJsonNode[]): StockJsonNode => ({ type, attrs: {}, content: paras });
    const row = (stockSrc: string, ...cells: StockJsonNode[]): StockJsonNode => ({ type: 'tableRow', attrs: { stockSrc }, content: cells });
    const src = '{| class="wikitable"\n|+\n!区分\n!アイテム\n|-\n|安全 ◎\n|救急箱\n※提供なし\n|-\n|現金\n|温泉用\n|}\n';
    const source = { prefix: '', blocks: [{ kind: 'text' as const, src, html: '' }] };
    const table = (money: string): StockJsonNode => ({
        type: 'table',
        attrs: { block: 0, stockAttrs: 'class="wikitable"', stockCaption: '' },
        content: [
            row('!区分\n!アイテム', cell('tableHeader', para(txt('区分'))), cell('tableHeader', para(txt('アイテム')))),
            row('|安全 ◎\n|救急箱\n※提供なし', cell('tableCell', para(txt('安全 ◎'))), cell('tableCell', para(txt('救急箱')), para(txt('※提供なし')))),
            row('|現金\n|温泉用', cell('tableCell', para(txt('現金'))), cell('tableCell', para(txt(money)))),
        ],
    });
    const initial = snapshotBlocks({ type: 'doc', content: [table('温泉用')] });

    // 1つのセルを直すと、その行だけが書き直る（ほかの行・表見出しの「|+」は元の字のまま）
    assert.equal(
        serializeDoc({ type: 'doc', content: [table('温泉・コンビニ用')] }, source, initial),
        '{| class="wikitable"\n|+\n!区分\n!アイテム\n|-\n|安全 ◎\n|救急箱\n※提供なし\n|-\n| 現金 || 温泉・コンビニ用\n|}\n',
    );
});
