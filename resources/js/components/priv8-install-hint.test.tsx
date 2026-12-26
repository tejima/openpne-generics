import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { installPlatform, Priv8InstallHint } from './priv8-install-hint';

// priv8: ログインの画面の、ホーム画面への追加の案内
const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
const ANDROID = 'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';
const DESKTOP = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

function fakeWindow(ua: string, { standalone = false, touch = 0 } = {}): Window {
    return {
        navigator: { userAgent: ua, maxTouchPoints: touch, standalone: undefined },
        matchMedia: () => ({ matches: standalone }),
    } as unknown as Window;
}

function as(ua: string) {
    vi.spyOn(window.navigator, 'userAgent', 'get').mockReturnValue(ua);
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

test('it is offered on phones only, and not inside the installed app', () => {
    expect(installPlatform(fakeWindow(IPHONE))).toBe('ios');
    expect(installPlatform(fakeWindow(ANDROID))).toBe('android');
    // iPad の Safari は Mac のふりをする
    expect(installPlatform(fakeWindow('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Safari/605.1.15', { touch: 5 }))).toBe('ios');
    expect(installPlatform(fakeWindow(DESKTOP))).toBeNull();
    expect(installPlatform(fakeWindow(ANDROID, { standalone: true }))).toBeNull();
});

test('an iPhone gets the Safari steps', () => {
    as(IPHONE);
    render(<Priv8InstallHint />);
    expect(screen.getByRole('complementary', { name: 'アプリとして使う' }).textContent).toContain('ホーム画面に追加');
    expect(screen.queryByRole('button')).toBeNull();
});

test('a desktop gets nothing', () => {
    as(DESKTOP);
    const { container } = render(<Priv8InstallHint />);
    expect(container.textContent).toBe('');
});

test('on Android the browser offer becomes an install button', async () => {
    as(ANDROID);
    render(<Priv8InstallHint />);
    expect(screen.getByText(/Chrome の右上/)).toBeTruthy();

    const prompt = vi.fn(async () => {});
    const offer = Object.assign(new Event('beforeinstallprompt', { cancelable: true }), { prompt, userChoice: Promise.resolve({ outcome: 'accepted' as const }) });
    act(() => {
        window.dispatchEvent(offer);
    });
    expect(offer.defaultPrevented).toBe(true);

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'アプリをインストール' }));
    });
    expect(prompt).toHaveBeenCalled();
    // 入れたら案内は消える
    expect(screen.queryByRole('complementary')).toBeNull();
});
