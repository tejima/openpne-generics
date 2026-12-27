// @vitest-environment happy-dom
import { afterEach, expect, it, vi } from 'vitest';
import { installLook, redress, wearBrand } from '@/lib/priv8-look';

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

it('changes clothes at once when someone signs in or out, without a reload', async () => {
    const html = '<!DOCTYPE html><html style="--primary: #aa0000"><head><link rel="icon" type="image/svg+xml" href="/favicon.svg?v=in"></head><body></body></html>';
    document.head.innerHTML = '<style id="priv8-look">front</style><link rel="icon" type="image/svg+xml" href="/favicon.svg?v=out">';
    const fetched = vi.fn((url: string) => Promise.resolve(url === '/priv8/look' ? Response.json({ css: 'inside', scheme: 'dark', trial: null }) : new Response(html)));
    vi.stubGlobal('fetch', fetched);
    let go: (event: { detail: { page: { props: unknown } } }) => void = () => {};
    installLook({ on: (_, callback) => (go = callback) });

    go({ detail: { page: { props: { auth: { user: null } } } } });
    await vi.waitFor(() => expect(fetched).toHaveBeenCalledTimes(1));
    go({ detail: { page: { props: { auth: { user: { id: 1 } } } } } });
    await vi.waitFor(() => expect(document.getElementById('priv8-look')?.textContent).toBe('inside'));
    expect(document.documentElement.style.getPropertyValue('--primary')).toBe('#aa0000');
    expect(document.querySelector('link')?.getAttribute('href')).toBe('/favicon.svg?v=in');
    document.head.innerHTML = '';
});
