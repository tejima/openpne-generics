import assert from 'node:assert/strict';
import test from 'node:test';
import { atFirst, currentStep, eventDay, orphaned, plain, toBuild } from './plan.ts';
import type { BlueprintItem } from './types.ts';

const items: BlueprintItem[] = [
    { kind: 'name', value: '井戸の会', from: null },
    { kind: 'group', name: 'お知らせ', from: null },
    { kind: 'topic', group: 'お知らせ', title: 'ようこそ', content: '本文', from: null },
    { kind: 'event', group: '広場', title: '報告会', date: '2027-01-24', time: '14:00', from: null },
];
const all = new Set([0, 1, 2, 3]);

test('a post whose room is taken off, and is not there yet, is not built', () => {
    assert.deepEqual([...orphaned(items, all, ['広場'])], []);
    assert.deepEqual([...orphaned(items, new Set([0, 2, 3]), ['広場'])], [2]);
    assert.deepEqual(toBuild(items, all, []), [0, 1, 2]);
});

test('what stands already is not built again', () => {
    const built = items.map((item, i) => (i === 1 ? { ...item, result: { ok: true } } : i === 2 ? { ...item, result: { ok: false } } : item));
    assert.deepEqual(toBuild(built, new Set([0, 2, 3]), ['広場']), [0, 2, 3]);
});

test('one step at a time: the first thing not decided yet, and none once all is', () => {
    const decide = (n: number) => items.map((item, i) => (i < n ? { ...item, ...(i % 2 ? { later: true } : { result: { ok: true } }) } : item));
    assert.deepEqual([0, 1, 2, 3, 4].map((n) => currentStep(decide(n))), [0, 1, 2, 3, -1]);
    // 作らないと決めた部屋への書き込みは、選べない
    assert.deepEqual([...orphaned(decide(2), all, ['広場'])], [2]);
});

test('the day of an event says its weekday, wherever the reader is', () => {
    assert.equal(eventDay('2027-01-24', '14:00'), '1月24日（日）14:00');
    assert.equal(eventDay('2027-01-24'), '1月24日（日）');
});

test('an event nobody wrote about waits for the owner, and a page reads without its marks', () => {
    assert.deepEqual([...atFirst(items)], [0, 1, 2]);
    assert.equal(plain("== 活動 ==\n\n* '''井戸'''掘り\n* [[ツアー]]"), '活動\n・井戸掘り\n・ツアー');
});
