import assert from 'node:assert/strict';
import { test } from 'node:test';
import { canRaise, canWithdraw, countLabel, shiftOf, type ShiftItem } from './priv8-flow-shifts.ts';

const item = (over: Partial<ShiftItem> = {}): ShiftItem => ({
    slotId: 1,
    scheduledAt: '2026-12-26T10:00:00+09:00',
    startsAt: '2026-12-26T10:00:00+09:00',
    endsAt: '2026-12-26T12:00:00+09:00',
    title: '受付',
    rota: null,
    min: 4,
    max: null,
    confirmed: 2,
    pending: 0,
    short: 2,
    started: false,
    ended: false,
    mine: null,
    canSteward: false,
    signups: [],
    ...over,
});

test('countLabel shows the count and what is short', () => {
    assert.equal(countLabel(item()), '受付 2/4 人・あと 2 人');
    assert.equal(countLabel(item({ max: 5, confirmed: 4, short: 0 })), '受付 4/5 人');
    assert.equal(countLabel(item({ min: 0, short: 0 })), '受付 2 人');
});

test('canRaise stops at the max, after signing up and after the end', () => {
    assert.equal(canRaise(item()), true);
    assert.equal(canRaise(item({ max: 3, confirmed: 2, pending: 1 })), false);
    assert.equal(canRaise(item({ mine: 'declined' })), false);
    assert.equal(canRaise(item({ ended: true })), false);
});

test('canWithdraw only for pending or confirmed', () => {
    assert.equal(canWithdraw(item({ mine: 'pending' })), true);
    assert.equal(canWithdraw(item({ mine: 'confirmed' })), true);
    assert.equal(canWithdraw(item({ mine: 'refused' })), false);
    assert.equal(canWithdraw(item({ mine: 'confirmed', ended: true })), false);
});

test('shiftOf matches the occurrence by its scheduled start, whatever the offset', () => {
    const board = [item()];
    assert.equal(shiftOf(board, 1, '2026-12-26T01:00:00Z'), board[0]);
    assert.equal(shiftOf(board, 2, '2026-12-26T01:00:00Z'), null);
    assert.equal(shiftOf(board, 1, undefined), null);
});
