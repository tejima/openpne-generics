import assert from 'node:assert/strict';
import test from 'node:test';
import { bandOf, bannerDate, closingOf, eventHours, eventsAhead, writeUpDraft, insideBefore, insideSlot, joinOccurrences, marksOf, type SlotClosing, trailingMarks, phaseOf, untilLabel, volumesToAsk, type SlotOccurrence } from './priv8-flow-slots.ts';
import { groupRuns, type FlowMessage } from './priv8-flow.ts';

const occ = (start: string, end: string, slotId = 1): SlotOccurrence => ({ slotId, title: '定例', startsAt: start, endsAt: end });
const ms = (iso: string) => new Date(iso).getTime();
const author = { id: 1, name: 'm1', imageUrl: null, avatarColor: null, isAi: false };
const msg = (id: number, at: string): FlowMessage => ({ id, body: 'x', createdAt: at, cursor: String(id), author, images: [], reactions: [] });

const a = occ('2026-12-24T22:00:00+09:00', '2026-12-24T23:00:00+09:00');
const b = occ('2026-12-31T22:00:00+09:00', '2026-12-31T23:00:00+09:00');

test('上の帯は、始まる前は次、始まったら「いま」、終わったら次の回', () => {
    assert.deepEqual(bandOf([a, b], ms('2026-12-24T21:00:00+09:00')), { kind: 'next', occurrence: a });
    assert.deepEqual(bandOf([a, b], ms('2026-12-24T22:00:00+09:00')), { kind: 'current', occurrence: a });
    assert.deepEqual(bandOf([a, b], ms('2026-12-24T23:00:00+09:00')), { kind: 'next', occurrence: b });
    assert.equal(bandOf([a], ms('2026-12-25T00:00:00+09:00')), null);
});

test('線は過ぎた開始・終わりだけ、時刻の順（同じ時刻なら終わりが先）', () => {
    assert.deepEqual(marksOf([a], ms('2026-12-24T21:59:59+09:00')), []);
    assert.deepEqual(marksOf([a], ms('2026-12-24T22:30:00+09:00')).map((m) => m.kind), ['start']);
    const back = occ('2026-12-24T23:00:00+09:00', '2026-12-24T23:30:00+09:00', 2);
    assert.deepEqual(marksOf([a, back], ms('2026-12-24T23:10:00+09:00')).map((m) => `${m.occurrence.slotId}${m.kind}`), ['1start', '1end', '2start']);
});

test('線は書き込みの間の本来の位置に入り、まとまりを切る。最後の書き込みより後は下に並ぶ', () => {
    const messages = [msg(1, '2026-12-24T21:50:00+09:00'), msg(2, '2026-12-24T22:05:00+09:00'), msg(3, '2026-12-24T22:06:00+09:00')];
    const marks = marksOf([a], ms('2026-12-24T23:10:00+09:00'));
    const runs = groupRuns(messages, null, marks);
    assert.equal(runs.length, 2);
    assert.deepEqual(runs[1]?.marks?.map((m) => m.kind), ['start']);
    assert.deepEqual(runs[1]?.messages.map((m) => m.id), [2, 3]);
    assert.deepEqual(trailingMarks(marks, messages.at(-1)!.createdAt).map((m) => m.kind), ['end']);
    assert.deepEqual(trailingMarks(marks, null).length, 2);
});

test('背景を変えるのは、開始の時刻から終わりの時刻の手前まで', () => {
    assert.equal(insideSlot([a, b], ms('2026-12-24T21:59:59+09:00')), false);
    assert.equal(insideSlot([a, b], ms('2026-12-24T22:00:00+09:00')), true);
    assert.equal(insideSlot([a, b], ms('2026-12-24T22:59:59+09:00')), true);
    assert.equal(insideSlot([a, b], ms('2026-12-24T23:00:00+09:00')), false);
    // 線の手前: 開始の線の上は外、終わりの線の上は中
    const [start, end] = marksOf([a], ms('2026-12-24T23:10:00+09:00'));
    assert.equal(insideBefore([a, b], start!), false);
    assert.equal(insideBefore([a, b], end!), true);
});

test('締めのカードは、その回の終わりの線にだけ付く', () => {
    const closing = { slotId: 1, startsAt: '2026-12-24T13:00:00+00:00' } as SlotClosing;
    const [start, end] = marksOf([a], ms('2026-12-24T23:10:00+09:00'));
    assert.equal(closingOf([closing], start!), null);
    assert.equal(closingOf([closing], end!), closing);
    assert.equal(closingOf([{ ...closing, slotId: 2 }], end!), null);
});

test('のこりの言い方', () => {
    assert.equal(untilLabel(30_000), 'あと30秒');
    assert.equal(untilLabel(12 * 60_000), 'あと12分');
    assert.equal(untilLabel(80 * 60_000), 'あと1時間20分');
    assert.equal(untilLabel(5 * 3600_000), 'あと5時間');
    assert.equal(untilLabel(50 * 3600_000), 'あと2日');
});

test('挿絵のバナーの開催日は「月/日（曜）時:分」', () => {
    assert.equal(bannerDate(new Date(2026, 11, 25, 22, 0).toISOString()), '12/25（金）22:00');
    assert.equal(bannerDate(new Date(2027, 0, 3, 7, 30).toISOString()), '1/3（日）07:30');
});

