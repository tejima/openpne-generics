// @vitest-environment happy-dom
import { render } from '@testing-library/react';
import { expect, it } from 'vitest';
import { Priv8LookLandscape } from '@/components/priv8-look-landscape';

it('is a decoration painted with the colors of the look, not with colors of its own', () => {
    const { container } = render(<Priv8LookLandscape />);
    expect(container.querySelector('svg')?.getAttribute('aria-hidden')).toBe('true');
    expect(container.innerHTML).toContain('priv8-land-4');
    expect(container.innerHTML).not.toMatch(/fill="#(?!priv8)/);
});
