/**
 * priv8: 本文に貼ったジェネリック機能（アンケート・マップ・Stock・チケット）のリンクを見分けて、
 * 共通のカード（KitCard）の中身をまとめて取り寄せる（kit-fusion）。設定 PRIV8_KIT_FUSION がオンのときだけ使う。
 */

import { SITE_APPS } from '../site/apps.ts';
import type { KitCard, KitKind } from './priv8-kit.ts';

export interface KitLink {
    kind: KitKind;
    /** 問い合わせに使う道（origin・#見出し を外したもの） */
    path: string;
}

const MAX_PATH = 2000;
/** 番号で物を指すアプリと、その入口 */
const BY_ID: [KitKind, string][] = [['form', '/forms'], ['map', '/map'], ['ticket', '/tickets'], ['circular', '/circulars'], ...SITE_APPS.map(({ kind, href }): [KitKind, string] => [kind, href])];

/**
 * 自分のサイトのジェネリック機能の 1 つを指すリンクなら、その種類と道。編集・結果などの画面や、
 * マップの中の場所・付箋（?f= ?pin= ?note=。地図の窓が付いたカードが別にある）は null。
 */
export function kitLinkOf(href: string, origin: string): KitLink | null {
    let url: URL;
    try {
        url = new URL(href, origin);
    } catch {
        return null;
    }
    if (url.origin !== origin || url.search !== '') {
        return null;
    }
    // Stock だけは #見出し が付いてもページを指す（/wiki/ は前の名前の URL）
    if (/^\/(?:stock|wiki)\/./.test(url.pathname)) {
        // 長すぎる道は口が束ごと断るので、送らない（KitThingsController::cards）
        return url.pathname.length > MAX_PATH ? null : { kind: 'stock', path: url.pathname };
    }
    if (url.hash !== '') {
        return null;
    }
    for (const [kind, root] of BY_ID) {
        const rest = url.pathname.startsWith(`${root}/`) ? url.pathname.slice(root.length) : '';
        const id = Number(/^\/([1-9]\d*)\/?$/.exec(rest)?.[1]);
        if (Number.isSafeInteger(id)) {
            return { kind, path: `${root}/${id}` };
        }
    }

    return null;
}

/** リンクの字が URL そのもの（字を書き替えていない）か。日本語の URL は字とリンク先でエンコードが違うので、そろえて比べる */
export function showsOwnUrl(shown: string, href: string): boolean {
    const text = shown.trim();
    if (!/^https?:\/\//i.test(text)) {
        return false;
    }
    try {
        return new URL(text).href === new URL(href).href;
    } catch {
        return false;
    }
}

/** カード・null（見られないか、無い） */
export type KitAnswer = KitCard | null;

/** 1 回に尋ねる数と、問い合わせの URL の長さの上限（日本語の Stock の題は長くなる。nginx は 8KB で断る） */
const BATCH_COUNT = 50;
const BATCH_LENGTH = 4000;
/** 控えがこれより古ければ、控えを見せたまま取り直す（答えたあとに「答える」と出し続けないため） */
const FRESH_MS = 30_000;

const known = new Map<string, { answer: KitAnswer; at: number }>();
const running = new Map<string, Promise<KitAnswer | undefined>>();
let queue: { path: string; resolve: (answer: KitAnswer | undefined) => void }[] = [];

export function cachedKitCard(path: string): KitAnswer | undefined {
    return known.get(path)?.answer;
}

/** カードの中身。同じ瞬間に描かれたリンクは一度にまとめて尋ねる。取り寄せられなければ、控えか undefined */
export function loadKitCard(path: string, now: number = Date.now()): Promise<KitAnswer | undefined> {
    const hit = known.get(path);
    if (hit !== undefined && now - hit.at < FRESH_MS) {
        return Promise.resolve(hit.answer);
    }
    const pending = running.get(path);
    if (pending !== undefined) {
        return pending;
    }
    const promise = new Promise<KitAnswer | undefined>((resolve) => {
        if (queue.length === 0) {
            queueMicrotask(flush);
        }
        queue.push({ path, resolve });
    });
    running.set(path, promise);

    return promise;
}

function flush(): void {
    const all = queue;
    queue = [];
    let batch: typeof queue = [];
    let length = 0;
    for (const item of all) {
        const size = queryOf([item.path]).length + 1;
        if (batch.length > 0 && (batch.length >= BATCH_COUNT || length + size > BATCH_LENGTH)) {
            void ask(batch);
            batch = [];
            length = 0;
        }
        batch.push(item);
        length += size;
    }
    void ask(batch);
}

function queryOf(paths: string[]): string {
    return new URLSearchParams(paths.map((path) => ['href[]', path])).toString();
}

async function ask(batch: typeof queue): Promise<void> {
    let cards: Record<string, KitAnswer> | null = null;
    try {
        const res = await fetch(`/kit/cards?${queryOf(batch.map(({ path }) => path))}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) {
            cards = ((await res.json()) as { cards?: Record<string, KitAnswer> }).cards ?? null;
        }
    } catch {
        // つながらない。下で控えか undefined を返し、次に描くときにまた尋ねる
    }
    for (const { path, resolve } of batch) {
        running.delete(path);
        const answer = cards?.[path];
        if (answer !== undefined) {
            known.set(path, { answer, at: Date.now() });
        }
        resolve(known.get(path)?.answer);
    }
}
