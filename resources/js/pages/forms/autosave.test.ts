import assert from 'node:assert/strict';
import { test } from 'node:test';
import { DocSaver, type DocPatch, type SendResult } from './autosave.ts';

type Result = SendResult<string, string>;

/** タイマーを手で進めるための小道具 */
function manualTimers() {
    let next: (() => void) | null = null;

    return {
        setTimer: (fn: () => void) => {
            next = fn;
            return 1;
        },
        clearTimer: () => {
            next = null;
        },
        fire: () => {
            const fn = next;
            next = null;
            fn?.();
        },
        pending: () => next !== null,
    };
}

/** 呼ばれた引数を覚え、用意した返事を順に返す送り手 */
function sender(...answers: Array<Result | Error | Promise<Result>>) {
    const calls: Array<[DocPatch, number]> = [];
    const send = (patch: DocPatch, version: number): Promise<Result> => {
        calls.push([patch, version]);
        const answer = answers.shift();
        if (answer instanceof Error) {
            return Promise.reject(answer);
        }
        if (answer instanceof Promise) {
            return answer;
        }

        return Promise.resolve(answer ?? { kind: 'saved', version: version + 1, saved: 'ok' });
    };

    return { send, calls };
}

const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

test('sends the merged changes once the typing pauses, then counts the version up', async () => {
    const timers = manualTimers();
    const { send, calls } = sender();
    const statuses: string[] = [];
    const saver = new DocSaver({ version: 3, send, onStatus: (s) => statuses.push(s), ...timers });

    saver.change({ title: 'a' });
    saver.change({ title: 'ab', content: '{}' });
    assert.equal(calls.length, 0);
    timers.fire();
    await settle();

    assert.deepEqual(calls, [[{ title: 'ab', content: '{}' }, 3]]);
    assert.equal(saver.currentVersion, 4);
    assert.deepEqual(statuses, ['pending', 'saving', 'saved']);
    assert.equal(saver.dirty, false);
});

test('keeps changes made while a save is in flight and sends them right after', async () => {
    const timers = manualTimers();
    let resolveFirst: (r: Result) => void = () => {};
    const first = new Promise<Result>((resolve) => (resolveFirst = resolve));
    const { send, calls } = sender(first);
    const saver = new DocSaver({ version: 1, send, onStatus: () => {}, ...timers });

    saver.change({ content: 'one' });
    timers.fire();
    saver.change({ content: 'two' });
    timers.fire();
    assert.equal(calls.length, 1);

    resolveFirst({ kind: 'saved', version: 2, saved: 'ok' });
    await settle();
    await settle();

    assert.equal(calls.length, 2);
    assert.deepEqual(calls[1], [{ content: 'two' }, 2]);
    assert.equal(saver.currentVersion, 3);
});

test('stops on a conflict, keeps the unsaved change, and overwrites from the latest version on request', async () => {
    const timers = manualTimers();
    const { send, calls } = sender({ kind: 'conflict', latest: 'theirs' });
    const conflicts: string[] = [];
    const saver = new DocSaver({ version: 5, send, onStatus: () => {}, onConflict: (latest) => conflicts.push(latest), ...timers });

    saver.change({ content: 'mine' });
    timers.fire();
    await settle();

    assert.deepEqual(conflicts, ['theirs']);
    assert.equal(saver.currentStatus, 'conflict');
    saver.change({ title: 'still typing' });
    assert.equal(timers.pending(), false);

    await saver.overwrite(9, { content: 'mine' });
    assert.deepEqual(calls[1], [{ content: 'mine', title: 'still typing' }, 9]);
    assert.equal(saver.currentVersion, 10);
    assert.equal(saver.currentStatus, 'saved');
});

test('drops the unsaved change when the latest version is adopted', async () => {
    const timers = manualTimers();
    const { send } = sender({ kind: 'conflict', latest: 'theirs' });
    const saver = new DocSaver({ version: 1, send, onStatus: () => {}, ...timers });

    saver.change({ content: 'mine' });
    timers.fire();
    await settle();
    saver.adopt(7);

    assert.equal(saver.dirty, false);
    assert.equal(saver.currentVersion, 7);
    assert.equal(saver.currentStatus, 'saved');
});

test('retries after a network error', async () => {
    const timers = manualTimers();
    const { send, calls } = sender(new Error('offline'));
    const saver = new DocSaver({ version: 1, send, onStatus: () => {}, ...timers });

    saver.change({ content: 'x' });
    timers.fire();
    await settle();
    assert.equal(saver.currentStatus, 'error');
    assert.equal(timers.pending(), true);

    timers.fire();
    await settle();
    assert.deepEqual(calls[1], [{ content: 'x' }, 1]);
    assert.equal(saver.currentStatus, 'saved');
});
