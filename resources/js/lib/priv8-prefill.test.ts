import assert from 'node:assert/strict';
import { test } from 'node:test';
import { prefillFromQuery } from './priv8-prefill.ts';

test('prefillFromQuery reads the title and the body from the query', () => {
    const search = '?title=%E7%99%BA%E9%9B%BB%E6%A9%9F&body=https%3A%2F%2Fsns.example%2Fmap%2F1%3Ff%3D2%0A';
    assert.equal(prefillFromQuery('title', search), '発電機');
    assert.equal(prefillFromQuery('body', search), 'https://sns.example/map/1?f=2\n');
    assert.equal(prefillFromQuery('body', ''), '');
});

test('prefillFromQuery cuts what is too long', () => {
    assert.equal(prefillFromQuery('title', `?title=${'a'.repeat(300)}`).length, 100);
});
