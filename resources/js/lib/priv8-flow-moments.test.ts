import assert from 'node:assert/strict';
import test from 'node:test';
import { type KitMoment, mixMarks, stackMoments } from './priv8-flow-moments.ts';
import type { SlotMark } from './priv8-flow-slots.ts';

const moment = (key: string, at: string): KitMoment => ({ key, kind: 'form', at, href: '/forms/1', title: key, text: key, detail: null, action: '見る' });
const slot = (key: string, at: string): SlotMark => ({ key, kind: 'end', at, occurrence: { slotId: 1, title: '会議', startsAt: at, endsAt: at } });

test('枠の線と節目を時刻の順に混ぜ、同じ時刻なら枠の線が先', () => {
    // 時差の書き方が違っても、時刻で比べる
    const mixed = mixMarks([slot('s1', '2026-12-25T12:00:00Z'), slot('s2', '2026-12-25T14:00:00Z')], [moment('a', '2026-12-25T21:00:00+09:00'), moment('b', '2026-12-25T13:00:00Z')]);
    assert.deepEqual(mixed.map((m) => m.key), ['s1', 'a', 'b', 's2']);
});

test('続いた節目はひとまとめにし、枠の線をまたいではまとめない', () => {
    const marks = [moment('a', '1'), moment('b', '2'), slot('s', '3'), moment('c', '4')];
    assert.deepEqual(stackMoments(marks).map((m) => (Array.isArray(m) ? m.map((x) => x.key) : m.key)), [['a', 'b'], 's', ['c']]);
});
