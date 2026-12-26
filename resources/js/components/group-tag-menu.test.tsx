import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { GroupTagPlace } from './group-tag-text';
import { UserText } from './user-text';
import { fakeT } from '@/lib/test-i18n';

// priv8: `#グループ名` の行き先（SNS の画面ならグループ、Flow の中ならチャンネル）と、ホバー・長押しのメニュー
const groups = [
    { id: 3, name: 'campground 運営' },
    { id: 2, name: '雑談' },
];
let coarse = false;

vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { groupTags: groups, priv8FlowGroupIds: [2] } }), router: { visit: vi.fn() } }));
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/lib/use-coarse-pointer', () => ({ useCoarsePointer: () => coarse }));

beforeEach(() => {
    vi.useFakeTimers();
    coarse = false;
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
});

const hrefs = () => screen.getAllByRole('link').map((a) => [a.textContent, a.getAttribute('href')]);
const tag = (name: string) => screen.getByText(name).closest('[data-testid="group-tag"]') as HTMLElement;

test('on the SNS screens a tag goes to the group page', () => {
    render(<UserText text="#雑談 と #campground 運営" />);
    expect(hrefs()).toEqual([
        ['#雑談', '/g2'],
        ['#campground 運営', '/g3'],
    ]);
});

test('inside Flow a joined channel opens in Flow, other groups still go to their page', () => {
    render(
        <GroupTagPlace.Provider value="flow">
            <UserText text="#雑談 と #campground 運営" />
        </GroupTagPlace.Provider>,
    );
    expect(hrefs()).toEqual([
        ['#雑談', '/flow/2'],
        ['#campground 運営', '/g3'],
    ]);
});

test('hovering with a mouse opens the menu with Flow and the group page', () => {
    render(<UserText text="#雑談" />);
    fireEvent.pointerEnter(tag('#雑談'), { pointerType: 'mouse' });
    act(() => { vi.advanceTimersByTime(300); });

    expect(screen.getByRole('dialog', { name: '#雑談 を開く' })).toBeTruthy();
    expect(hrefs()).toEqual([
        ['#雑談', '/g2'],
        ['Flow でチャンネルを開く', '/flow/2'],
        ['グループのページ（SNS）', '/g2'],
    ]);
});

test('a group that is not a Flow channel has one place to go, so no menu', () => {
    render(<UserText text="#campground 運営" />);
    expect(screen.getByText('#campground 運営').closest('[data-testid="group-tag"]')).toBeNull();
});

test('a long press on a phone opens the same menu and not the message one around it', () => {
    coarse = true;
    const outer = vi.fn();
    render(
        <div onPointerDown={outer}>
            <UserText text="#雑談" />
        </div>,
    );
    fireEvent.pointerDown(tag('#雑談'), { pointerType: 'touch', isPrimary: true, clientX: 5, clientY: 5 });
    act(() => { vi.advanceTimersByTime(600); });

    expect(screen.getByRole('dialog', { name: '#雑談 を開く' })).toBeTruthy();
    expect(outer).not.toHaveBeenCalled();
});
