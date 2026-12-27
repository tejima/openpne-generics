/**
 * priv8 SNS ツールキット（App\Features\Priv8Kit、2026-12-19）の画面側の口。ジェネリックアプリ（Flow・Stock・Map・Form）は
 * @・# の候補をここから引く。決まり（自分も出す・ログイン停止とブロックを外す・一覧に出さないグループを外す）はサーバーが持つ。
 */

/** @ の候補の URL（candidatesUrlFor に渡す）。group を付けると、そのグループのメンバーだけ */
export function kitMembersEndpoint(group?: number | null): string {
    return group ? `/kit/members?group=${group}` : '/kit/members';
}

export interface KitMember {
    id: number;
    /** 素の名前（本文に「@名前」で書く） */
    name: string;
    /** 飾り付きの名前（バッジの絵文字付き。見せるとき用） */
    displayName: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

export type KitTagKind = 'group' | 'stock';

export interface KitTag {
    kind: KitTagKind;
    id: number | null;
    name: string;
    icon: string | null;
    href: string;
}

/** # の候補（グループ・Stock のページを種類つきで） */
export async function searchKitTags(q: string, kinds: KitTagKind[] = ['group', 'stock'], signal?: AbortSignal): Promise<KitTag[]> {
    try {
        const res = await fetch(`/kit/tags?q=${encodeURIComponent(q)}&kinds=${kinds.join(',')}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal });
        if (!res.ok) return [];
        return ((await res.json()) as { tags?: KitTag[] }).tags ?? [];
    } catch {
        return [];
    }
}

/** 人の参照（App\Features\Priv8MemberNames\MemberNames::ref）。名前には所属の絵文字が付いている */
export interface KitMemberRef {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

/** ジェネリックアプリの物の種類（App\Features\Priv8Kit\KitSource） */
export type KitKind = 'form' | 'map' | 'stock' | 'ticket' | 'circular' | SiteAppKind;

/** このサイトだけのアプリの種類（resources/js/site/apps.ts） */
export type SiteAppKind = `site-${string}`;

/** ジェネリックアプリの物のカード（App\Features\Priv8Kit\KitCard）。line と action は見る人によって違う */
export interface KitCard {
    kind: KitKind;
    id: number;
    href: string;
    title: string;
    /** 状態の一行（「12/25 18:00 まで ・ 回答 3件」） */
    line: string | null;
    /** 見る人が次にすること。primary は、まだしていないこと（「答える」など） */
    action: { label: string; primary: boolean } | null;
    imageUrl: string | null;
    status: 'open' | 'closed' | 'draft' | null;
    /** このグループのメンバーだけに見える物なら、そのグループ */
    group: { id: number; name: string; href: string } | null;
}

/** ジェネリックアプリの物に触れている SNS の書き込み（App\Features\Priv8Kit\KitRefs） */
export interface KitRef {
    kind: 'diary' | 'topic' | 'event' | 'timeline' | 'talk';
    id: number;
    href: string;
    /** 日記・トピック・イベントの題。Flow・タイムラインは null */
    title: string | null;
    /** 本文の書き出し（リンクは除く）。リンクだけの書き込みは null */
    excerpt: string | null;
    /** 退会していれば null */
    author: { id: number; name: string; imageUrl: string | null; avatarColor: string | null; isAi: boolean } | null;
    group: { id: number; name: string; href: string } | null;
    at: string | null;
}

async function kitGet<T>(url: string, signal?: AbortSignal): Promise<T | null> {
    try {
        const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal });

        return res.ok ? ((await res.json()) as T) : null;
    } catch {
        return null;
    }
}

/** グループの物・そのメンバーが作った物。取り寄せられなければ null（オフのサイトもこれ） */
export async function loadKitThings(of: { group: number } | { member: number }, signal?: AbortSignal): Promise<KitCard[] | null> {
    const query = 'group' in of ? `group=${of.group}` : `member=${of.member}`;

    return (await kitGet<{ things: KitCard[] }>(`/kit/things?${query}`, signal))?.things ?? null;
}

/** その物（/forms/3 など）に触れている書き込みのうち、見る人が読めるもの。取り寄せられなければ null */
export async function loadKitRefs(href: string, signal?: AbortSignal): Promise<KitRef[] | null> {
    return (await kitGet<{ refs: KitRef[] }>(`/kit/refs?href=${encodeURIComponent(href)}`, signal))?.refs ?? null;
}

/** その物のことを書ける所（App\Features\Priv8Kit\KitPlaces） */
export interface KitPlaces {
    /** 書ける Flow のチャンネル（最近話した順） */
    channels: { id: number; name: string; emoji: string | null; imageUrl: string | null }[];
    diary: boolean;
    /** その物を見られるのがグループのメンバーだけなら、そのグループの名前 */
    groupOnly: string | null;
}

export async function loadKitPlaces(href: string, signal?: AbortSignal): Promise<KitPlaces | null> {
    return kitGet<KitPlaces>(`/kit/places?href=${encodeURIComponent(href)}`, signal);
}

/**
 * Flow の書きかけに、物のリンクを足す。もう入っていれば何も足さない（書きかけの字とメンションの位置は動かさない）。
 * 後ろの空白は、続けて書いた字がリンクにくっつかないため。
 */
export function draftWithLink(draft: string, link: string): string {
    if (draft.split(/\s+/).includes(link)) {
        return draft;
    }

    return `${draft}${draft === '' || draft.endsWith('\n') ? '' : '\n'}${link} `;
}
