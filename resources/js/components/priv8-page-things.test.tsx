import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import type { KitCard } from '@/lib/priv8-kit';
import { PageThings } from './priv8-page-things';

vi.mock('@/lib/i18n', () => ({ useT: () => (key: string) => key }));
vi.mock('@inertiajs/react', () => ({
    router: { visit: vi.fn() },
    usePage: () => ({ props: {} }),
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
}));
afterEach(cleanup);

const card = (id: number, over: Partial<KitCard> = {}): KitCard => ({ kind: 'form', id, href: `/forms/${id}`, title: `アンケート${id}`, line: '回答 1件', action: null, imageUrl: null, status: 'open', group: null, ...over });

test('shows six and opens the rest', () => {
    render(<PageThings things={Array.from({ length: 8 }, (_, i) => card(i + 1))} />);
    expect(screen.getAllByRole('link')).toHaveLength(6);
    expect(screen.getAllByRole('link')[0]?.getAttribute('href')).toBe('/forms/1');
    fireEvent.click(screen.getByRole('button', { name: 'ほか 2 件を見る' }));
    expect(screen.getAllByRole('link')).toHaveLength(8);
    expect(screen.queryByRole('button')).toBeNull();
});

test('says which group a members-only thing belongs to, except on that group’s own page', () => {
    const things = [card(1, { group: { id: 5, name: 'キャンプ', href: '/g5' } })];
    const { rerender } = render(<PageThings things={things} />);
    expect(screen.getByText('回答 1件 ・ キャンプだけ')).toBeTruthy();
    rerender(<PageThings things={things} groupId={5} />);
    expect(screen.getByText('回答 1件')).toBeTruthy();
});
