import { fireEvent, render, screen } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import { Priv8OwnerNames } from './priv8-owner-names';

const { page, post } = vi.hoisted(() => ({ page: { props: {} as Record<string, unknown> }, post: vi.fn() }));
vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');
    return {
        usePage: () => page,
        useForm: (first: { name: string }) => {
            const [data, set] = useState(first);
            let send: unknown;
            return {
                data,
                errors: {},
                processing: false,
                setData: (_key: string, name: string) => set({ name }),
                transform: (to: () => unknown) => (send = to()),
                post: (url: string) => post(url, send),
            };
        },
    };
});

it('聞かれていない人には出ない', () => {
    page.props = {};
    const { container } = render(<Priv8OwnerNames />);
    expect(container.innerHTML).toBe('');
});

it('押した呼び名も、自分で書いた呼び名も送る', () => {
    page.props = { priv8OwnerNames: ['オーナー', 'ボス'] };
    render(<Priv8OwnerNames />);
    fireEvent.click(screen.getByRole('button', { name: 'ボス' }));
    expect(post).toHaveBeenLastCalledWith('/priv8/manager/owner-name', { name: 'ボス' });

    fireEvent.click(screen.getByRole('button', { name: '自分で決める' }));
    fireEvent.change(screen.getByRole('textbox', { name: '呼び名' }), { target: { value: '総帥' } });
    fireEvent.click(screen.getByRole('button', { name: '決める' }));
    expect(post).toHaveBeenLastCalledWith('/priv8/manager/owner-name', { name: '総帥' });
});
