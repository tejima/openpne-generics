import assert from 'node:assert/strict';
import { test } from 'node:test';
import { customMenuSlot, isActiveLink } from './priv8-nav-menu.ts';

test('the categories sit after notifications, else before member search, else at the end', () => {
    assert.equal(customMenuSlot(['/dashboard', '/notifications', '/member/search', '/member/config']), 1);
    assert.equal(customMenuSlot(['/dashboard', '/member/search', '/member/config']), 0);
    assert.equal(customMenuSlot(['/member/search']), -1);
    assert.equal(customMenuSlot(['/dashboard', '/member/config']), 1);
    assert.equal(customMenuSlot([]), -1);
});

test('only an inside link can be the current page, at a path boundary', () => {
    const docs = { label: '持ち物', url: '/docs/1', external: false };
    assert.equal(isActiveLink(docs, '/docs/1'), true);
    assert.equal(isActiveLink(docs, '/docs/12'), false);
    assert.equal(isActiveLink(docs, '/docs/1?x=1'), true);
    assert.equal(isActiveLink({ label: 'x', url: 'https://example.com/docs/1', external: true }, '/docs/1'), false);
    assert.equal(isActiveLink({ label: 'top', url: '/', external: false }, '/anything'), false);
});
