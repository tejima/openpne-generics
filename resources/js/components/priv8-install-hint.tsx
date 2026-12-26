import { Download, Share, Smartphone } from 'lucide-react';
import { useEffect, useState } from 'react';

/**
 * priv8: ログインの画面の、ホーム画面への追加（インストール）の案内（2026-12-16）。
 * ホーム画面から開くと、アドレスバーのないアプリの見た目になる（manifest の display: standalone）。
 *
 * - Android: ブラウザがインストールを申し出たら（beforeinstallprompt）ボタン、まだなら Chrome のメニューからの手順
 * - iPhone・iPad: Safari の共有から「ホーム画面に追加」の手順（iOS にはボタンから呼ぶ仕組みがない）
 * - すでにアプリとして開いているとき・PC では出さない
 */
interface InstallPromptEvent extends Event {
    prompt: () => Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

// 画面ができる前に来ることがあるので、読み込んだときから受けておく
let deferred: InstallPromptEvent | null = null;
let installed = false;
const listeners = new Set<() => void>();
const notify = () => listeners.forEach((f) => f());
if (typeof window !== 'undefined') {
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferred = e as InstallPromptEvent;
        notify();
    });
    window.addEventListener('appinstalled', () => {
        installed = true;
        deferred = null;
        notify();
    });
}

export type InstallPlatform = 'ios' | 'android' | null;

/** 案内を出す端末。アプリとして開いているとき・PC は null */
export function installPlatform(win: Window = window): InstallPlatform {
    const nav = win.navigator as Navigator & { standalone?: boolean };
    if (win.matchMedia?.('(display-mode: standalone)').matches || nav.standalone === true) return null;
    const ua = nav.userAgent;
    if (/iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && nav.maxTouchPoints > 1)) return 'ios';
    if (/Android/.test(ua)) return 'android';
    return null;
}

export function Priv8InstallHint() {
    const [platform, setPlatform] = useState<InstallPlatform>(null);
    const [, rerender] = useState(0);

    useEffect(() => {
        setPlatform(installPlatform());
        const f = () => rerender((n) => n + 1);
        listeners.add(f);
        return () => {
            listeners.delete(f);
        };
    }, []);

    if (platform === null || installed) return null;

    const install = async () => {
        const e = deferred;
        if (!e) return;
        await e.prompt();
        const { outcome } = await e.userChoice;
        if (outcome === 'accepted') {
            installed = true;
        }
        deferred = null;
        notify();
    };

    return (
        <aside aria-label="アプリとして使う" className="rounded-lg border border-border bg-muted/50 p-4 text-sm">
            <p className="flex items-center gap-2">
                <Smartphone className="size-4 shrink-0" aria-hidden />
                ホーム画面に追加すると、アプリのように使えます
            </p>
            <p className="mt-1 text-muted-foreground">アドレスバーが消えて画面が広くなり、ホーム画面のアイコンからすぐ開けます。</p>
            {platform === 'android' && deferred ? (
                <button type="button" onClick={() => void install()} className="mt-3 flex h-10 w-full items-center justify-center gap-2 rounded-md border border-border bg-background hover:bg-accent">
                    <Download className="size-4" aria-hidden />
                    アプリをインストール
                </button>
            ) : platform === 'android' ? (
                <p className="mt-2 text-muted-foreground">Chrome の右上の「⋮」から「ホーム画面に追加」または「アプリをインストール」を選んでください。</p>
            ) : (
                <p className="mt-2 text-muted-foreground">
                    Safari の共有ボタン
                    <Share className="mx-1 inline size-4 align-text-bottom" aria-label="（共有）" />
                    から「ホーム画面に追加」を選んでください。追加したアプリでは、最初に一度ログインし直します。
                </p>
            )}
        </aside>
    );
}
