import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { cachedKitCard, kitLinkOf, loadKitCard, showsOwnUrl } from './priv8-kit-links.ts';

const ORIGIN = 'https://priv8.example';
const realFetch = globalThis.fetch;
afterEach(() => {
    globalThis.fetch = realFetch;
});

/** /kit/cards の代わり。尋ねられた道の一覧を残し、answer の答えを返す */
function serve(answer: (path: string) => unknown): string[][] {
    const asked: string[][] = [];
    globalThis.fetch = (async (url: string) => {
        const paths = new URL(url, ORIGIN).searchParams.getAll('href[]');
        asked.push(paths);

        return new Response(JSON.stringify({ cards: Object.fromEntries(paths.map((p) => [p, answer(p)])) }));
    }) as unknown as typeof fetch;

    return asked;
}

test('one form, map, Stock page or ticket of ours is a kit link', () => {
    assert.deepEqual(kitLinkOf(`${ORIGIN}/forms/3`, ORIGIN), { kind: 'form', path: '/forms/3' });
    assert.deepEqual(kitLinkOf('/map/4/', ORIGIN), { kind: 'map', path: '/map/4' });
    assert.deepEqual(kitLinkOf('/tickets/5', ORIGIN), { kind: 'ticket', path: '/tickets/5' });
    // 名前を変える前の Stock のリンク
    assert.deepEqual(kitLinkOf('/wiki/A', ORIGIN), { kind: 'stock', path: '/wiki/A' });
    assert.equal(kitLinkOf('/docs/6', ORIGIN), null);
    assert.deepEqual(kitLinkOf('/stock/持ち物#水', ORIGIN), { kind: 'stock', path: '/stock/%E6%8C%81%E3%81%A1%E7%89%A9' });
});

test('other pages, other sites and places inside a map are not', () => {
    for (const href of ['/forms', '/forms/0', '/forms/3/edit', '/forms/3?x=1', '/map/3?f=5', '/map/3?note=1', '/tickets/mine', '/stock', '/stock/', '/stock/A?action=edit', '/diary/3', 'https://other.example/forms/3', 'http://[', `/stock/${'a'.repeat(2001)}`]) {
        assert.equal(kitLinkOf(href, ORIGIN), null, href);
    }
});

test('a link shows its own url even where only one side is encoded', () => {
    assert.equal(showsOwnUrl(`${ORIGIN}/stock/水`, `${ORIGIN}/stock/%E6%B0%B4`), true);
    assert.equal(showsOwnUrl(`${ORIGIN}/forms/3`, `${ORIGIN}/forms/4`), false);
    assert.equal(showsOwnUrl('こちら', `${ORIGIN}/forms/3`), false);
});

test('links drawn together are asked once, and an answer is reused, then asked again when old', async () => {
    const asked = serve((path) => (path === '/forms/1' ? { title: '忘年会' } : null));
    const [form, again, map] = await Promise.all([loadKitCard('/forms/1'), loadKitCard('/forms/1'), loadKitCard('/map/1')]);
    assert.deepEqual(asked, [['/forms/1', '/map/1']]);
    assert.equal(form?.title, '忘年会');
    assert.equal(again, form);
    assert.equal(map, null);

    await loadKitCard('/forms/1');
    assert.equal(asked.length, 1);
    await loadKitCard('/forms/1', Date.now() + 60_000);
    assert.equal(asked.length, 2);
});

test('long lists are split by count and by length', async () => {
    const asked = serve(() => null);
    await Promise.all(Array.from({ length: 60 }, (_, i) => loadKitCard(`/map/${100 + i}`)));
    assert.deepEqual(asked.map((paths) => paths.length), [50, 10]);

    asked.length = 0;
    const long = encodeURIComponent('長い題'.repeat(20));
    await Promise.all(Array.from({ length: 12 }, (_, i) => loadKitCard(`/stock/${long}${i}`)));
    assert.equal(asked.flat().length, 12);
    assert.ok(asked.length > 1);
});

test('a failure keeps the old answer, or none, and is asked again next time', async () => {
    serve(() => ({ title: '前の題' }));
    await loadKitCard('/tickets/9');
    globalThis.fetch = (async () => new Response('', { status: 500 })) as typeof fetch;
    assert.equal((await loadKitCard('/tickets/9', Date.now() + 60_000))?.title, '前の題');
    assert.equal(await loadKitCard('/tickets/10'), undefined);
    assert.equal(cachedKitCard('/tickets/10'), undefined);

    serve(() => null);
    assert.equal(await loadKitCard('/tickets/10'), null);
});
