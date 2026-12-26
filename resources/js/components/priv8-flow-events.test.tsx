import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { KitCard } from '@/lib/priv8-kit';
import type { SlotOccurrence, SlotState } from '@/lib/priv8-flow-slots';
import { EventEnding, EventPanel, EventThingRows } from './priv8-flow-events';

vi.mock('@/lib/i18n', () => ({ useT: () => (key: string) => key }));
vi.mock('@inertiajs/react', () => ({ router: { visit: vi.fn() }, usePage: () => ({ props: { priv8KitFusion: true, auth: { user: { id: 7 } } } }) }));

const card = (over: Partial<KitCard>): KitCard => ({ kind: 'map', id: 4, href: '/map/4', title: '会場', line: '場所 3', action: null, imageUrl: null, status: null, group: null, ...over });
const occurrence: SlotOccurrence = { slotId: 1, title: '川の日', startsAt: '2027-02-10T10:00:00', endsAt: '2027-02-10T12:00:00', things: [{ id: 9, card: card({}), canRemove: true }] };
const state = (canManage: boolean): SlotState => ({ occurrences: [occurrence], slots: [], canManage, canTry: false, events: true, art: [] }) as unknown as SlotState;
const group = { id: 2, name: 'キャンプ' };
const show = (node: React.ReactNode) => render(<TooltipProvider>{node}</TooltipProvider>);

afterEach(cleanup);

test('物は1行ずつ開けて、外せる人にだけ外すボタンが出る', () => {
    const remove = vi.fn();
    show(<EventThingRows things={[{ id: 9, card: card({}), canRemove: true }, { id: 10, card: card({ id: 5, title: '駐車場' }), canRemove: false }]} onRemove={remove} />);
    expect(screen.getByRole('link', { name: /会場/ }).getAttribute('href')).toBe('/map/4');
    expect(screen.getAllByRole('button')).toHaveLength(1);
    fireEvent.click(screen.getByRole('button', { name: '会場をイベントから外す' }));
    expect(remove).toHaveBeenCalledWith(9);
});

test('帯を開いた所には予定と物が並び、足すボタンは管理者だけ', () => {
    const now = new Date('2027-02-10T09:00:00').getTime();
    const panel = (canManage: boolean) => show(<EventPanel state={state(canManage)} now={now} group={group} onAdd={vi.fn()} onRemove={vi.fn()} />);
    panel(false);
    expect(screen.getByRole('heading').textContent).toContain('川の日の時間');
    expect(screen.queryByRole('button', { name: 'イベントに足す' })).toBeNull();
    cleanup();
    panel(true);
    expect(screen.getByRole('button', { name: 'イベントに足す' })).toBeTruthy();
});

test('締めには、あとの Stock を先に、会話に出た物も並ぶ。何も無ければ何も出さない', () => {
    const stock = card({ kind: 'stock', href: '/stock/a', title: 'まとめ' });
    const ended = { ...occurrence, things: [...occurrence.things!, { id: 11, card: stock, canRemove: false }], talked: [card({ kind: 'form', href: '/forms/3', title: '次はどこ' })] };
    show(<EventEnding occurrence={ended} group={group} firstUrl={null} canWriteUp={false} onAdd={vi.fn()} />);
    expect(screen.getAllByRole('link').map((a) => a.getAttribute('href'))).toEqual(['/stock/a', '/map/4', '/forms/3']);
    cleanup();
    const { container } = show(<EventEnding occurrence={{ ...occurrence, things: [] }} group={group} firstUrl={null} canWriteUp={false} onAdd={vi.fn()} />);
    expect(container.textContent).toBe('');
});

test('「まとめを Stock に書く」は、題の入った作る画面から始まる', async () => {
    vi.stubGlobal('fetch', async () => new Response(JSON.stringify({ kinds: ['stock'], tickets: false, things: [] })));
    show(<EventEnding occurrence={{ ...occurrence, things: [] }} group={group} firstUrl="https://x.test/flow/2?m=1" canWriteUp onAdd={vi.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'まとめを Stock に書く' }));
    expect(await screen.findByDisplayValue('川の日 2027-02-10')).toBeTruthy();
    expect(screen.getByRole('button', { name: '作って足す' })).toBeTruthy();
    vi.unstubAllGlobals();
});
