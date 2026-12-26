/**
 * priv8: 入力欄（Flow・日記・トピック）から、ジェネリックアプリの物を探して貼る・その場で作る（kit-insert、
 * App\Features\Priv8Kit\KitComposeController）。貼るのは物の URL で、本文ではカードになる（priv8-kit-card）。
 */
import { xsrfHeader } from './csrf.ts';
import type { KitCard } from './priv8-kit.ts';

export type KitCreateKind = 'form' | 'map' | 'stock';

export interface KitCreateInput {
    kind: KitCreateKind;
    title: string;
    options?: string[];
    multiple?: boolean;
    content?: string;
}

/** 本文に入れる URL。( ) は、URL を見分ける所が文の括弧と取り違えないようにエンコードする */
export function kitInsertUrl(href: string, origin: string): string {
    return origin + href.replace(/\(/g, '%28').replace(/\)/g, '%29');
}

/** at の所に、URL だけの行として入れる。前後の文は消さない。最後に入れたときは、続けて打っても URL に混ざらないよう空白を付ける */
export function insertKitUrl(value: string, at: number, url: string): { value: string; caret: number } {
    const before = value.slice(0, at);
    const after = value.slice(at);
    const lead = before === '' || before.endsWith('\n') ? '' : '\n';
    const tail = after === '' ? ' ' : after.startsWith('\n') ? '' : '\n';

    return { value: before + lead + url + tail + after, caret: at + lead.length + url.length + tail.length };
}

/** 題で探す。取り寄せられなければ null */
export async function searchKitThings(q: string, signal?: AbortSignal): Promise<KitCard[] | null> {
    return (await getJson<{ things: KitCard[] }>(`/kit/search?q=${encodeURIComponent(q)}`, signal))?.things ?? null;
}

/** この書き込み先で作れる種類。tickets は、チケットを作る画面を案内してよいか */
export async function loadKitCreateOptions(group: number | null, signal?: AbortSignal): Promise<{ kinds: KitCreateKind[]; tickets: boolean }> {
    return (await getJson<{ kinds: KitCreateKind[]; tickets: boolean }>(`/kit/create${group === null ? '' : `?group=${group}`}`, signal)) ?? { kinds: [], tickets: false };
}

async function getJson<T>(url: string, signal?: AbortSignal): Promise<T | null> {
    try {
        const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal });

        return res.ok ? ((await res.json()) as T) : null;
    } catch {
        return null;
    }
}

export async function createKitThing(input: KitCreateInput, group: number | null): Promise<{ card: KitCard } | { error: string }> {
    try {
        const res = await fetch('/kit/create', {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...xsrfHeader() },
            credentials: 'same-origin',
            body: JSON.stringify({ ...input, group }),
        });
        if (res.ok) {
            return (await res.json()) as { card: KitCard };
        }
        if (res.status === 422) {
            const { errors } = (await res.json()) as { errors?: Record<string, string[]> };
            const first = Object.values(errors ?? {})[0]?.[0];
            if (first) {
                return { error: first };
            }
        }
        if (res.status === 429) {
            return { error: '続けて作りすぎています。少し待ってから、もう一度押してください。' };
        }
    } catch {
        // つながらない。下の文で知らせる
    }

    return { error: '作れませんでした。もう一度押してください。' };
}
