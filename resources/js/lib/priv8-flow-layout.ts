/**
 * priv8: /flow のチャンネル（グループ）の並びとカテゴリー（App\Features\Priv8Flow\FlowLayout）。
 * 管理者が並べ替えるときの、手元での動かし方。保存は toLayoutPayload の形で POST /flow/layout へ。
 *
 * 先頭の区画（id が null・名前なし）はカテゴリーの外。いつも先頭にあり、動かしたり消したりしない。
 * 新しく作ったカテゴリーは、保存するまで負の id で区別する（サーバーは id を作り直す）。
 */
export interface FlowChannel {
    id: number;
    name: string;
    imageUrl: string | null;
    /** priv8: アイコンの絵文字（無ければ「#」） */
    emoji?: string | null;
    /** priv8: 絵文字や「#」の代わりに出す画像（manager-image） */
    picture?: string | null;
}

export interface FlowSection {
    id: number | null;
    name: string;
    groups: FlowChannel[];
}

export const MAX_CATEGORY_NAME = 60;

/** 区画の並びに、カテゴリーの外が先頭に一つあるようにする（サーバーが空の区画を落としていても） */
export function withUncategorized(sections: FlowSection[]): FlowSection[] {
    const outside = sections.find((s) => s.id === null) ?? { id: null, name: '', groups: [] };
    return [outside, ...sections.filter((s) => s.id !== null)];
}

/** チャンネルを、区画 to の index 番目へ動かす（同じ区画の中でも、ほかの区画へでも） */
export function moveChannel(sections: FlowSection[], groupId: number, to: number | null, index: number): FlowSection[] {
    const channel = sections.flatMap((s) => s.groups).find((g) => g.id === groupId);
    if (!channel || !sections.some((s) => s.id === to)) return sections;
    const from = sections.find((s) => s.groups.some((g) => g.id === groupId))!;
    const fromIndex = from.groups.findIndex((g) => g.id === groupId);
    // 同じ区画で後ろへ動かすときは、抜いた分だけ前に詰まる
    const at = from.id === to && fromIndex < index ? index - 1 : index;
    return sections.map((s) => {
        const groups = s.groups.filter((g) => g.id !== groupId);
        if (s.id === to) groups.splice(Math.max(0, Math.min(at, groups.length)), 0, channel);
        return { ...s, groups };
    });
}

/**
 * キーボードで一つ上・下へ。区画の端では、隣の区画（上なら前の区画の最後、下なら次の区画の最初）へ移る。
 */
export function stepChannel(sections: FlowSection[], groupId: number, delta: -1 | 1): FlowSection[] {
    const si = sections.findIndex((s) => s.groups.some((g) => g.id === groupId));
    const here = sections[si];
    if (!here) return sections;
    const gi = here.groups.findIndex((g) => g.id === groupId);
    const next = gi + delta;
    if (next >= 0 && next < here.groups.length) {
        return moveChannel(sections, groupId, here.id, delta === 1 ? next + 1 : next);
    }
    const neighbour = sections[si + delta];
    if (!neighbour) return sections;
    return moveChannel(sections, groupId, neighbour.id, delta === 1 ? 0 : neighbour.groups.length);
}

/** カテゴリーを、カテゴリーの中で index 番目へ（カテゴリーの外より前には出ない） */
export function moveCategory(sections: FlowSection[], categoryId: number, index: number): FlowSection[] {
    const [outside, ...categories] = sections;
    const from = categories.findIndex((c) => c.id === categoryId);
    const moving = categories[from];
    if (!outside || !moving) return sections;
    const rest = categories.filter((c) => c.id !== categoryId);
    const at = from < index ? index - 1 : index;
    rest.splice(Math.max(0, Math.min(at, rest.length)), 0, moving);
    return [outside, ...rest];
}

export function stepCategory(sections: FlowSection[], categoryId: number, delta: -1 | 1): FlowSection[] {
    const from = sections.slice(1).findIndex((c) => c.id === categoryId);
    if (from < 0) return sections;
    return moveCategory(sections, categoryId, delta === 1 ? from + 2 : from - 1);
}

export function addCategory(sections: FlowSection[], name: string): FlowSection[] {
    const lowest = Math.min(0, ...sections.map((s) => s.id ?? 0));
    return [...sections, { id: lowest - 1, name: cleanName(name), groups: [] }];
}

export function renameCategory(sections: FlowSection[], categoryId: number, name: string): FlowSection[] {
    return sections.map((s) => (s.id === categoryId ? { ...s, name: cleanName(name) } : s));
}

/** カテゴリーを消す。中のチャンネルはカテゴリーの外の最後へ出す */
export function removeCategory(sections: FlowSection[], categoryId: number): FlowSection[] {
    const removed = sections.find((s) => s.id === categoryId);
    if (!removed || removed.id === null) return sections;
    return sections
        .filter((s) => s.id !== categoryId)
        .map((s) => (s.id === null ? { ...s, groups: [...s.groups, ...removed.groups] } : s));
}

function cleanName(name: string): string {
    const trimmed = [...name.trim()].slice(0, MAX_CATEGORY_NAME).join('');
    return trimmed === '' ? 'カテゴリー' : trimmed;
}

export interface LayoutPayload {
    uncategorized: number[];
    categories: { id: number | null; name: string; groupIds: number[] }[];
}

export function toLayoutPayload(sections: FlowSection[]): LayoutPayload {
    return {
        uncategorized: sections.filter((s) => s.id === null).flatMap((s) => s.groups.map((g) => g.id)),
        categories: sections
            .filter((s) => s.id !== null)
            .map((s) => ({ id: s.id !== null && s.id > 0 ? s.id : null, name: s.name, groupIds: s.groups.map((g) => g.id) })),
    };
}
