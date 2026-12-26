import { render, screen } from '@testing-library/react';
import { expect, test, vi } from 'vitest';
import { NameSigns } from '@/components/name-signs';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
vi.mock('@inertiajs/react', () => ({ usePage: () => page }));

test('the signs of the groups a member is in follow the name, read out by the names of the groups', () => {
    page.props = { priv8NameSigns: { 2: [{ groupId: 5, name: '運営メンバー', emoji: '🛡️' }, { groupId: 6, name: 'キャンプリーダー', emoji: '⛺' }] } };
    render(<NameSigns id={2} />);
    expect(screen.getByRole('img', { name: '運営メンバー、キャンプリーダー' }).textContent).toBe('🛡️⛺');
});

test('nothing shows for a member without signs, a withdrawn one, or a site without the setting', () => {
    page.props = { priv8NameSigns: { 2: [] } };
    const { container, rerender } = render(<NameSigns id={3} />);
    expect(container.textContent).toBe('');
    rerender(<NameSigns id={undefined} />);
    expect(container.textContent).toBe('');
    page.props = {};
    rerender(<NameSigns id={2} />);
    expect(container.textContent).toBe('');
});
