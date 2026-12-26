import assert from 'node:assert/strict';
import test from 'node:test';
import {
    addCategory,
    type FlowSection,
    moveCategory,
    moveChannel,
    removeCategory,
    renameCategory,
    stepCategory,
    stepChannel,
    toLayoutPayload,
    withUncategorized,
} from './priv8-flow-layout.ts';

const ch = (id: number) => ({ id, name: `g${id}`, imageUrl: null });
const sections = (): FlowSection[] => [
    { id: null, name: '', groups: [ch(1)] },
    { id: 10, name: 'はじめに', groups: [ch(2), ch(3)] },
    { id: 20, name: '趣味', groups: [ch(4)] },
];
const shape = (s: FlowSection[]) => s.map((x) => [x.id, x.groups.map((g) => g.id)]);

test('an uncategorized section is always first', () => {
    assert.deepEqual(shape(withUncategorized([{ id: 10, name: 'a', groups: [ch(2)] }])), [
        [null, []],
        [10, [2]],
    ]);
});

test('a channel moves within a section and across sections', () => {
    assert.deepEqual(shape(moveChannel(sections(), 2, 10, 2)), [
        [null, [1]],
        [10, [3, 2]],
        [20, [4]],
    ]);
    assert.deepEqual(shape(moveChannel(sections(), 1, 20, 0)), [
        [null, []],
        [10, [2, 3]],
        [20, [1, 4]],
    ]);
    // 知らない区画へは動かさない
    assert.deepEqual(shape(moveChannel(sections(), 1, 99, 0)), shape(sections()));
});

test('stepping past the edge of a section crosses into the neighbour', () => {
    assert.deepEqual(shape(stepChannel(sections(), 2, -1)), [
        [null, [1, 2]],
        [10, [3]],
        [20, [4]],
    ]);
    assert.deepEqual(shape(stepChannel(sections(), 3, 1)), [
        [null, [1]],
        [10, [2]],
        [20, [3, 4]],
    ]);
    assert.deepEqual(shape(stepChannel(sections(), 2, 1)), [
        [null, [1]],
        [10, [3, 2]],
        [20, [4]],
    ]);
    assert.deepEqual(shape(stepChannel(sections(), 1, -1)), shape(sections()));
});

test('categories reorder among themselves and never above the uncategorized section', () => {
    assert.deepEqual(shape(moveCategory(sections(), 20, 0)).map((x) => x[0]), [null, 20, 10]);
    assert.deepEqual(shape(stepCategory(sections(), 10, 1)).map((x) => x[0]), [null, 20, 10]);
    assert.deepEqual(shape(stepCategory(sections(), 10, -1)).map((x) => x[0]), [null, 10, 20]);
});

test('adding, renaming and removing categories', () => {
    const added = addCategory(sections(), '  仕事  ');
    assert.deepEqual(added.at(-1), { id: -1, name: '仕事', groups: [] });
    assert.equal(addCategory(added, '').at(-1)?.id, -2);
    assert.equal(addCategory(added, '').at(-1)?.name, 'カテゴリー');
    assert.equal(renameCategory(sections(), 20, 'アウトドア')[2]?.name, 'アウトドア');
    assert.deepEqual(shape(removeCategory(sections(), 10)), [
        [null, [1, 2, 3]],
        [20, [4]],
    ]);
});

test('the payload drops temporary ids', () => {
    assert.deepEqual(toLayoutPayload(addCategory(sections(), '仕事')), {
        uncategorized: [1],
        categories: [
            { id: 10, name: 'はじめに', groupIds: [2, 3] },
            { id: 20, name: '趣味', groupIds: [4] },
            { id: null, name: '仕事', groupIds: [] },
        ],
    });
});
