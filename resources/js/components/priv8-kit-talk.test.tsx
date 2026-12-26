// @vitest-environment-options { "url": "https://sns.example.test/forms/3" }
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import { loadDraft, saveDraft } from '@/lib/priv8-flow';
import { draftWithLink } from '@/lib/priv8-kit';
import { KitTalk, KitTalkButton } from './priv8-kit-talk';

const { props, visit } = vi.hoisted(() => ({ props: {} as Record<string, unknown>, visit: vi.fn() }));
vi.mock('@inertiajs/react', () => ({
    router: { visit },
    usePage: () => ({ props }),
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
}));
vi.mock('@/components/timestamp', () => ({ Timestamp: ({ at }: { at: string }) => <time>{at}</time> }));

const LINK = 'https://sns.example.test/forms/3';
const talk = (id: number, over = {}) => ({
    kind: 'talk', id, href: `/flow/7?m=${id}`, title: null, excerpt: `発言${id}`, at: null,
    author: { id: 2, name: '花子', imageUrl: null, avatarColor: null, isAi: false }, group: { id: 7, name: 'キャンプ', href: '/g7' }, ...over,
});
let refs: unknown[] = [];
const asked: string[] = [];

beforeEach(() => {
    asked.length = 0;
    visit.mockClear();
    window.localStorage.clear();
    Object.assign(props, { priv8KitFusion: true, auth: { user: { id: 1 } } });
    vi.stubGlobal('fetch', async (url: string) => {
        asked.push(url);

        return new Response(JSON.stringify(url.startsWith('/kit/refs') ? { refs } : { channels: [{ id: 7, name: 'キャンプ', emoji: null, imageUrl: null }], diary: true, groupOnly: null }));
    });
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

test('nothing is drawn or asked while the setting is off, or for a guest', () => {
    props.priv8KitFusion = false;
    const { container, rerender } = render(<KitTalk href="/forms/3" />);
    Object.assign(props, { priv8KitFusion: true, auth: { user: null } });
    rerender(<KitTalk href="/forms/3" />);

    expect(container.innerHTML).toBe('');
    expect(asked).toEqual([]);
});

test('the writings are listed, five first', async () => {
    refs = [talk(1, { author: null, excerpt: null }), talk(2), talk(3), talk(4), talk(5), talk(6)];
    render(<KitTalk href="/forms/3" />);

    expect((await screen.findByText('発言2')).closest('a')?.getAttribute('href')).toBe('/flow/7?m=2');
    expect(screen.getByText('リンクを貼りました')).toBeTruthy();
    expect(screen.queryByText('発言6')).toBeNull();
    fireEvent.click(screen.getByText('もっと見る'));
    expect(screen.getByText('発言6')).toBeTruthy();
});

test('choosing a channel keeps what was being written there and adds the link', async () => {
    const mentions = [{ memberId: 2, label: '花子', start: 0 }];
    saveDraft(window.localStorage, 7, { body: '@花子 これ', mentions });
    render(<KitTalkButton href="/forms/3" />, { wrapper: TooltipProvider });
    fireEvent.click(screen.getByText('SNS で話す'));
    fireEvent.click(await screen.findByText('キャンプ'));

    expect(loadDraft(window.localStorage, 7)).toEqual({ body: `@花子 これ\n${LINK} `, mentions });
    expect(visit).toHaveBeenCalledWith('/flow/7');
});

test('the diary opens with the finer link of a place on a map', async () => {
    render(<KitTalkButton href="/map/1" share="/map/1?f=12" />, { wrapper: TooltipProvider });
    fireEvent.click(screen.getByText('SNS で話す'));
    fireEvent.click(await screen.findByText('日記に書く'));

    expect(asked).toEqual(['/kit/places?href=%2Fmap%2F1']);
    expect(new URL(visit.mock.calls[0]?.[0] as string, LINK).searchParams.get('body')).toBe('https://sns.example.test/map/1?f=12\n\n');
});

test('the same link is not added twice', () => {
    expect(draftWithLink('', LINK)).toBe(`${LINK} `);
    expect(draftWithLink(`見て ${LINK}\n`, LINK)).toBe(`見て ${LINK}\n`);
    expect(draftWithLink(`${LINK}0`, LINK)).toBe(`${LINK}0\n${LINK} `);
});
