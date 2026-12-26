import "leaflet/dist/leaflet.css";
import "@geoman-io/leaflet-geoman-free/dist/leaflet-geoman.css";
import type * as Leaflet from "leaflet";
import {
    useEffect,
    useImperativeHandle,
    useRef,
    useState,
    type Ref,
} from "react";
import {
    featureColor,
    featureIcon,
    freeSpots,
    geometryBounds,
    normalizeGeometry,
    toLatLng,
    toPosition,
} from "./geometry";
import { dummyLandscape } from "@/lib/priv8-basic-page";
import type {
    FeatureKind,
    Geometry,
    EntityPin,
    MapFeature,
    MapLayer,
    PinStyle,
} from "./types";
import {
    PIN_LABEL_MIN_FIXED_SCALE,
    PIN_LABEL_MIN_SCALE,
    pinKey,
    pinScale,
} from "./types";

/**
 * priv8: マップの地図の部分（Leaflet）。保存の形（GeoJSON）から毎回描き、表示のライブラリの状態は
 * 持ち帰らない。描く・形を変えるは Leaflet-Geoman（グローバルの L を使うので、Leaflet を先に読み込む）。
 *
 * 背景のタイルは見ている範囲の分だけを Leaflet が取る（先読みや一括の取得はしない。OSM の Tile Usage Policy）。
 */

export interface MapCanvasHandle {
    /** 描いている線・面を終える（スマホで最後の点を押し直さなくてよいように） */
    finishDraw(): void;
    /** 描いている線・面の最後の点を取り消す */
    undoVertex(): void;
    /** 形を変えている途中の形（保存する形） */
    editedGeometry(): Geometry | null;
    /** 動かしている途中のグループのピンの位置 */
    editedPinPosition(): { lat: number; lng: number } | null;
    /** その位置が見えるように動かす */
    focusPoint(lat: number, lng: number): void;
    /** そのオブジェクトが見える位置へ動かす */
    focus(feature: MapFeature): void;
    /** 自分の現在地の青い点と精度の円（null で消す）。自分の画面だけに出す（polish-map-locate） */
    showLocation(at: { lat: number; lng: number; accuracy: number } | null): void;
    /** いまの表示の中心とズーム（初期の表示位置にする） */
    view(): { lat: number; lng: number; zoom: number } | null;
    /**
     * 「全部並べる」の位置（map-arrange-polish）: いま見ている範囲で、置いてあるピン・付箋と重ならない所を n 個。
     * 範囲の中で足りないときは下へはみ出して続け、overflow を true にする
     */
    arrangeSpots(n: number): {
        spots: { lat: number; lng: number }[];
        overflow: boolean;
    } | null;
    /** 画面の点（clientX・clientY）が地図の上なら、その位置（地図の上に重ねた枠の上なら null） */
    latLngAt(x: number, y: number): { lat: number; lng: number } | null;
}

/** 移動モードで放したもの。target は "feature:1"・"group:2"・"member:3"・"note:4" */
export interface MovedItem {
    target: string;
    lat: number;
    lng: number;
}

interface Props {
    ref?: Ref<MapCanvasHandle>;
    tileUrl: string;
    /** ピンの大きさ（画面で固定か、地図・画像に合わせるか） */
    pinStyle: PinStyle;
    /** 背景を一枚の画像にするとき（null なら OpenStreetMap）。開いたあとは変えない（変えるときは作り直す） */
    image: { url: string; width: number; height: number } | null;
    attribution: string;
    maxZoom: number;
    center: [number, number];
    zoom: number;
    features: MapFeature[];
    layers: Map<number, MapLayer>;
    selectedId: number | null;
    shapeEditId: number | null;
    drawKind: FeatureKind | null;
    /**
     * 移動モード。地図は動かせない（ドラッグ・ズームを止める）代わりに、動かせるピン（自分が直せるオブジェクトのピン、
     * 動かせるグループ・メンバー、動かせる付箋）をすぐにドラッグで動かせる。放したら onMoved。
     * 何もない所を引くと枠で囲んで選び、選んだものはまとめて動く（map-arrange-polish）
     */
    moveMode: boolean;
    /** 移動モードで放したもの（まとめて動かしたときは全部）。一度の操作で一回呼ぶ */
    onMoved: (moves: MovedItem[]) => void;
    /** 移動モードで選んでいる数が変わったとき */
    onPickChange: (count: number) => void;
    onSelect: (id: number | null) => void;
    onDrawn: (kind: FeatureKind, geometry: Geometry) => void;
    /** 地図ができたとき（直リンクのピンへ飛ぶのは、これのあと） */
    onReady?: () => void;
    /** 地図に置いたグループ（出すものだけ） */
    /** グループ・メンバーのピン（置いてあるもの）。キーは pinKey（"group:3"） */
    entityPins: EntityPin[];
    selectedPinKey: string | null;
    pinMoveKey: string | null;
    onSelectPin: (key: string) => void;
    /** みんなの写真（日記の写真）。場所のピンの右上に小さな丸で出し、押すとその場所を選ぶ */
    photos: PhotoMarker[];
    onSelectPhoto: (target: string) => void;
    /** 地図の上の付箋。押すと付箋のパネル。draft はこれから貼る付箋（id は 0） */
    notes: NoteMarker[];
    selectedNoteId: number | null;
    onSelectNote: (id: number) => void;
}

