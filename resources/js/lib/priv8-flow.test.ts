import assert from 'node:assert/strict';
import test from 'node:test';
import { channelMark, dayLabel, draftGroupIds, groupRuns, highlightParts, keepAround, loadDraft, matchChannels, neighborChannel, saveDraft, searchWords, mergeMessages, bodyWithoutChoices, settleChoices, showWhenFolded, splitMentions, titlePrefix, type FlowMessage } from './priv8-flow.ts';

const author = (id: number) => ({ id, name: `m${id}`, imageUrl: null, avatarColor: null, isAi: false });
const msg = (id: number, who: number, at: string): FlowMessage => ({ id, body: 'x', createdAt: at, cursor: String(id), author: author(who), images: [], reactions: [] });

test('the same author within seven minutes stays in one run, a new day or a gap starts another', () => {
    const runs = groupRuns([
        msg(1, 1, '2026-12-01T10:00:00'),
        msg(2, 1, '2026-12-01T10:06:00'),
        msg(3, 1, '2026-12-01T10:20:00'),
        msg(4, 2, '2026-12-01T10:21:00'),
        msg(5, 2, '2026-12-02T09:00:00'),
    ]);
    assert.deepEqual(runs.map((r) => [r.newDay, r.messages.map((m) => m.id)]), [
        [true, [1, 2]],
        [false, [3]],
        [false, [4]],
        [true, [5]],
    ]);
});

test('merging keeps one copy of each message in time order', () => {
    const merged = mergeMessages([msg(1, 1, '2026-12-01T10:00:00'), msg(2, 1, '2026-12-01T10:01:00')], [msg(2, 1, '2026-12-01T10:01:00'), msg(3, 2, '2026-12-01T10:02:00')]);
    assert.deepEqual(merged.map((m) => m.id), [1, 2, 3]);
});

test('only the messages around the one being read are kept', () => {
    const list = Array.from({ length: 10 }, (_, i) => msg(i + 1, 1, `2026-12-01T10:00:0${i}`));
    const kept = (at: number | null, max = 4) => {
        const r = keepAround(list, at, max);
        return [r.messages.map((m) => m.id), r.cutOlder, r.cutNewer];
    };
    assert.deepEqual(kept(5), [[3, 4, 5, 6], true, true]);
    // 端に近いときは、その端から
    assert.deepEqual(kept(1), [[1, 2, 3, 4], false, true]);
    assert.deepEqual(kept(10), [[7, 8, 9, 10], true, false]);
    // 見ているものが分からないときは、新しい側
    assert.deepEqual(kept(null), [[7, 8, 9, 10], true, false]);
    assert.deepEqual(kept(99), [[7, 8, 9, 10], true, false]);
    // 上限までなら、そのまま
    assert.equal(keepAround(list, 5, 10).messages, list);
});

test('days read as today, yesterday, then the date', () => {
    const now = new Date('2026-12-02T12:00:00');
    assert.equal(dayLabel('2026-12-02T08:00:00', now), '今日');
    assert.equal(dayLabel('2026-12-01T23:00:00', now), '昨日');
    assert.equal(dayLabel('2026-11-20T08:00:00', now), '2026年11月20日');
});

test('mentions are cut out by code points', () => {
    assert.deepEqual(splitMentions('😀@花子 さん', [{ offset: 1, length: 3 }]), [
        { text: '😀', mention: false },
        { text: '@花子', mention: true },
        { text: ' さん', mention: false },
    ]);
    assert.deepEqual(splitMentions('abc', [{ offset: 5, length: 2 }]), [{ text: 'abc', mention: false }]);
});

test('a channel is marked unread unless it is open or muted, and mentions show even when muted', () => {
    const u = (unread: number, mentions: number, muted = false) => ({ id: 1, unread, mentions, muted });
    assert.deepEqual(channelMark(undefined, false), { unread: false, mentions: 0 });
    assert.deepEqual(channelMark(u(3, 0), false), { unread: true, mentions: 0 });
    assert.deepEqual(channelMark(u(3, 1), true), { unread: false, mentions: 0 });
    // 何も通知しないチャンネルは、メンションの数も出さない
    assert.deepEqual(channelMark(u(3, 2), false, true).mentions, 0);
    assert.deepEqual(channelMark(u(3, 0, true), false), { unread: false, mentions: 0 });
    assert.deepEqual(channelMark(u(3, 2, true), false), { unread: false, mentions: 2 });
});

test('a folded category still shows the open channel and the ones with something unread', () => {
    assert.equal(showWhenFolded({ unread: false, mentions: 0 }, false), false);
    assert.equal(showWhenFolded({ unread: false, mentions: 0 }, true), true);
    assert.equal(showWhenFolded({ unread: true, mentions: 0 }, false), true);
    assert.equal(showWhenFolded({ unread: false, mentions: 1 }, false), true);
});

test('a reply always opens a new run, even from the same author a minute later', () => {
    const reply = { ...msg(2, 1, '2026-12-01T10:01:00'), inReplyTo: { deleted: true as const } };
    const runs = groupRuns([msg(1, 1, '2026-12-01T10:00:00'), reply, msg(3, 1, '2026-12-01T10:02:00')]);
    assert.deepEqual(runs.map((r) => r.messages.map((m) => m.id)), [[1], [2, 3]]);
});

