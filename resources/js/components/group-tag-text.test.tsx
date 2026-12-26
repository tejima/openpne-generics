import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { MentionTextarea } from './compose/mention-textarea';
import { UserText } from './user-text';
import { fakeT } from '@/lib/test-i18n';

// priv8: `#group name` links and the composer's `#` picker, fed by the shared `groupTags`.
const groups = [
    { id: 3, name: 'campground 運営' },
    { id: 1, name: 'campground' },
    { id: 2, name: '雑談' },
];

vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { groupTags: groups } }), router: { visit: vi.fn() } }));
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/components/avatar', () => ({ Avatar: () => null }));

afterEach(cleanup);

test('a body links the longest matching group and leaves the rest as text', () => {
    const { container } = render(
        <p>
            <UserText text="見て #campground 運営 と #雑談 https://example.com/" />
        </p>,
    );

    const links = screen.getAllByRole('link');
    expect(links.map((link) => [link.textContent, link.getAttribute('href')])).toEqual([
        ['#campground 運営', '/g3'],
        ['#雑談', '/g2'],
        ['https://example.com/', 'https://example.com/'],
    ]);
    expect(container.textContent).toBe('見て #campground 運営 と #雑談 https://example.com/');
});

function Harness() {
    const [value, setValue] = useState('');

    return <MentionTextarea aria-label="Body" value={value} onChange={setValue} mentions={[]} onMentionsChange={() => {}} />;
}

const field = () => screen.getByRole('textbox', { name: 'Body' }) as HTMLTextAreaElement;

function type(value: string, caret = value.length) {
    fireEvent.change(field(), { target: { value, selectionStart: caret, selectionEnd: caret } });
}

test('typing # offers groups and Enter writes the full name', () => {
    render(<Harness />);

    type('hi #campg');
    expect(screen.getAllByRole('option').map((option) => option.textContent)).toEqual(['#campground', '#campground 運営']);

    fireEvent.keyDown(field(), { key: 'ArrowDown' });
    fireEvent.keyDown(field(), { key: 'Enter' });
    expect(field().value).toBe('hi #campground 運営 ');
    expect(screen.queryAllByRole('option')).toEqual([]);
});

test('a # inside a word offers nothing, and Escape closes the list', () => {
    render(<Harness />);

    type('a#ma');
    expect(screen.queryAllByRole('option')).toEqual([]);

    type('#雑');
    expect(screen.getAllByRole('option')).toHaveLength(1);
    fireEvent.keyDown(field(), { key: 'Escape' });
    expect(screen.queryAllByRole('option')).toEqual([]);
});