test('volumes older than two weeks are asked only for what was read, without gaps', () => {
    const now = ms('2026-12-24T12:00:00Z');
    const day = 86_400_000;
    const edge = ms('2026-12-11T00:00:00Z');
    // 最近の書き込みだけなら聞かない
    assert.equal(volumesToAsk('2026-12-20T00:00:00Z', '2026-12-24T00:00:00Z', now, null), null);
    assert.equal(volumesToAsk(undefined, undefined, now, null), null);
    const first = volumesToAsk('2026-12-01T00:00:00Z', '2026-12-24T00:00:00Z', now, null);
    assert.deepEqual(first, { from: ms('2026-12-01T00:00:00Z') - 9 * day, to: edge });
    // 聞き終えた範囲の中・時計が少し進んだだけなら、聞かない
    assert.equal(volumesToAsk('2026-12-02T00:00:00Z', '2026-12-08T00:00:00Z', now, first), null);
    assert.equal(volumesToAsk('2026-12-01T00:00:00Z', '2026-12-24T00:00:00Z', now + 3_600_000, first), null);
    // 少し遡っても、余分に聞いてあるので聞かない
    assert.equal(volumesToAsk('2026-11-25T00:00:00Z', '2026-12-05T00:00:00Z', now, first), null);
    // もっと遡ったら、足りない所だけ
    assert.deepEqual(volumesToAsk('2026-11-20T00:00:00Z', '2026-12-05T00:00:00Z', now, first), { from: ms('2026-11-20T00:00:00Z') - 9 * day, to: first!.from });
    // 離れた所へ飛んだら、そこだけを聞き直す
    assert.deepEqual(volumesToAsk('2026-06-01T00:00:00Z', '2026-06-02T00:00:00Z', now, first), { from: ms('2026-06-01T00:00:00Z') - 9 * day, to: ms('2026-06-02T00:00:00Z') + 1000 });
});

test('a volume that is also in the recent list appears once', () => {
    const old = occ('2026-12-01T22:00:00+09:00', '2026-12-01T23:00:00+09:00');
    assert.deepEqual(joinOccurrences([a, old], [a, b]), [old, a, b]);
    const recent = [a, b];
    assert.equal(joinOccurrences([], recent), recent);
});

test('an occurrence asks at its planned end, and runs on once extended', () => {
    const o = { ...a, plannedEnd: '2026-12-24T22:45:00+09:00' };
    assert.equal(phaseOf(a, ms('2026-12-24T22:50:00+09:00')), 'running');
    assert.equal(phaseOf(o, ms('2026-12-24T22:44:59+09:00')), 'running');
    assert.equal(phaseOf(o, ms('2026-12-24T22:45:00+09:00')), 'asking');
    assert.equal(phaseOf({ ...o, extended: true }, ms('2026-12-24T22:50:00+09:00')), 'extended');
    // 延長を決めていても、予定の終わりまではふつう
    assert.equal(phaseOf({ ...o, extended: true }, ms('2026-12-24T22:30:00+09:00')), 'running');
});

test('帯を開くと、いまの回と、このさきの回。くり返す回は、次の1件と物の付いたものだけ', () => {
    const thing = { id: 1, canRemove: false, card: { kind: 'map' as const, id: 1, href: '/map/1', title: '会場', line: null, action: null, imageUrl: null, status: null, group: null } };
    const week = (n: number, things = [] as (typeof thing)[]): SlotOccurrence => ({ ...occ(`2027-01-0${n}T20:00:00+09:00`, `2027-01-0${n}T21:00:00+09:00`), things });
    const camp = occ('2027-02-10T10:00:00+09:00', '2027-02-11T10:00:00+09:00', 2);
    const slots = [{ id: 1, title: '定例', startsAt: '', endsAt: '', recurrence: 'daily' as const }, { id: 2, title: '合宿', startsAt: '', endsAt: '', recurrence: 'none' as const }];
    const list = [a, week(1), week(2), week(3, [thing]), week(4), camp];
    assert.deepEqual(eventsAhead(list, slots, ms('2027-01-01T20:30:00+09:00')), [week(1), week(2), week(3, [thing]), camp]);
});

test('時間は、日をまたぐときだけ終わりにも日付が付く', () => {
    assert.match(eventHours({ ...a, startsAt: '2026-12-24T10:00:00', endsAt: '2026-12-24T11:30:00' }), /10:00 〜 11:30$/);
    assert.match(eventHours({ ...a, startsAt: '2026-12-24T10:00:00', endsAt: '2026-12-25T10:00:00' }), /〜 12\/25（.）10:00$/);
});

test('まとめの書き出しは題と日付だけ。もとの会話へのリンクが付く', () => {
    const draft = writeUpDraft({ ...a, startsAt: '2026-12-24T10:00:00' }, 'https://sns.example.test/flow/1?m=5');
    assert.equal(draft.title, '定例 2026-12-24');
    assert.ok(draft.content.startsWith('[https://sns.example.test/flow/1?m=5 もとの会話]\n'));
    assert.ok(!writeUpDraft(a, null).content.includes('もとの会話'));
});
