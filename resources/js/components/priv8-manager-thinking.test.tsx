import { expect, it } from 'vitest';
import type { FlowMessage } from '@/lib/priv8-flow';
import { waitingForManager } from './priv8-manager-thinking';

const at = '2026-12-25T10:00:00Z';
const now = Date.parse(at) + 5000;
const msg = (id: number, isAi: boolean, more: Partial<FlowMessage> = {}): FlowMessage => ({ id, body: '背景を青に', createdAt: at, cursor: String(id), author: { id, name: 'm', imageUrl: null, avatarColor: null, isAi }, images: [], reactions: [], ...more });

it('人の書き込みのあとだけ、返事を待つ', () => {
    const ask = msg(1, false);
    expect(waitingForManager(ask, [ask], now)).toBe(true);
    expect(waitingForManager(msg(2, true), [ask], now)).toBe(false);
    expect(waitingForManager(msg(3, false, { body: '@ミナ どう？' }), [ask], now)).toBe(false);
    expect(waitingForManager(ask, [ask], now + 10 * 60_000)).toBe(false);
    const reply = { inReplyTo: { id: 1 } } as Partial<FlowMessage>;
    expect(waitingForManager(msg(4, false, reply), [ask], now)).toBe(false);
});
