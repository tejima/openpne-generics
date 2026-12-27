import { xsrfHeader } from '@/lib/csrf';

/*
 * priv8: SNS 全体の見た目の着替え（manager-look、App\Features\Priv8Look）。
 * 最初の見た目はサーバーが <head> の <style id="priv8-look"> に書いてある。ここは、開いたままの画面を着替えさせ、試着の間だけ
 * 下に「試着中」の帯を出す。設定がオフのサイトには <style> が無く、何もしない。
 */
type LookState = {
    css: string;
    scheme: 'dark' | 'light' | null;
    trial: { title: string; group: number; message: number } | null;
};

let trying = false;

const styleTag = () => document.getElementById('priv8-look');

/** 着せる。明るさ（dark の印）は、見た目を着ている間だけ、その見た目に合わせる */
export function wearLook(look: LookState): void {
    const style = styleTag();
    if (!style) return;
    if (style.textContent !== look.css) style.textContent = look.css;
    if (look.scheme) document.documentElement.dataset.look = look.scheme;
    else delete document.documentElement.dataset.look;
    window.dispatchEvent(new Event('priv8-look'));
    trying = look.trial !== null;
    drawBar(look.trial);
}

/** サーバーに聞いて着替える */
export async function refreshLook(): Promise<void> {
    if (!styleTag()) return;
    const res = await fetch('/priv8/look', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).catch(() => null);
    const look = res?.ok ? ((await res.json().catch(() => null)) as LookState | null) : null;
    if (look) wearLook(look);
}

async function decide(trial: NonNullable<LookState['trial']>, index: number): Promise<void> {
    await fetch(`/flow/${trial.group}/choices/${trial.message}`, {
        method: 'POST',
        headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({ index }),
    }).catch(() => null);
    await refreshLook();
}

function drawBar(trial: LookState['trial']): void {
    document.getElementById('priv8-look-bar')?.remove();
    // 頼んだ会話の中では、管理人の書き込みに同じボタンがある
    if (!trial || window.location.pathname.startsWith('/flow')) return;
    const bar = document.createElement('div');
    bar.id = 'priv8-look-bar';
    bar.setAttribute('role', 'status');
    const label = document.createElement('span');
    label.textContent = `試着中：${trial.title}`;
    bar.append(label);
    ['これにする', 'やめておく'].forEach((text, index) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = text;
        button.addEventListener('click', () => {
            bar.querySelectorAll('button').forEach((b) => (b.disabled = true));
            void decide(trial, index);
        });
        bar.append(button);
    });
    document.body.append(bar);
}

/** 名前の色（ブランドの色）は <html> に書いてあるので、いまのページを読み直して写す */
export function wearBrand(from: Document): void {
    const [now, next] = [document.documentElement, from.documentElement];
    for (const name of ['--primary', '--primary-foreground']) {
        const value = next.style.getPropertyValue(name);
        if (value) now.style.setProperty(name, value);
        else now.style.removeProperty(name);
    }
    if (next.dataset.themeColorLight) now.dataset.themeColorLight = next.dataset.themeColorLight;
    // タブの印は、名前の頭文字と色でできている
    for (const link of document.head.querySelectorAll<HTMLLinkElement>('link[rel="icon"], link[rel="apple-touch-icon"]')) {
        const same = [...from.head.querySelectorAll<HTMLLinkElement>(`link[rel="${link.rel}"]`)].find((l) => l.type === link.type);
        const href = same?.getAttribute('href');
        if (href && href !== link.getAttribute('href')) link.setAttribute('href', href);
    }
}

/** 管理人が色や見た目を変えたあと、開いたままの画面をその場で着替えさせる（manager-local） */
export async function redress(): Promise<void> {
    const html = await fetch(window.location.href, { headers: { Accept: 'text/html' }, credentials: 'same-origin' })
        .then((res) => (res.ok ? res.text() : null))
        .catch(() => null);
    if (html) wearBrand(new DOMParser().parseFromString(html, 'text/html'));
    await refreshLook();
    window.dispatchEvent(new Event('priv8-look'));
}

/** 画面を移るたびに帯を合わせる。ほかの人が変えた見た目は、画面を移ったとき（1 分に 1 回まで）に届く */
export function installLook(router: { on(event: 'navigate', callback: (event: { detail: { page: { props: unknown } } }) => void): unknown }): void {
    let asked = 0;
    let inside: boolean | null = null;
    router.on('navigate', (event) => {
        if (!styleTag()) return;
        // ログインとログアウトは、画面を読み直さずに中と表を行き来する。表だけの色（App\Features\Priv8LoginFace）を持ち込まない
        const now = Boolean((event.detail.page.props as { auth?: { user?: unknown } }).auth?.user);
        const crossed = inside !== null && inside !== now;
        inside = now;
        if (crossed) {
            asked = Date.now();
            void redress();
            return;
        }
        if (!trying && Date.now() - asked < 60_000) return;
        asked = Date.now();
        void refreshLook();
    });
}
