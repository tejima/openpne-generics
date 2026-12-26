/**
 * priv8: 本文に貼ったマップのリンク（/map/{id}・?f=オブジェクト・?pin=group:3）を見分けて、カードの中身を取り寄せる
 * （map-sns-place-link）。答えは画面を移っても使い回す。見られないマップは hidden。
 */

export interface MapLinkRef {
    mapId: number;
    featureId: number | null;
    pin: string | null;
    noteId: number | null;
}

/** 自分のサイトの /map/{id}（?f= か ?pin= か ?note= が付いてもよい）なら、その中身 */
export function mapLinkOf(href: string, origin: string): MapLinkRef | null {
    let url: URL;
    try {
        url = new URL(href, origin);
    } catch {
        return null;
    }
    if (url.origin !== origin) {
        return null;
    }
    const match = /^\/map\/(\d+)\/?$/.exec(url.pathname);
    if (match === null || url.hash !== "") {
        return null;
    }
    const mapId = Number(match[1]);
    const f = url.searchParams.get("f");
    const pin = url.searchParams.get("pin");
    const note = url.searchParams.get("note");
    const featureId = f !== null && /^\d+$/.test(f) ? Number(f) : null;
    if (!Number.isSafeInteger(mapId) || mapId <= 0) {
        return null;
    }

    return {
        mapId,
        featureId,
        pin: pin !== null && /^(group|member):\d+$/.test(pin) ? pin : null,
        noteId: note !== null && /^\d+$/.test(note) ? Number(note) : null,
    };
}

export function mapLinkKey(ref: MapLinkRef): string {
    return `${ref.mapId}|${ref.featureId ?? ""}|${ref.pin ?? ""}|${ref.noteId ?? ""}`;
}

/** App\Features\Priv8Maps\MapLinkCard */
export interface MapLinkCardData {
    mapId: number;
    mapTitle: string;
    kind?: "feature" | "group" | "member" | "note" | "map";
    missing?: true;
    name?: string;
    note?: string | null;
    icon?: string | null;
    color?: string | null;
    imageUrl?: string | null;
    /** 付箋: 貼った人（退会していれば null）・返信の数・解決済みか */
    author?: string | null;
    replies?: number;
    resolved?: boolean;
    window?: {
        lat: number;
        lng: number;
        image?: { url: string; x: number; y: number; aspect: number };
        tiles?: { url: string; attribution: string };
    };
}

export type MapLinkAnswer = { card: MapLinkCardData } | { hidden: true };

const known = new Map<string, MapLinkAnswer>();
const pending = new Map<string, Promise<MapLinkAnswer | null>>();

export function cachedMapLink(ref: MapLinkRef): MapLinkAnswer | undefined {
    return known.get(mapLinkKey(ref));
}

/** カードの中身。取り寄せられなければ null（URL のまま見せ、次に描くときにまた尋ねる） */
export function loadMapLink(ref: MapLinkRef): Promise<MapLinkAnswer | null> {
    const key = mapLinkKey(ref);
    const hit = known.get(key);
    if (hit !== undefined) {
        return Promise.resolve(hit);
    }
    const running = pending.get(key);
    if (running) {
        return running;
    }
    const query = new URLSearchParams();
    if (ref.featureId !== null) query.set("f", String(ref.featureId));
    if (ref.pin !== null) query.set("pin", ref.pin);
    if (ref.noteId !== null) query.set("note", String(ref.noteId));
    const promise = fetch(`/map/${ref.mapId}/card?${query.toString()}`, {
        headers: { Accept: "application/json" },
        credentials: "same-origin",
    })
        .then(async (res): Promise<MapLinkAnswer | null> => {
            if (res.status === 404 || res.status === 403) {
                return { hidden: true };
            }
            if (!res.ok) {
                return null;
            }
            const body = (await res.json()) as { card?: MapLinkCardData };

            return body.card ? { card: body.card } : null;
        })
        .catch(() => null)
        .then((answer) => {
            pending.delete(key);
            if (answer !== null) {
                known.set(key, answer);
            }

            return answer;
        });
    pending.set(key, promise);

    return promise;
}