export interface NoteMarker {
    id: number;
    lat: number;
    lng: number;
    text: string;
    replies: number;
    resolved: boolean;
    draft: boolean;
    /** 移動モードでドラッグできるか（貼った人とマップを編集できる人） */
    canMove: boolean;
}

export interface PhotoMarker {
    target: string;
    lat: number;
    lng: number;
    url: string;
    count: number;
}

type L = typeof Leaflet;

interface Entry {
    key: string;
    layer: Leaflet.Layer;
}

/** ラベルを出し始めるズーム（これより引くと名前は隠す） */
const LABEL_ZOOM = 17;

const GEOMAN_SHAPE: Record<FeatureKind, string> = {
    point: "Marker",
    line: "Line",
    polygon: "Polygon",
};

let loading: Promise<L> | null = null;

function loadLeaflet(): Promise<L> {
    loading ??= (async () => {
        const mod = (await import("leaflet")) as unknown as { default?: L } & L;
        const L = mod.default ?? mod;
        (window as unknown as { L: L }).L = L;
        await import("@geoman-io/leaflet-geoman-free");
        return L;
    })();
    return loading;
}

/** 画像のモードの範囲: 左上が [0, 0]、長い辺が 100（[緯度, 経度] の形で [-y, x]） */
export function imageBoundsOf(image: {
    width: number;
    height: number;
}): [[number, number], [number, number]] {
    const s = 100 / Math.max(image.width, image.height, 1);
    return [
        [-image.height * s, 0],
        [0, image.width * s],
    ];
}

/** グループ・メンバーのピンの中身。グループは画像（無ければダミーの風景）、メンバーはアバター（無ければ頭文字） */
function pinHtml(p: EntityPin, selected: boolean, scale: number): string {
    const style = `--s:${scale}`;
    const cls = `priv8-map-group${p.kind === "member" ? " priv8-map-group--member" : ""}${selected ? " is-selected" : ""}`;
    // priv8: 画像の無いグループは、グループのアイコンの絵文字
    if (!p.imageUrl && p.kind === "group" && p.emoji) {
        return `<span class="${cls} priv8-map-group--initial priv8-map-group--emoji" style="${style}">${escapeHtml(p.emoji)}</span>`;
    }
    if (p.imageUrl || p.kind === "group") {
        const src = p.imageUrl ?? dummyLandscape(p.id);
        return `<span class="${cls}" style="${style}"><img src="${escapeHtml(src)}" alt=""></span>`;
    }
    const color = /^#[0-9a-fA-F]{3,8}$/.test(p.avatarColor ?? "")
        ? p.avatarColor
        : "#64748b";
    return `<span class="${cls} priv8-map-group--initial" style="--avatar:${color};${style}">${escapeHtml([...p.name][0] ?? "?")}</span>`;
}

