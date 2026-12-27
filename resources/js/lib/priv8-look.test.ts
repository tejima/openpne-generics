// @vitest-environment happy-dom
import { afterEach, expect, it, vi } from 'vitest';
import { redress, wearBrand } from '@/lib/priv8-look';

const page = (html: string) => new DOMParser().parseFromString(html, 'text/html');

afterEach(() => {
    vi.unstubAllGlobals();
    document.documentElement.removeAttribute('style');
});

it('copies the brand color of the page read again, and drops one that is gone', () => {
    wearBrand(page('<!DOCTYPE html><html data-theme-color-light="#aa0000" style="--primary: #aa0000; --primary-foreground: #ffffff"><body></body></html>'));
    expect(document.documentElement.style.getPropertyValue('--primary')).toBe('#aa0000');
    expect(document.documentElement.dataset.themeColorLight).toBe('#aa0000');

    wearBrand(page('<!DOCTYPE html><html data-theme-color-light="#2563eb"><body></body></html>'));
    expect(document.documentElement.style.getPropertyValue('--primary')).toBe('');
});

it('leaves the page as it is when it cannot be read again', async () => {
    document.documentElement.style.setProperty('--primary', '#00aa00');
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')));
    await redress();
    expect(document.documentElement.style.getPropertyValue('--primary')).toBe('#00aa00');
});
