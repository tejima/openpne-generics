import assert from 'node:assert/strict';
import test from 'node:test';
import { badgeLabel, dummyAvatar, dummyLandscape, staggerRows } from './priv8-basic-page.ts';

test('faces alternate between rows of four and five', () => {
    const ids = Array.from({ length: 12 }, (_, i) => i);
    assert.deepEqual(staggerRows(ids).map((r) => r.length), [4, 5, 3]);
    assert.deepEqual(staggerRows(ids.slice(0, 9)).map((r) => r.length), [4, 5]);
    assert.deepEqual(staggerRows([]), []);
});

test('every id gets one of the twelve dummy pictures, the same one each time', () => {
    assert.equal(dummyAvatar(1), '/priv8/dummy/avatar-02.jpg');
    assert.equal(dummyAvatar(12), '/priv8/dummy/avatar-01.jpg');
    assert.equal(dummyLandscape(5), dummyLandscape(5));
    assert.match(dummyLandscape(5, 'member'), /^\/priv8\/dummy\/landscape-(0[1-9]|1[0-2])\.jpg$/);
});

test('badges cap at 99+', () => {
    assert.equal(badgeLabel(3), '3');
    assert.equal(badgeLabel(120), '99+');
});
