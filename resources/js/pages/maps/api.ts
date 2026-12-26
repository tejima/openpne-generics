import { xsrfHeader } from "@/lib/csrf";
import type {
    FeatureFields,
    FeatureKind,
    Geometry,
    MapChange,
    MapFeature,
    MapInfo,
    MapLayer,
    PinKind,
    PlaceDiary,
    MapNote,
} from "./types";

/** priv8: マップの画面から送る JSON の呼び出し。422 はサーバーの文言で投げ直す。 */

export class MapApiError extends Error {}

async function call<T>(
    url: string,
    init: { method?: string; body?: unknown; form?: FormData } = {},
): Promise<T> {
    const headers: Record<string, string> = {
        ...xsrfHeader(),
        Accept: "application/json",
    };
    let body: BodyInit | undefined;
    if (init.form) {
        body = init.form;
    } else if (init.body !== undefined) {
        headers["Content-Type"] = "application/json";
        body = JSON.stringify(init.body);
    }
    const res = await fetch(url, {
        method: init.method ?? (body ? "POST" : "GET"),
        headers,
        credentials: "same-origin",
        body,
    });
    if (!res.ok) {
        let message =
            res.status === 403
                ? "この操作はできません"
                : res.status === 404
                  ? "もう消されたか、見られなくなっています"
                  : res.status === 413
                  ? "ファイルが大きすぎます"
                  : "うまくいきませんでした";
        try {
            const json = (await res.json()) as {
                message?: string;
                errors?: Record<string, string[]>;
            };
            const first = json.errors
                ? Object.values(json.errors)[0]?.[0]
                : undefined;
            // 422 のほかの message は枠組みの英語の文（「No query results for model …」など）なので出さない
            message = first ?? (res.status === 422 ? json.message : undefined) ?? message;
        } catch {
            // 本文が JSON でなければ、決まった文言のまま
        }
        throw new MapApiError(message);
    }
    return (await res.json()) as T;
}

export function createFeature(
    mapId: number,
    kind: FeatureKind,
    geometry: Geometry,
    fields: Partial<FeatureFields>,
): Promise<{ feature: MapFeature }> {
    return call(`/map/${mapId}/features`, {
        body: { kind, geometry, ...fields },
    });
}

export function updateFeature(
    mapId: number,
    id: number,
    patch: Partial<FeatureFields> & { geometry?: Geometry },
): Promise<{ feature: MapFeature }> {
    return call(`/map/${mapId}/features/${id}`, { body: patch });
}

export function deleteFeature(
    mapId: number,
    id: number,
): Promise<{ ok: true }> {
    return call(`/map/${mapId}/features/${id}/delete`, { body: {} });
}

export function uploadImage(
    mapId: number,
    id: number,
    file: File,
): Promise<{ feature: MapFeature }> {
    const form = new FormData();
    form.append("image", file);
    return call(`/map/${mapId}/features/${id}/images`, { form });
}

export function deleteImage(
    mapId: number,
    id: number,
    name: string,
): Promise<{ feature: MapFeature }> {
    return call(`/map/${mapId}/features/${id}/images/${name}/delete`, {
        body: {},
    });
}

export interface LayerFields {
    name: string;
    description: string;
    color: string;
    icon: string;
    visible: boolean;
}

export function createLayer(
    mapId: number,
    fields: LayerFields,
): Promise<{ layer: MapLayer }> {
    return call(`/map/${mapId}/layers`, { body: fields });
}

export function updateLayer(
    mapId: number,
    id: number,
    fields: LayerFields,
): Promise<{ layer: MapLayer }> {
    return call(`/map/${mapId}/layers/${id}`, { body: fields });
}

export function orderLayers(
    mapId: number,
    ids: number[],
): Promise<{ layers: MapLayer[] }> {
    return call(`/map/${mapId}/layers/order`, { body: { ids } });
}

export function deleteLayer(mapId: number, id: number): Promise<{ ok: true }> {
    return call(`/map/${mapId}/layers/${id}/delete`, { body: {} });
}

export interface MapSettings {
    title: string;
    background: MapInfo["background"];
    pinMode: MapInfo["pinMode"];
    pinSize: MapInfo["pinSize"];
    pinZoom: number | null;
    description: string;
    scope: MapInfo["scope"];
    groupId: number | null;
    editScope: MapInfo["editScope"];
    editGroupId: number | null;
    centerLat: number;
    centerLng: number;
    zoom: number;
    tileUrl: string;
    tileAttribution: string;
}