test('the unread line cuts a run and is marked on the run it opens', () => {
    const runs = groupRuns([msg(1, 1, '2026-12-01T10:00:00'), msg(2, 1, '2026-12-01T10:01:00'), msg(3, 1, '2026-12-01T10:02:00')], 2);
    assert.deepEqual(runs.map((r) => [r.unreadLine, r.messages.map((m) => m.id)]), [
        [false, [1]],
        [true, [2, 3]],
    ]);
});

test('search words leave out from:/after:/before: and full-width spaces split', () => {
    assert.deepEqual(searchWords('海　釣り from:花子 after:2026-12-01'), ['海', '釣り']);
});

test('search hits are cut out case-insensitively, longer words first', () => {
    assert.deepEqual(highlightParts('Flow と flowchart', ['flow', 'flowchart']), [
        { text: 'Flow', hit: true },
        { text: ' と ', hit: false },
        { text: 'flowchart', hit: true },
    ]);
    assert.deepEqual(highlightParts('a.b', ['.']), [
        { text: 'a', hit: false },
        { text: '.', hit: true },
        { text: 'b', hit: false },
    ]);
});

const memoryStore = () => {
    const data = new Map<string, string>();
    return {
        getItem: (k: string) => data.get(k) ?? null,
        setItem: (k: string, v: string) => void data.set(k, v),
        removeItem: (k: string) => void data.delete(k),
        get length() {
            return data.size;
        },
        key: (i: number) => [...data.keys()][i] ?? null,
        clear: () => data.clear(),
    };
};

test('drafts are kept per channel and dropped once empty', () => {
    const store = memoryStore();
    saveDraft(store, 3, { body: 'こんにちは @花子', mentions: [{ memberId: 7, label: '花子', start: 6 }] });
    saveDraft(store, 5, { body: 'x', mentions: [] });
    assert.deepEqual(loadDraft(store, 3), { body: 'こんにちは @花子', mentions: [{ memberId: 7, label: '花子', start: 6 }] });
    assert.equal(loadDraft(store, 4), null);
    assert.deepEqual([...draftGroupIds(store)].sort(), [3, 5]);
    saveDraft(store, 5, { body: '  ', mentions: [] });
    assert.deepEqual([...draftGroupIds(store)], [3]);
    store.setItem('priv8.flow.draft.9', '{broken');
    assert.equal(loadDraft(store, 9), null);
});

test('the tab title counts mentions first, then marks unread channels, but not the open one', () => {
    const u = (id: number, unread: number, mentions: number, muted = false) => ({ id, unread, mentions, muted });
    assert.equal(titlePrefix([], 1), '');
    assert.equal(titlePrefix([u(1, 5, 2)], 1), '');
    assert.equal(titlePrefix([u(2, 5, 0)], 1), '• ');
    assert.equal(titlePrefix([u(2, 5, 0, true)], 1), '');
    assert.equal(titlePrefix([u(2, 5, 1), u(3, 1, 2)], 1), '(3) ');
});

test('Alt+arrows walk the channels and stop at the ends; with shift only unread ones count', () => {
    assert.equal(neighborChannel([1, 2, 3], 2, 1), 3);
    assert.equal(neighborChannel([1, 2, 3], 3, 1), null);
    assert.equal(neighborChannel([1, 2, 3], 1, -1), null);
    assert.equal(neighborChannel([1, 2, 3, 4], 1, 1, new Set([4])), 4);
    assert.equal(neighborChannel([1, 2, 3, 4], 4, -1, new Set([9])), null);
});

test('the channel switcher puts names starting with the query first', () => {
    const list = [{ name: 'random' }, { name: 'general' }, { name: 'gen-ai' }];
    assert.deepEqual(matchChannels(list, 'gen').map((c) => c.name), ['general', 'gen-ai']);
    assert.deepEqual(matchChannels(list, 'an').map((c) => c.name), ['random']);
    assert.equal(matchChannels(list, '').length, 3);
});

test('choices: the appended lines leave the body, and an arriving answer closes the buttons', () => {
    const choices = { options: ['1. 土曜', '2. 日曜'], allowed: null, suffix: '\n\n・1. 土曜\n・2. 日曜', canAnswer: true, answer: null };
    const q: FlowMessage = { ...msg(1, 9, '2026-12-23T10:00:00Z'), body: '集合は？\n\n・1. 土曜\n・2. 日曜', choices };
    assert.equal(bodyWithoutChoices(q), '集合は？');
    assert.equal(bodyWithoutChoices({ ...q, choices: { ...choices, suffix: null } }), q.body);

    const ref = { deleted: false as const, id: 1, cursor: '1', author: q.author, excerpt: '', thumbnailUrl: null };
    // 選択肢でない返信では閉じない
    const chat: FlowMessage = { ...msg(2, 3, '2026-12-23T10:01:00Z'), body: 'どっちでも', inReplyTo: ref };
    assert.equal(settleChoices([q, chat])[0]?.choices?.answer, null);

    const answer: FlowMessage = { ...msg(3, 3, '2026-12-23T10:02:00Z'), body: '2. 日曜', inReplyTo: ref };
    const [closed] = mergeMessages([q, chat], [answer]);
    assert.deepEqual(closed?.choices?.answer, { index: 1, memberId: 3, memberName: 'm3', messageId: 3 });
    assert.equal(closed?.choices?.canAnswer, false);
    // 押せる人が決まっていて、ほかの人が同じ文字を書いても閉じない
    assert.equal(settleChoices([{ ...q, choices: { ...choices, allowed: [7] } }, answer])[0]?.choices?.answer, null);
});
