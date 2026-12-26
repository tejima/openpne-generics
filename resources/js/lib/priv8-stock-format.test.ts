import assert from 'node:assert/strict';
import test from 'node:test';
import { stockDate, stockNumber, stockSizeDiff, stockTrigger, stockUrl } from './priv8-stock-format.ts';

test('dates read like Japanese MediaWiki', () => {
    assert.equal(stockDate('2026-12-12', '22:50'), '2026年12月12日 (土) 22:50');
    assert.equal(stockDate(null, '22:50'), '');
});

test('sizes and their changes', () => {
    assert.equal(stockNumber(1234567), '1,234,567');
    assert.deepEqual(stockSizeDiff(56), { text: '+56', tone: 'pos', strong: false });
    assert.deepEqual(stockSizeDiff(-1200), { text: '−1,200', tone: 'neg', strong: true });
    assert.equal(stockSizeDiff(0).tone, 'null');
});

test('urls match the server', () => {
    assert.equal(stockUrl('Foo bar'), '/stock/Foo_bar');
    assert.equal(stockUrl('特別:検索'), `/stock/${encodeURIComponent('特別')}:${encodeURIComponent('検索')}`);
});

test('@, # and [[ start a completion, a numbered list does not', () => {
    assert.deepEqual(stockTrigger('こんにちは @てじ'), { kind: '@', query: 'てじ', from: 6 });
    assert.deepEqual(stockTrigger('参加 #設営'), { kind: '#', query: '設営', from: 3 });
    assert.equal(stockTrigger('# 番号'), null);
    assert.equal(stockTrigger('一行目\n#'), null);
    assert.deepEqual(stockTrigger('見て [[湖畔'), { kind: '[[', query: '湖畔', from: 3 });
    assert.equal(stockTrigger('mail@example'), null);
});