export function saveSettings(
    mapId: number,
    settings: MapSettings,
): Promise<{ map: MapInfo }> {
    return call(`/map/${mapId}/settings`, { body: settings });
}

export function fetchHistory(
    mapId: number,
    featureId?: number,
    target?: { kind: PinKind; id: number },
): Promise<{ changes: MapChange[] }> {
    const q = featureId
        ? `?feature=${featureId}`
        : target
          ? `?${target.kind}=${target.id}`
          : "";
    return call(`/map/${mapId}/history${q}`);
}

/** その場所の「ここでの日記」。target は "feature:12"・"group:3"・"member:5" */
export function fetchPlaceDiaries(
    mapId: number,
    target: string,
): Promise<{ diaries: PlaceDiary[] }> {
    return call(`/map/${mapId}/diaries?target=${encodeURIComponent(target)}`);
}

/** 地図の上の付箋（map-sticky-notes） */
export function createNote(
    mapId: number,
    lat: number,
    lng: number,
    body: string,
): Promise<{ note: MapNote }> {
    return call(`/map/${mapId}/notes`, { body: { lat, lng, body } });
}

export function updateNote(
    mapId: number,
    id: number,
    fields: { body?: string; lat?: number; lng?: number },
): Promise<{ note: MapNote }> {
    return call(`/map/${mapId}/notes/${id}`, { body: fields });
}

export function resolveNote(
    mapId: number,
    id: number,
    resolved: boolean,
): Promise<{ note: MapNote }> {
    return call(`/map/${mapId}/notes/${id}/resolve`, { body: { resolved } });
}

export function deleteNote(mapId: number, id: number): Promise<unknown> {
    return call(`/map/${mapId}/notes/${id}/delete`, { method: "POST" });
}

export function replyNote(
    mapId: number,
    id: number,
    body: string,
): Promise<{ note: MapNote }> {
    return call(`/map/${mapId}/notes/${id}/replies`, { body: { body } });
}

export function deleteNoteReply(
    mapId: number,
    id: number,
    replyId: number,
): Promise<{ note: MapNote }> {
    return call(`/map/${mapId}/notes/${id}/replies/${replyId}/delete`, {
        method: "POST",
    });
}

/** グループ・メンバーのピンを置く・動かす。position が null なら「未配置」に戻す。 */
export function placePin(
    mapId: number,
    kind: PinKind,
    id: number,
    position: { lat: number; lng: number } | null,
): Promise<{ position: { lat: number; lng: number } | null }> {
    return call(`/map/${mapId}/pins/${kind}/${id}`, {
        body: position ?? { lat: null, lng: null },
    });
}

/** 背景の画像を置く（置き換える）。背景は画像のモードになる。 */
export function uploadBackground(
    mapId: number,
    file: File,
): Promise<{ map: MapInfo }> {
    const form = new FormData();
    form.append("image", file);
    return call(`/map/${mapId}/background`, { form });
}

/** 未配置のグループ・メンバーを、まとめて地図に置く（置けないもの・置いてあるものは飛ばす）。 */
export function arrangePins(
    mapId: number,
    kind: PinKind,
    pins: { id: number; lat: number; lng: number }[],
): Promise<{ placed: { id: number; lat: number; lng: number }[] }> {
    return call(`/map/${mapId}/pins/${kind}/arrange`, { body: { pins } });
}

/** ほかの人の変更（polish-map-live）。版の印が同じなら changed: false だけが返る */
export type LiveAnswer =
    | { stamp: string; changed: false }
    | {
          stamp: string;
          changed: true;
          lastChangeId: number;
          recent: import("./live").LiveChange[];
          features: MapFeature[];
          groupPins: import("./types").EntityPin[];
          memberPins: import("./types").EntityPin[];
          notes: MapNote[];
      };

export function fetchLive(mapId: number, stamp: string, after: number): Promise<LiveAnswer> {
    const q = new URLSearchParams({ stamp, after: String(after) });
    return call<LiveAnswer>(`/map/${mapId}/live?${q.toString()}`);
}
