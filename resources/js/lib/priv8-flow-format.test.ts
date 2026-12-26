import assert from 'node:assert/strict';
import test from 'node:test';
import { parseFlowFormat, type FlowBlock, type FlowInline } from './priv8-flow-format.ts';

/** 木を短い字に直して比べる（字の部分は本文から切り出す） */
function show(body: string, blocks: FlowBlock[]): string {
    const chars = [...body];
    const inl = (nodes: FlowInline[]): string =>
        nodes
            .map((n) => {
                if (n.t === 'text') return chars.slice(n.from, n.to).join('');
                if (n.t === 'code') return `<code>${n.text}</code>`;
                return `<${n.t}>${inl(n.children)}</${n.t}>`;
            })
            .join('');
    return blocks.map((b) => (b.t === 'codeblock' ? `[pre:${b.text}]` : b.t === 'quote' ? `[quote:${inl(b.children)}]` : `[p:${inl(b.children)}]`)).join('');
}
const fmt = (body: string, mentions: { offset: number; length: number }[] = []) => show(body, parseFlowFormat(body, mentions));

test('the seven Discord styles', () => {
    assert.equal(fmt('**太字** *斜体* ~~取消~~ `コード` ||秘密||'), '[p:<bold>太字</bold> <italic>斜体</italic> <strike>取消</strike> <code>コード</code> <spoiler>秘密</spoiler>]');
    assert.equal(fmt('前\n```js\nconst a = 1;\n**そのまま**\n```\n後'), '[p:前][pre:const a = 1;\n**そのまま**][p:後]');
    assert.equal(fmt('> 一行目\n> **二行目**\n本文'), '[quote:一行目\n<bold>二行目</bold>][p:本文]');
});

test('styles nest, and three stars are bold and italic', () => {
    assert.equal(fmt('***両方***'), '[p:<bold><italic>両方</italic></bold>]');
    assert.equal(fmt('||**太字の秘密**||'), '[p:<spoiler><bold>太字の秘密</bold></spoiler>]');
});

test('unclosed or spaced markers stay as typed, and a backslash keeps a marker', () => {
    assert.equal(fmt('2 * 3 * 4'), '[p:2 * 3 * 4]');
    assert.equal(fmt('**閉じない'), '[p:**閉じない]');
    assert.equal(fmt('\\*斜体でない\\*'), '[p:*斜体でない*]');
    assert.equal(fmt('a > b'), '[p:a > b]');
});

test('a mention or a URL holding a marker is not cut', () => {
    // @*星* という名前のメンション（位置は文字で数える）
    assert.equal(fmt('@*星* さん **よろしく**', [{ offset: 0, length: 4 }]), '[p:@*星* さん <bold>よろしく</bold>]');
    assert.equal(fmt('https://example.com/a*b*c と *ここ*'), '[p:https://example.com/a*b*c と <italic>ここ</italic>]');
});

test('positions count characters, not UTF-16 units', () => {
    const body = '😀 **太字** @花子';
    const blocks = parseFlowFormat(body, [{ offset: 9, length: 3 }]);
    assert.equal(show(body, blocks), '[p:😀 <bold>太字</bold> @花子]');
    const last = (blocks[0] as { children: FlowInline[] }).children.at(-1)!;
    assert.deepEqual(last, { t: 'text', from: 8, to: 12 });
});
