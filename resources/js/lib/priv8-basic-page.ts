/**
 * priv8: 基本3ページ（pages/priv8/basic-page.tsx）の、表示の組み立て。
 * 画像の無いところには必ずダミー画像を出す（public/priv8/dummy）。
 */
export const DUMMY_COUNT = 12;

const pick = (kind: 'landscape' | 'avatar', seed: number) => `/priv8/dummy/${kind}-${String((Math.abs(Math.trunc(seed)) % DUMMY_COUNT) + 1).padStart(2, '0')}.jpg`;

/** キービジュアル・グループのタイル。グループと人で同じ絵にならないよう、種をずらす */
export const dummyLandscape = (id: number, kind: 'member' | 'group' = 'group') => pick('landscape', kind === 'member' ? id * 7 + 3 : id);
export const dummyAvatar = (id: number) => pick('avatar', id);

/** 顔の丸の並び: 4人・5人・4人…と段ごとに数を変える（単調にしない、2026-12-03） */
export function staggerRows<T>(items: T[], sizes: readonly number[] = [4, 5]): T[][] {
    const rows: T[][] = [];
    let at = 0;
    for (let i = 0; at < items.length; i++) {
        const size = sizes[i % sizes.length] ?? 4;
        rows.push(items.slice(at, at + size));
        at += size;
    }
    return rows;
}

/** バッジの数（99 を超えたら 99+） */
export const badgeLabel = (n: number) => (n > 99 ? '99+' : String(n));

/** 短い URL（priv8-short-urls）: /member/12 → /m12、/groups/3 → /g3。下の階層や他の URL はそのまま */
export function shortHref(href: string): string {
    return href.replace(/^\/member\/(\d+)$/, '/m$1').replace(/^\/groups\/(\d+)$/, '/g$1');
}
