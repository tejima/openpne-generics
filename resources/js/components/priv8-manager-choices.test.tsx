import { fireEvent, render, screen } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import { Priv8ManagerChoices } from './priv8-manager-choices';

const { page, post } = vi.hoisted(() => ({ page: { props: {} as Record<string, unknown> }, post: vi.fn() }));
vi.mock('@inertiajs/react', () => ({ usePage: () => page, router: { post } }));

it('勧められていない人には出ない', () => {
    page.props = {};
    const { container } = render(<Priv8ManagerChoices commentUrl="/topics/1/comments" />);
    expect(container.innerHTML).toBe('');
});

it('押した言葉を、コメントとして送る', () => {
    page.props = { priv8ManagerChoices: ['この部屋を作る', 'いまは作らない'] };
    render(<Priv8ManagerChoices commentUrl="/topics/1/comments" />);
    fireEvent.click(screen.getByRole('button', { name: 'この部屋を作る' }));
    expect(post).toHaveBeenLastCalledWith('/topics/1/comments', { body: 'この部屋を作る' }, expect.anything());
});
