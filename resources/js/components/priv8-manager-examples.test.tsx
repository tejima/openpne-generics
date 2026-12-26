import { fireEvent, render, screen } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import { Priv8ManagerExamples } from './priv8-manager-examples';

it('例を押すと、その文が渡る', () => {
    const onPick = vi.fn();
    render(<Priv8ManagerExamples onPick={onPick} />);
    fireEvent.click(screen.getByRole('button', { name: '夜の酒場っぽくして' }));
    expect(onPick).toHaveBeenCalledWith('夜の酒場っぽくして');
});

it('最初の案内は、受けられる人にだけ出る', () => {
    const onWelcome = vi.fn();
    const { rerender } = render(<Priv8ManagerExamples onPick={vi.fn()} />);
    expect(screen.queryByRole('button', { name: '最初の案内' })).toBeNull();
    rerender(<Priv8ManagerExamples onPick={vi.fn()} onWelcome={onWelcome} />);
    fireEvent.click(screen.getByRole('button', { name: '最初の案内' }));
    expect(onWelcome).toHaveBeenCalledOnce();
});
