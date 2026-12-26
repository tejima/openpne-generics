// @vitest-environment-options { "url": "https://sns.example.test/diary/9" }
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import type { KitCard } from '@/lib/priv8-kit';
import { KitCardView } from './priv8-kit-card';
import { RichBody } from './rich-body';

vi.mock('@/lib/i18n', () => ({ useT: () => (key: string) => key }));

const props: Record<string, unknown> = {};
vi.mock('@inertiajs/react', () => ({
    router: { visit: vi.fn() },
    usePage: () => ({ props }),
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
}));

const SITE = 'https://sns.example.test';
const asked: string[] = [];
const cards: Record<string, unknown> = {
    '/forms/3': { kind: 'form', id: 3, href: '/forms/3', title: '忘年会の出欠', line: '回答 3件', action: { label: '答える', primary: true }, imageUrl: null },
    '/stock/%E6%B0%B4': { kind: 'stock', id: 8, href: '/stock/%E6%B0%B4', title: '水', line: null, action: null, imageUrl: null },
    '/map/4': { kind: 'map', id: 4, href: '/map/4', title: '会場の地図', line: '場所 12', action: null, imageUrl: null },
};

beforeEach(() => {
    asked.length = 0;
    Object.assign(props, { priv8KitFusion: true, priv8Forms: true, priv8Maps: true, priv8Docs: true });
    vi.stubGlobal('fetch', async (url: string) => {
        asked.push(url);
        const paths = new URL(url, SITE).searchParams.getAll('href[]');

        return new Response(JSON.stringify({ cards: Object.fromEntries(paths.map((p) => [p, cards[p] ?? null])) }));
    });
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

test('a plain body draws links to our apps as cards, in one request', async () => {
    render(<RichBody body={`出欠 ${SITE}/forms/3\n${SITE}/map/4\n${SITE}/tickets/7`} bodyHtml={null} />);

    const form = await screen.findByText('忘年会の出欠');
    expect(form.closest('a')?.getAttribute('href')).toBe('/forms/3');
    expect(screen.getByText('答える')).toBeTruthy();
    expect(screen.getByText('場所 12')).toBeTruthy();
    expect(screen.getByText('見られないチケット').closest('a')).toBeNull();
    expect(asked.length).toBe(1);
});

test('a markdown body draws a bare url as a card and leaves a named link alone', async () => {
    const html = `<p><a href="${SITE}/stock/%E6%B0%B4#top">${SITE}/stock/水#top</a> と <a href="${SITE}/forms/3">こちら</a></p>`;
    const { container } = render(<RichBody body="" bodyHtml={html} />);

    const stock = await screen.findByText('水');
    // 貼った見出しへ、そのまま飛ぶ
    expect(stock.closest('a')?.getAttribute('href')).toBe('/stock/%E6%B0%B4#top');
    expect(screen.getByText('こちら').hidden).toBe(false);
    // もとのリンクは隠れ、カードは 1 枚だけ
    expect(container.querySelectorAll('a:not([hidden])').length).toBe(2);
});

test('a Stock page or an old document that cannot be shown stays a link', async () => {
    render(<RichBody body={`${SITE}/stock/None ${SITE}/docs/99`} bodyHtml={null} />);

    await waitFor(() => expect(screen.getByText(`${SITE}/stock/None`).getAttribute('href')).toBe('/stock/None'));
    expect(screen.getByText(`${SITE}/docs/99`).getAttribute('href')).toBe('/docs/99');
});

test('where the setting is off, nothing is asked of the shared api', async () => {
    Object.assign(props, { priv8KitFusion: false, priv8Forms: false, priv8Maps: false, priv8Docs: false });
    render(<RichBody body={`${SITE}/forms/3 ${SITE}/stock/A`} bodyHtml={null} />);

    expect(screen.getByText(`${SITE}/forms/3`)).toBeTruthy();
    expect(screen.getByText(`${SITE}/stock/A`)).toBeTruthy();
    expect(asked).toEqual([]);
});

test('a card drawn on its own, without a pasted url, is a link to its page', () => {
    render(<KitCardView card={cards['/map/4'] as KitCard} />);

    expect(screen.getByText('会場の地図').closest('a')?.getAttribute('href')).toBe('/map/4');
});