function escapeHtml(s: string): string {
    return s.replace(
        /[&<>"']/g,
        (c) =>
            ({
                "&": "&amp;",
                "<": "&lt;",
                ">": "&gt;",
                '"': "&quot;",
                "'": "&#39;",
            })[c] ?? c,
    );
}

/** priv8: 絵文字だけのピンの大きさ（px、表示の倍率を掛ける前） */
const EMOJI_PIN = 30;

function pinIcon(
    L: L,
    color: string,
    icon: string,
    selected: boolean,
    scale: number,
): Leaflet.DivIcon {
    // priv8: 絵文字があれば、しずく形で囲わず絵文字だけを、場所の点の真上（中心）に出す。名前は絵文字のすぐ下
    if (icon) {
        const size = EMOJI_PIN * scale;
        return L.divIcon({
            className: "priv8-map-pin",
            html: `<span class="priv8-map-emoji${selected ? " is-selected" : ""}" style="--s:${scale}">${escapeHtml(icon)}</span>`,
            iconSize: [size, size],
            iconAnchor: [size / 2, size / 2],
            tooltipAnchor: [0, size / 2 - 2 * scale],
        });
    }
    return L.divIcon({
        className: "priv8-map-pin",
        html: `<span class="priv8-map-pin__body${selected ? " is-selected" : ""}" style="--pin:${color};--s:${scale}"><span class="priv8-map-pin__icon">${escapeHtml(icon)}</span></span>`,
        iconSize: [32 * scale, 40 * scale],
        iconAnchor: [16 * scale, 40 * scale],
        tooltipAnchor: [0, -38 * scale],
    });
}

export function MapCanvas({
    ref,
    image,
    pinStyle,
    tileUrl,
    attribution,
    maxZoom,
    center,
    zoom,
    features,
    layers,
    selectedId,
    shapeEditId,
    drawKind,
    moveMode,
    onMoved,
    onPickChange,
    onSelect,
    onDrawn,
    onReady,
    entityPins,
    selectedPinKey,
    pinMoveKey,
    onSelectPin,
    photos,
    onSelectPhoto,
    notes,
    selectedNoteId,
    onSelectNote,
}: Props) {
    const holder = useRef<HTMLDivElement>(null);
    const [lib, setLib] = useState<L | null>(null);
    // 名前のラベルを出すか（引いて見ているときは隠す）。className は React が持つので状態にする
    const [zoomNow, setZoomNow] = useState(zoom);
    // 画像のモードで、開いたとき（画像の全体が見えるとき）の倍率。ピンの基準の倍率の既定
    const [fitZoom, setFitZoom] = useState<number | null>(null);
    const refZoom = pinStyle.zoom ?? (image ? (fitZoom ?? zoomNow) : zoom);
    const scale = pinScale(pinStyle, zoomNow, refZoom);
    const labels =
        pinStyle.mode === "map"
            ? scale >= PIN_LABEL_MIN_SCALE
            : scale >= PIN_LABEL_MIN_FIXED_SCALE &&
              (image !== null || zoomNow >= LABEL_ZOOM);
    const mapRef = useRef<Leaflet.Map | null>(null);
    const here = useRef<Leaflet.LayerGroup | null>(null);
    const groupRef = useRef<Leaflet.FeatureGroup | null>(null);
    const entries = useRef(new Map<number, Entry>());
    const drawing = useRef<FeatureKind | null>(null);
    // 地図のイベントからは、いつも最新の手を呼ぶ
    const handlers = useRef({
        onSelect,
        onDrawn,
        onSelectPin,
        onSelectPhoto,
        onSelectNote,
        onMoved,
        onPickChange,
    });
    handlers.current = {
        onSelect,
        onDrawn,
        onSelectPin,
        onSelectPhoto,
        onSelectNote,
        onMoved,
        onPickChange,
    };
    // 移動モードのあいだは、ピンを押しても詳細を開かない（ドラッグのつもりの押し間違いで開かないように）
    const moving = useRef(false);
    moving.current = moveMode;
    const pinEntries = useRef(new Map<string, Entry>());
    const noteMarkers = useRef(new Map<number, Leaflet.Marker>());
    // 移動モードで動かせるピン（target → マーカー）と、選んでいるもの
    const movable = useRef(new Map<string, Leaflet.Marker>());
    const picked = useRef(new Set<string>());
    const paintPicked = () => {
        for (const [target, marker] of movable.current) {
            marker
                .getElement()
                ?.classList.toggle("is-picked", picked.current.has(target));
        }
        handlers.current.onPickChange(picked.current.size);
    };

    // Leaflet を読み込んで地図を作る（一度だけ）
    useEffect(() => {
        let cancelled = false;
        const drawn = entries.current;
        const groupsDrawn = pinEntries.current;
        void loadLeaflet().then((L) => {
            if (cancelled || !holder.current || mapRef.current) {
                return;
            }
            const imageBounds = image ? imageBoundsOf(image) : null;
            const map = imageBounds
                ? // 画像のモード: 緯度・経度ではなく、画像の上の平らな座標（長い辺が 100）
                  L.map(holder.current, {
                      crs: L.CRS.Simple,
                      zoomControl: true,
                      minZoom: -2,
                      maxZoom: 6,
                      zoomSnap: 0.25,
                      tap: true,
                  } as Leaflet.MapOptions)
                : L.map(holder.current, {
                      zoomControl: true,
                      maxZoom,
                      center,
                      zoom,
                      tap: true,
                  } as Leaflet.MapOptions);
            map.attributionControl.setPrefix(false);
            if (image && imageBounds) {
                L.imageOverlay(image.url, imageBounds).addTo(map);
                map.fitBounds(imageBounds);
                setFitZoom(map.getZoom());
                map.setMaxBounds(L.latLngBounds(imageBounds).pad(0.5));
                map.setMinZoom(map.getBoundsZoom(imageBounds) - 1);
            }
            map.pm.setLang("ja");
            const group = L.featureGroup().addTo(map);
            map.on("click", () => {
                if (drawing.current === null) {
                    handlers.current.onSelect(null);
                }
            });
            map.on(
                "pm:create",
                (e: { shape: string; layer: Leaflet.Layer }) => {
                    const kind = drawing.current;
                    map.removeLayer(e.layer);
                    if (kind === null) {
                        return;
                    }
                    const raw = (
                        e.layer as Leaflet.Marker | Leaflet.Polyline
                    ).toGeoJSON().geometry as {
                        type: string;
                        coordinates: unknown;
                    };
                    const geometry = normalizeGeometry(kind, raw);
                    if (geometry) {
                        handlers.current.onDrawn(kind, geometry);
                    }
                },
            );
            const zoomed = () => setZoomNow(map.getZoom());
            map.on("zoomend", zoomed);
            zoomed();
            // パネルの開け閉めで地図の大きさが変わったら、Leaflet に測り直させる（タイルの抜けを防ぐ）
            const resize = new ResizeObserver(() =>
                map.invalidateSize({ pan: false }),
            );
            resize.observe(holder.current);
            map.on("unload", () => resize.disconnect());
            mapRef.current = map;
            groupRef.current = group;
            setLib(L);
            onReady?.();
        });
        return () => {
            cancelled = true;
            mapRef.current?.remove();
            mapRef.current = null;
            groupRef.current = null;
            drawn.clear();
            groupsDrawn.clear();
        };
        // 初期の表示位置は開いたときだけ使う（あとで設定を変えても、見ている範囲は動かさない）
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // 背景の地図
    useEffect(() => {
        const map = mapRef.current;
        if (!lib || !map || image !== null) {
            return;
        }
        const tiles = lib
            .tileLayer(tileUrl, { maxZoom, attribution })
            .addTo(map);
        tiles.bringToBack();
        return () => {
            map.removeLayer(tiles);
        };
        // image は開いたあと変えない（変えるときは作り直す）
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [lib, tileUrl, attribution, maxZoom]);

    // オブジェクトを描く。形・色・名前・選択が変わったものだけ描き直す。形を変えている途中のものは触らない
    useEffect(() => {
        const L = lib;
        const group = groupRef.current;
        if (!L || !group) {
            return;
        }
        const seen = new Set<number>();
        for (const f of features) {
            seen.add(f.id);
            const color = featureColor(f, layers);
            const icon = featureIcon(f, layers);
            const selected = f.id === selectedId;
            const key = JSON.stringify([
                f.geometry,
                color,
                icon,
                f.name,
                selected,
                scale,
            ]);
            const current = entries.current.get(f.id);
            if (current && (current.key === key || f.id === shapeEditId)) {
                continue;
            }
            if (current) {
                group.removeLayer(current.layer);
            }
            const layer = drawFeature(L, f, color, icon, selected, scale);
            layer.on("click", (e: Leaflet.LeafletMouseEvent) => {
                // 描いている間は止めずに地図へ渡す（面の上にもピンを置けるように。ピンの上は css で素通しにする）
                if (drawing.current !== null) {
                    return;
                }
                L.DomEvent.stopPropagation(e);
                if (moving.current) {
                    return;
                }
                handlers.current.onSelect(f.id);
            });
            group.addLayer(layer);
            entries.current.set(f.id, { key, layer });
        }
        for (const [id, entry] of entries.current) {
            if (!seen.has(id) && id !== shapeEditId) {
                group.removeLayer(entry.layer);
                entries.current.delete(id);
            }
        }
    }, [lib, features, layers, selectedId, shapeEditId, scale]);

    // 形を変える（ピンは引っぱる、線・面は頂点を動かす・足す、全体を引っぱる）
    useEffect(() => {
        if (!lib || shapeEditId === null) {
            return;
        }
        const entry = entries.current.get(shapeEditId);
        if (!entry) {
            return;
        }
        const layer = entry.layer;
        if (layer instanceof lib.Marker) {
            layer.dragging?.enable();
        } else {
            (layer as Leaflet.Polyline).pm.enable({
                allowSelfIntersection: true,
                draggable: true,
                snappable: true,
            });
        }
        return () => {
            if (layer instanceof lib.Marker) {
                layer.dragging?.disable();
            } else {
                (layer as Leaflet.Polyline).pm.disable();
            }
            // 次に描くときに、保存した形（か元の形）で描き直させる
            entry.key = "";
        };
    }, [lib, shapeEditId]);

    // グループのピン（グループの画像の丸）。押すとグループの詳細
    useEffect(() => {
        const L = lib;
        const group = groupRef.current;
        if (!L || !group) {
            return;
        }
        const seen = new Set<string>();
        for (const g of entityPins) {
            if (!g.position) {
                continue;
            }
            const id = pinKey(g);
            seen.add(id);
            const selected = id === selectedPinKey;
            const key = JSON.stringify([
                g.position,
                g.name,
                g.imageUrl,
                g.emoji,
                selected,
                scale,
            ]);
            const current = pinEntries.current.get(id);
            if (current && (current.key === key || id === pinMoveKey)) {
                continue;
            }
            if (current) {
                group.removeLayer(current.layer);
            }
            const emojiOnly = !g.imageUrl && g.kind === "group" && !!g.emoji;
            const pinSize = emojiOnly ? EMOJI_PIN : 44;
            const marker = L.marker([g.position.lat, g.position.lng], {
                // priv8: 絵文字だけのグループは、絵文字の大きさにして名前を絵文字のすぐ下に
                icon: L.divIcon({
                    className: "priv8-map-pin",
                    html: pinHtml(g, selected, scale),
                    iconSize: [pinSize * scale, pinSize * scale],
                    iconAnchor: [(pinSize / 2) * scale, (pinSize / 2) * scale],
                    tooltipAnchor: [0, (pinSize / 2 - (emojiOnly ? 2 : 0)) * scale],
                }),
                riseOnHover: true,
                zIndexOffset: selected ? 1000 : 500,
            });
            marker.bindTooltip(escapeHtml(g.name), {
                permanent: true,
                direction: "bottom",
                className: "priv8-map-label",
            });
            marker.on("click", (e: Leaflet.LeafletMouseEvent) => {
                L.DomEvent.stopPropagation(e);
                if (drawing.current !== null || moving.current) {
                    return;
                }
                handlers.current.onSelectPin(id);
            });
            group.addLayer(marker);
            pinEntries.current.set(id, { key, layer: marker });
        }
        for (const [id, entry] of pinEntries.current) {
            if (!seen.has(id) && id !== pinMoveKey) {
                group.removeLayer(entry.layer);
                pinEntries.current.delete(id);
            }
        }
    }, [lib, entityPins, selectedPinKey, pinMoveKey, scale]);

    // みんなの写真: 場所のピンの右上に、日記の写真の小さな丸（いくつあるかの数つき）
    useEffect(() => {
        const L = lib;
        const map = mapRef.current;
        if (!L || !map) {
            return;
        }
        const s = Math.min(1.4, Math.max(0.6, scale));
        const size = Math.round(34 * s);
        const layer = L.layerGroup(
            photos.map((ph) => {
                const marker = L.marker([ph.lat, ph.lng], {
                    icon: L.divIcon({
                        className: "priv8-map-photo",
                        html: `<span class="priv8-map-photo__body" style="--size:${size}px"><img src="${escapeHtml(ph.url)}" alt="" />${ph.count > 1 ? `<span class="priv8-map-photo__count">${ph.count}</span>` : ""}</span>`,
                        iconSize: [size, size],
                        // ピンの右上（ピンに重ならないように）
                        iconAnchor: [
                            -Math.round(8 * s),
                            Math.round(size + 14 * s),
                        ],
                    }),
                    zIndexOffset: 1500,
                    keyboard: false,
                });
                marker.on("click", (e: Leaflet.LeafletMouseEvent) => {
                    L.DomEvent.stopPropagation(e);
                    if (drawing.current !== null || moving.current) {
                        return;
                    }
                    handlers.current.onSelectPhoto(ph.target);
                });
                return marker;
            }),
        ).addTo(map);
        return () => {
            layer.remove();
        };
    }, [lib, photos, scale]);

    // 地図の上の付箋: 貼った場所を三角で指す小さな黄色い紙（書き出しと返信の数）
    useEffect(() => {
        const L = lib;
        const map = mapRef.current;
        if (!L || !map) {
            return;
        }
        const layer = L.layerGroup(
            notes.map((n) => {
                const cls = [
                    "priv8-map-note__body",
                    n.id === selectedNoteId ? "is-selected" : "",
                    n.resolved ? "is-resolved" : "",
                    n.draft ? "is-draft" : "",
                ]
                    .filter(Boolean)
                    .join(" ");
                const text =
                    [...n.text.replace(/\s+/g, " ").trim()]
                        .slice(0, 24)
                        .join("") || "付箋";
                const marker = L.marker([n.lat, n.lng], {
                    icon: L.divIcon({
                        className: "priv8-map-note",
                        html: `<span class="${cls}"><span class="priv8-map-note__text">${escapeHtml(text)}</span>${n.replies > 0 ? `<span class="priv8-map-note__count">💬${n.replies}</span>` : ""}</span>`,
                        iconSize: [0, 0],
                        // 三角の先が貼った場所に来るように
                        iconAnchor: [0, 6],
                    }),
                    zIndexOffset: n.id === selectedNoteId ? 2500 : 2000,
                    keyboard: false,
                });
                // 移動モードでドラッグできるようにするのは、下の移動モードの effect
                if (!n.draft) {
                    noteMarkers.current.set(n.id, marker);
                }
                marker.on("click", (e: Leaflet.LeafletMouseEvent) => {
                    L.DomEvent.stopPropagation(e);
                    if (drawing.current !== null || moving.current || n.draft) {
                        return;
                    }
                    handlers.current.onSelectNote(n.id);
                });
                return marker;
            }),
        ).addTo(map);
        const drawnNotes = noteMarkers.current;
        return () => {
            layer.remove();
            drawnNotes.clear();
        };
    }, [lib, notes, selectedNoteId]);

    // グループのピンを引っぱって動かす
    useEffect(() => {
        if (!lib || pinMoveKey === null) {
            return;
        }
        const entry = pinEntries.current.get(pinMoveKey);
        const marker = entry?.layer;
        if (!entry || !(marker instanceof lib.Marker)) {
            return;
        }
        marker.dragging?.enable();
        return () => {
            marker.dragging?.disable();
            entry.key = "";
        };
    }, [lib, pinMoveKey]);

    // 移動モード: 地図の操作（ドラッグ・ズーム）を止める
    useEffect(() => {
        const map = mapRef.current;
        if (!lib || !map) {
            return;
        }
        const handlersOfMap = [
            map.dragging,
            map.touchZoom,
            map.doubleClickZoom,
            map.scrollWheelZoom,
            map.boxZoom,
            map.keyboard,
        ];
        if (!moveMode) {
            return;
        }
        for (const h of handlersOfMap) {
            h?.disable();
        }
        return () => {
            for (const h of handlersOfMap) {
                h?.enable();
            }
        };
    }, [lib, moveMode]);

    // 移動モード: 動かせるピンをドラッグできるようにする。描き直しでピンが作り直されたら、付け直す
    // （オブジェクト・グループ・付箋のピンを描く effect より後に置く）。選んでいるピンをつかむと、選んでいるもの全部が
    // 同じだけ動く。ピンを押すと選ぶ・外す（指でも選べるように）
    useEffect(() => {
        if (!lib || !moveMode) {
            return;
        }
        const armed = new Map<string, Leaflet.Marker>();
        const arm = (target: string, layer: Leaflet.Layer | undefined) => {
            const marker = layer as Leaflet.Marker | undefined;
            if (!marker?.dragging || typeof marker.getLatLng !== "function") {
                return;
            }
            marker.dragging.enable();
            armed.set(target, marker);
        };
        for (const f of features) {
            if (f.geometry.type === "Point" && f.canEdit) {
                arm(`feature:${f.id}`, entries.current.get(f.id)?.layer);
            }
        }
        for (const p of entityPins) {
            if (p.position && p.canMove) {
                arm(pinKey(p), pinEntries.current.get(pinKey(p))?.layer);
            }
        }
        for (const n of notes) {
            if (n.canMove && !n.draft) {
                arm(`note:${n.id}`, noteMarkers.current.get(n.id));
            }
        }
        for (const t of [...picked.current]) {
            if (!armed.has(t)) {
                picked.current.delete(t);
            }
        }
        movable.current = armed;
        // つかんでいる間: 一緒に動くものの、つかんだときの位置
        let starts: Map<string, Leaflet.LatLng> | null = null;
        const offs: (() => void)[] = [];
        for (const [target, marker] of armed) {
            const onStart = () => {
                if (!picked.current.has(target)) {
                    picked.current.clear();
                    paintPicked();
                    starts = new Map([[target, marker.getLatLng()]]);
                    return;
                }
                starts = new Map(
                    [...picked.current].flatMap((t) => {
                        const m = armed.get(t);
                        return m ? [[t, m.getLatLng()] as const] : [];
                    }),
                );
            };
            const onDrag = () => {
                const from = starts?.get(target);
                if (!starts || !from) {
                    return;
                }
                const ll = marker.getLatLng();
                for (const [t, s] of starts) {
                    if (t !== target) {
                        armed
                            .get(t)
                            ?.setLatLng([
                                s.lat + ll.lat - from.lat,
                                s.lng + ll.lng - from.lng,
                            ]);
                    }
                }
            };
            const onEnd = () => {
                if (!starts) {
                    return;
                }
                const moves = [...starts.keys()].flatMap((t) => {
                    const ll = armed.get(t)?.getLatLng();
                    return ll ? [{ target: t, lat: ll.lat, lng: ll.lng }] : [];
                });
                starts = null;
                handlers.current.onMoved(moves);
            };
            const onClick = () => {
                if (picked.current.has(target)) {
                    picked.current.delete(target);
                } else {
                    picked.current.add(target);
                }
                paintPicked();
            };
            marker.on("dragstart", onStart);
            marker.on("drag", onDrag);
            marker.on("dragend", onEnd);
            marker.on("click", onClick);
            offs.push(() => {
                marker.dragging?.disable();
                marker.off("dragstart", onStart);
                marker.off("drag", onDrag);
                marker.off("dragend", onEnd);
                marker.off("click", onClick);
                marker.getElement()?.classList.remove("is-picked");
            });
        }
        paintPicked();
        return () => {
            for (const off of offs) {
                off();
            }
        };
    }, [
        lib,
        moveMode,
        features,
        layers,
        selectedId,
        entityPins,
        selectedPinKey,
        notes,
        selectedNoteId,
        scale,
    ]);

    // 移動モードを終えたら、選んでいたものを忘れる
    useEffect(() => {
        if (!moveMode) {
            picked.current.clear();
            movable.current = new Map();
        }
    }, [moveMode]);

    // 移動モード: 地図の何もない所を押して引くと、四角で囲んだ動かせるピンを選ぶ（Shift で足す）。
    // 押しただけなら選択を外す
    useEffect(() => {
        const map = mapRef.current;
        const el = holder.current;
        if (!lib || !map || !el || !moveMode) {
            return;
        }
        let start: { x: number; y: number; id: number; add: boolean } | null =
            null;
        let box: HTMLDivElement | null = null;
        const local = (e: PointerEvent) => {
            const r = el.getBoundingClientRect();
            return { x: e.clientX - r.left, y: e.clientY - r.top };
        };
        const rectOf = (p: { x: number; y: number }) => {
            const s = start ?? p;
            return {
                left: Math.min(s.x, p.x),
                top: Math.min(s.y, p.y),
                right: Math.max(s.x, p.x),
                bottom: Math.max(s.y, p.y),
            };
        };
        const down = (e: PointerEvent) => {
            if (
                e.button !== 0 ||
                !(e.target instanceof Element) ||
                e.target.closest(
                    ".leaflet-marker-icon, .leaflet-control, .leaflet-popup",
                )
            ) {
                return;
            }
            start = { ...local(e), id: e.pointerId, add: e.shiftKey };
            el.setPointerCapture?.(e.pointerId);
        };
        const move = (e: PointerEvent) => {
            if (!start || e.pointerId !== start.id) {
                return;
            }
            const p = local(e);
            if (!box) {
                if (Math.hypot(p.x - start.x, p.y - start.y) < 6) {
                    return;
                }
                box = document.createElement("div");
                box.className = "priv8-map-box";
                el.appendChild(box);
            }
            const r = rectOf(p);
            box.style.left = `${r.left}px`;
            box.style.top = `${r.top}px`;
            box.style.width = `${r.right - r.left}px`;
            box.style.height = `${r.bottom - r.top}px`;
        };
        const up = (e: PointerEvent) => {
            if (!start || e.pointerId !== start.id) {
                return;
            }
            const r = rectOf(local(e));
            const add = start.add;
            const boxed = box !== null;
            start = null;
            box?.remove();
            box = null;
            if (!add) {
                picked.current.clear();
            }
            if (boxed) {
                for (const [target, marker] of movable.current) {
                    const pt = map.latLngToContainerPoint(marker.getLatLng());
                    if (
                        pt.x >= r.left &&
                        pt.x <= r.right &&
                        pt.y >= r.top &&
                        pt.y <= r.bottom
                    ) {
                        picked.current.add(target);
                    }
                }
            }
            paintPicked();
        };
        const cancel = () => {
            start = null;
            box?.remove();
            box = null;
        };
        el.addEventListener("pointerdown", down);
        el.addEventListener("pointermove", move);
        el.addEventListener("pointerup", up);
        el.addEventListener("pointercancel", cancel);
        return () => {
            el.removeEventListener("pointerdown", down);
            el.removeEventListener("pointermove", move);
            el.removeEventListener("pointerup", up);
            el.removeEventListener("pointercancel", cancel);
            cancel();
        };
    }, [lib, moveMode]);

    // 描く
    useEffect(() => {
        const map = mapRef.current;
        if (!lib || !map) {
            return;
        }
        drawing.current = drawKind;
        if (drawKind === null) {
            map.pm.disableDraw();
            return;
        }
        map.pm.enableDraw(GEOMAN_SHAPE[drawKind], {
            snappable: true,
            continueDrawing: false,
            allowSelfIntersection: true,
            markerStyle: { icon: pinIcon(lib, "#0f766e", "", true, 1) },
            pathOptions: { color: "#0f766e", weight: 4 },
            templineStyle: { color: "#0f766e" },
            hintlineStyle: { color: "#0f766e", dashArray: "5,5" },
        });
        return () => {
            map.pm.disableDraw();
        };
    }, [lib, drawKind]);

    useImperativeHandle(
        ref,
        () => ({
            finishDraw() {
                const draw = mapRef.current?.pm.Draw as unknown as
                    Record<string, { _finishShape?: () => void }> | undefined;
                if (drawing.current && drawing.current !== "point") {
                    draw?.[GEOMAN_SHAPE[drawing.current]]?._finishShape?.();
                }
            },
            undoVertex() {
                const draw = mapRef.current?.pm.Draw as unknown as
                    | Record<string, { _removeLastVertex?: () => void }>
                    | undefined;
                if (drawing.current && drawing.current !== "point") {
                    draw?.[
                        GEOMAN_SHAPE[drawing.current]
                    ]?._removeLastVertex?.();
                }
            },
            editedPinPosition() {
                const marker =
                    pinMoveKey !== null
                        ? pinEntries.current.get(pinMoveKey)?.layer
                        : undefined;
                if (!marker || !("getLatLng" in marker)) {
                    return null;
                }
                const ll = (marker as Leaflet.Marker).getLatLng();
                const [lng, lat] = toPosition(ll.lat, ll.lng);
                return { lat, lng };
            },
            focusPoint(lat, lng) {
                mapRef.current?.setView(
                    [lat, lng],
                    image
                        ? mapRef.current.getZoom()
                        : Math.max(mapRef.current.getZoom(), LABEL_ZOOM),
                );
            },
            editedGeometry() {
                const feature = features.find((f) => f.id === shapeEditId);
                const entry =
                    shapeEditId !== null
                        ? entries.current.get(shapeEditId)
                        : undefined;
                if (!feature || !entry) {
                    return null;
                }
                const raw = (
                    entry.layer as Leaflet.Marker | Leaflet.Polyline
                ).toGeoJSON().geometry as {
                    type: string;
                    coordinates: unknown;
                };
                return normalizeGeometry(feature.kind, raw);
            },
            showLocation(at) {
                const map = mapRef.current;
                here.current?.remove();
                here.current = null;
                if (!map || !lib || at === null) {
                    return;
                }
                here.current = lib
                    .layerGroup([
                        lib.circle([at.lat, at.lng], { radius: at.accuracy, color: "#2563eb", weight: 1, fillColor: "#3b82f6", fillOpacity: 0.12, interactive: false }),
                        lib.circleMarker([at.lat, at.lng], { radius: 8, color: "#ffffff", weight: 3, fillColor: "#2563eb", fillOpacity: 1, interactive: false }),
                    ])
                    .addTo(map);
            },
            focus(feature) {
                const map = mapRef.current;
                if (!map) {
                    return;
                }
                const [sw, ne] = geometryBounds(feature.geometry);
                if (feature.kind === "point") {
                    map.setView(
                        sw,
                        image
                            ? map.getZoom()
                            : Math.max(map.getZoom(), LABEL_ZOOM),
                    );
                } else {
                    map.fitBounds([sw, ne], {
                        padding: [40, 40],
                        maxZoom: image
                            ? map.getZoom()
                            : Math.max(map.getZoom(), LABEL_ZOOM),
                    });
                }
            },
            view() {
                const map = mapRef.current;
                if (!map) {
                    return null;
                }
                const c = map.getCenter();
                const [lng, lat] = toPosition(c.lat, c.lng);
                return { lat, lng, zoom: map.getZoom() };
            },
            arrangeSpots(n) {
                const map = mapRef.current;
                if (!map || !lib) {
                    return null;
                }
                const occupied: { x: number; y: number }[] = [];
                const markers = [
                    ...[...entries.current.values()].map((e) => e.layer),
                    ...[...pinEntries.current.values()].map((e) => e.layer),
                    ...noteMarkers.current.values(),
                ];
                for (const m of markers) {
                    if (m instanceof lib.Marker) {
                        occupied.push(map.latLngToContainerPoint(m.getLatLng()));
                    }
                }
                const size = map.getSize();
                const res = freeSpots(
                    n,
                    { width: size.x, height: size.y },
                    occupied,
                    { w: 96 * scale, h: 72 * scale },
                );
                return {
                    spots: res.spots.map((p) => {
                        const ll = map.containerPointToLatLng([p.x, p.y]);
                        return { lat: ll.lat, lng: ll.lng };
                    }),
                    overflow: res.overflow,
                };
            },
            latLngAt(x, y) {
                const map = mapRef.current;
                const el = holder.current;
                const hit = document.elementFromPoint(x, y);
                if (!map || !el || !hit || !el.contains(hit)) {
                    return null;
                }
                const r = el.getBoundingClientRect();
                const ll = map.containerPointToLatLng([x - r.left, y - r.top]);
                return { lat: ll.lat, lng: ll.lng };
            },
        }),
        [features, shapeEditId, pinMoveKey, image, lib, scale],
    );

    // Leaflet は地図の要素に自分の class（leaflet-container など）を足すので、React が className を
    // 書き換える状態の class は外側の要素に置く（書き換えると Leaflet の class が消え、タイルが見えなくなる）
    return (
        <div
            className={`priv8-map h-full w-full${drawKind ? " priv8-map--drawing" : ""}${moveMode ? " priv8-map--moving" : ""}${labels ? " priv8-map--labels" : ""}`}
        >
            <div ref={holder} className="h-full w-full" />
        </div>
    );
}

function drawFeature(
    L: L,
    f: MapFeature,
    color: string,
    icon: string,
    selected: boolean,
    scale: number,
): Leaflet.Layer {
    const g = f.geometry;
    let layer: Leaflet.Marker | Leaflet.Path;
    if (g.type === "Point") {
        layer = L.marker(toLatLng(g.coordinates), {
            icon: pinIcon(L, color, icon, selected, scale),
            riseOnHover: true,
            zIndexOffset: selected ? 1000 : 0,
        });
    } else if (g.type === "LineString") {
        layer = L.polyline(g.coordinates.map(toLatLng), {
            color,
            weight: selected ? 7 : 4,
            opacity: 0.9,
        });
    } else {
        layer = L.polygon((g.coordinates[0] ?? []).slice(0, -1).map(toLatLng), {
            color,
            weight: selected ? 4 : 2,
            fillOpacity: selected ? 0.35 : 0.2,
        });
    }
    if (f.name) {
        layer.bindTooltip(escapeHtml(f.name), {
            permanent: true,
            direction:
                g.type === "Point" ? (icon ? "bottom" : "top") : "center",
            className: "priv8-map-label",
        });
    }
    return layer;
}
