import assert from 'node:assert/strict';
import { test } from 'node:test';
import { minutesLeft } from './left.ts';

test('締め切りまでの分は切り上げ、0 にはしない', () => {
    const at = '2027-01-04T02:35:00Z';
    assert.equal(minutesLeft(at, Date.parse('2027-01-04T02:00:30Z')), 35);
    assert.equal(minutesLeft(at, Date.parse('2027-01-04T02:35:10Z')), 1);
});
