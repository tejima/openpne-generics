import assert from 'node:assert/strict';
import test from 'node:test';
import { liveToast, mergeLive } from './live.ts';

test('the toast names who changed what, newest first, and counts the rest', () => {
    assert.equal(liveToast([]), null);
    assert.equal(liveToast([{ who: '花子', name: '発電機A', action: 'move' }]), '花子さんが 発電機A を動かしました');
    assert.equal(liveToast([{ who: null, name: '', action: 'create' }, { who: '太郎', name: 'x', action: 'delete' }]), 'だれかが 名前のない場所 を置きました（ほか 1 件）');
    assert.equal(liveToast([{ who: '花子', name: '受付', action: 'something-new' }]), '花子さんが 受付 を変えました');
});

test('the server list wins, and only a selected item that is gone from the server stays', () => {
    const key = (x: { id: number }) => String(x.id);
    const local = [{ id: 1, v: 'mine' }, { id: 2, v: 'old' }, { id: 3, v: 'gone-but-selected' }];
    const remote = [{ id: 1, v: 'theirs' }, { id: 2, v: 'new' }, { id: 4, v: 'added' }];
    assert.deepEqual(mergeLive(remote, local, key, new Set()), remote);
    assert.deepEqual(mergeLive(remote, local, key, new Set(['1', '3'])), [
        { id: 1, v: 'theirs' },
        { id: 2, v: 'new' },
        { id: 4, v: 'added' },
        { id: 3, v: 'gone-but-selected' },
    ]);
});
