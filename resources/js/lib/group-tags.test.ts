import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { applyGroupTagPick, detectGroupTagTrigger, groupTagCandidates, splitGroupTags, type GroupTagGroup } from './group-tags.ts';

// The cases App\Support\GroupTags is pinned to as well (tests/Unit/Support/GroupTagsTest.php).
const shared = JSON.parse(readFileSync(new URL('../../../tests/Fixtures/group-tags-cases.json', import.meta.url), 'utf8')) as {
    groups: GroupTagGroup[];
    cases: { text: string; ranges: { groupId: number; offset: number; length: number; label?: string }[] }[];
};

function ranges(text: string, groups: GroupTagGroup[]) {
    let offset = 0;
    const found: { groupId: number; offset: number; length: number; label?: string }[] = [];
    for (const segment of splitGroupTags(text, groups)) {
        const length = Array.from(segment.value).length;
        if (segment.type === 'group') {
            found.push({ groupId: segment.groupId, offset, length, ...(segment.label !== undefined ? { label: segment.label } : {}) });
        }
        offset += length;
    }

    return found;
}

for (const { text, ranges: expected } of shared.cases) {
    test(`shared case: ${JSON.stringify(text)}`, () => {
        assert.deepEqual(ranges(text, shared.groups), expected);
    });
}

test('the segments put the text back together unchanged', () => {
    for (const { text } of shared.cases) {
        assert.equal(
            splitGroupTags(text, shared.groups)
                .map((segment) => segment.value)
                .join(''),
            text,
        );
    }
});

test('with no groups the text is one plain run', () => {
    assert.deepEqual(splitGroupTags('#ab', []), [{ type: 'text', value: '#ab' }]);
});

test('a trigger opens at a marker after whitespace and closes at the next space', () => {
    assert.deepEqual(detectGroupTagTrigger('見て #mak', 7), { start: 3, end: 7, query: 'mak' });
    assert.deepEqual(detectGroupTagTrigger('＃', 1), { start: 0, end: 1, query: '' });
    assert.equal(detectGroupTagTrigger('a#b', 3), null);
    assert.equal(detectGroupTagTrigger('#ab x', 5), null);
});

test('candidates contain the query, names starting with it first', () => {
    const groups = [
        { id: 1, name: 'priv8 運営' },
        { id: 2, name: '運営会議' },
        { id: 3, name: '雑談' },
    ];
    assert.deepEqual(
        groupTagCandidates(groups, '運営').map((group) => group.id),
        [2, 1],
    );
    assert.deepEqual(
        groupTagCandidates(groups, 'PRIV').map((group) => group.id),
        [1],
    );
});

test('a pick writes the full name, keeps the marker typed, and ends with a space', () => {
    const value = 'hi ＃mak!';
    const trigger = detectGroupTagTrigger(value, 7);
    assert.ok(trigger);
    assert.deepEqual(applyGroupTagPick(value, trigger, { id: 3, name: 'campground 運営' }), { value: 'hi ＃campground 運営 !', caret: 18 });
});

test('priv8: an @name links a member, and the two markers never cross', () => {
    const targets = [
        { id: 1, name: '花子' },
        { id: 7, name: '花子', href: '/m7', marker: '@' as const },
    ];
    assert.deepEqual(splitGroupTags('@花子 と #花子 と a@花子', targets), [
        { type: 'group', groupId: 7, value: '@花子', href: '/m7' },
        { type: 'text', value: ' と ' },
        { type: 'group', groupId: 1, value: '#花子' },
        { type: 'text', value: ' と a@花子' },
    ]);
});

test('priv8: a former name links but is never offered as a candidate', () => {
    const groups: GroupTagGroup[] = [
        { id: 1, name: 'road-to-2027', current: 'Road to 2027' },
        { id: 1, name: 'Road to 2027' },
    ];
    assert.deepEqual(
        groupTagCandidates(groups, 'road').map((g) => g.name),
        ['Road to 2027'],
    );
});

test('priv8: an unlisted group still links but is never a candidate', () => {
    const groups: GroupTagGroup[] = [
        { id: 1, name: 'Admins', unlisted: true },
        { id: 2, name: 'Admin Help' },
    ];
    assert.deepEqual(groupTagCandidates(groups, 'admin').map((group) => group.id), [2]);
    assert.deepEqual(splitGroupTags('#Admins です', groups).filter((s) => s.type === 'group').map((s) => s.value), ['#Admins']);
});
