import assert from 'node:assert/strict';
import test from 'node:test';
import { withoutSilent } from './priv8-flow-slot-silent.ts';
import type { SlotOccurrence } from './priv8-flow-slots.ts';

const occ = (start: string, end: string): SlotOccurrence => ({ slotId: 1, title: '定例', startsAt: start, endsAt: end });
const ms = (iso: string) => new Date(iso).getTime();
const a = occ('2026-12-24T22:00:00+09:00', '2026-12-24T23:00:00+09:00');
const b = occ('2026-12-31T22:00:00+09:00', '2026-12-31T23:00:00+09:00');

test('an occurrence that ended without a word leaves nothing', () => {
    const during = ms('2026-12-24T22:59:59+09:00');
    const end = ms('2026-12-24T23:00:00+09:00');
    assert.deepEqual(withoutSilent([a, b], during, [], true), [a, b]);
    assert.deepEqual(withoutSilent([a, b], end, [], true), [b]);
    // 前の書き込みと、終わりちょうどの書き込みは中に入らない
    assert.deepEqual(withoutSilent([a], end, ['2026-12-24T21:59:59+09:00', '2026-12-24T23:00:00+09:00'], true), []);
    assert.deepEqual(withoutSilent([a], end, ['2026-12-24T22:00:00+09:00'], true), [a]);
    // サーバーが「書き込みがあった」と言った回と、新しい書き込みを読み込んでいない間は消さない
    const spoken = { ...a, spoken: true };
    assert.deepEqual(withoutSilent([spoken], end, [], true), [spoken]);
    assert.deepEqual(withoutSilent([a], end, [], false), [a]);
});
