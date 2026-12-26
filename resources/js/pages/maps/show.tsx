import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    Check,
    History,
    Layers,
    Hand,
    LocateFixed,
    MapPin,
    MapPinned,
    MessagesSquare,
    Pentagon,
    Settings,
    Spline,
    StickyNote,
    Undo2,
    X,
} from "lucide-react";
import {
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
    type ReactNode,
} from "react";
import { ConfirmDialogHost, useConfirm } from "@/components/confirm-dialog";
import { MapsMain } from "@/components/priv8-maps-shell";
import { useKitTalk } from "@/components/priv8-kit-talk";
import { Priv8SnsHome } from "@/components/priv8-sns-home";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/select";
import { cn } from "@/lib/utils";
import { hasKey, liveToast, mergeLive } from "./live";
import {
    arrangePins,
    fetchLive,
    createFeature,
    placePin,
    updateFeature,
    updateNote,
} from "./api";
import { FeaturePanel } from "./feature-panel";
import { geometryCenter, visibleFeatures } from "./geometry";
import { GroupPanel } from "./group-panel";
import { GroupTray } from "./group-tray";
import { HistoryPanel } from "./history-panel";
import { LayersPanel } from "./layers-panel";
import {
    MapCanvas,
    type MapCanvasHandle,
    type MovedItem,
    type NoteMarker,
    type PhotoMarker,
} from "./map-canvas";
import { NoteListPanel } from "./note-list-panel";
import { NotePanel } from "./note-panel";
import { SettingsPanel } from "./settings-panel";
import { TalkPanel } from "./talk-panel";
import type {
    FeatureKind,
    Geometry,
    EntityPin,
    MapFeature,
    MapInfo,
    MapLayer,
    MapShowProps,
} from "./types";
import {
    GROUP_LAYER,
    MEMBER_LAYER,
    NOTE_LAYER,
    PHOTO_LAYER,
    pinKey,
    pinLayer,
} from "./types";
import type { MapNote, PinKind, PinStyle } from "./types";

/** 移動モードで動かすものの位置（未配置のグループ・メンバーは null） */
type Pos = { lat: number; lng: number } | null;

type Panel =
    | { type: "feature"; startEditing: boolean }
    | { type: "layers" }
    | { type: "group" }
    | {
          type: "history";
          featureId: number | null;
          pin?: { kind: PinKind; id: number } | null;
      }
    | { type: "settings" }
    | { type: "note"; fromList?: boolean }
    | { type: "noteList" }
    | { type: "talk" }
    | null;

const OSM_CREDIT =
    '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';

const DRAW_HINT: Record<FeatureKind, string> = {
    point: "地図を押して、ピンを置く場所を決めてください",
    line: "点を順に押します。終わったら「完了」",
    polygon: "角を順に押します。終わったら「完了」",
};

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

/**
 * 背景の地図のクレジット。既定のタイルは設定の表記（HTML）、マップごとのタイルは文字のまま出す。
 * OSM のタイルなら、表記に無くても「© OpenStreetMap contributors」を必ず足す。
 */
function attributionOf(map: MapInfo, fallback: string): string {
    if (map.tileUrl.trim() === "") {
        return fallback;
    }
    const custom = escapeHtml(map.tileAttribution.trim());
    const osm =
        /openstreetmap\.(org|fr|de)/i.test(map.tileUrl) &&
        !/openstreetmap/i.test(custom);
    return [custom, osm ? OSM_CREDIT : ""].filter(Boolean).join(" | ");
}

/** priv8: マップ（/map/{id}）。地図を画面いっぱいに出し、右（スマホでは下）にパネルを出す。 */
export default function MapShow() {
    const props = usePage<MapShowProps>().props;
    const talkOn = useKitTalk();
    const [map, setMap] = useState<MapInfo>(props.map);
    const [layers, setLayers] = useState<MapLayer[]>(props.layers);
    const [features, setFeatures] = useState<MapFeature[]>(props.features);
    const [hidden, setHidden] = useState<Set<number>>(
        () => new Set(props.layers.filter((l) => !l.visible).map((l) => l.id)),
    );
    const [selectedId, setSelectedId] = useState<number | null>(null);
    // 画像のマップとして作った直後は、設定を開いて画像を求める
    const [panel, setPanel] = useState<Panel>(
        props.setup && props.canManage ? { type: "settings" } : null,
    );
    const [drawKind, setDrawKind] = useState<FeatureKind | null>(null);
    const [drawLayerId, setDrawLayerId] = useState<number | null>(
        props.layers[0]?.id ?? null,
    );
    const [shapeEditId, setShapeEditId] = useState<number | null>(null);
    // グループとメンバーのピン（キーは pinKey）
    const [pins, setPins] = useState<EntityPin[]>(() => [
        ...props.groupPins,
        ...props.memberPins,
    ]);
    const [selectedPinKey, setSelectedPinKey] = useState<string | null>(null);
    // 「地図に置く」で、ピンを置くモードのときに置くグループ・メンバー
    const [placingPinKey, setPlacingPinKey] = useState<string | null>(null);
    const [pinMoveKey, setPinMoveKey] = useState<string | null>(null);
    // 地図の上の付箋（map-sticky-notes）
    const [notes, setNotes] = useState<MapNote[]>(props.notes);
    const [selectedNoteId, setSelectedNoteId] = useState<number | null>(null);
    const [noteDraft, setNoteDraft] = useState<{
        lat: number;
        lng: number;
    } | null>(null);
    const [placingNote, setPlacingNote] = useState(false);
    const [showResolvedNotes, setShowResolvedNotes] = useState(false);
    const [busy, setBusy] = useState(false);
    const [toast, setToast] = useState<string | null>(null);
    const canvas = useRef<MapCanvasHandle>(null);
    // 地図ができたか（直リンクの ?f=・?pin= で飛ぶのは、そのあと一度だけ）
    const [ready, setReady] = useState(false);
    const deepLinked = useRef(false);

    const layerMap = useMemo(
        () => new Map(layers.map((l) => [l.id, l])),
        [layers],
    );
    const shown = useMemo(
        () => visibleFeatures(features, hidden),
        [features, hidden],
    );
    const selected = features.find((f) => f.id === selectedId) ?? null;
    const selectedPin = pins.find((p) => pinKey(p) === selectedPinKey) ?? null;
    const placingPin = pins.find((p) => pinKey(p) === placingPinKey) ?? null;
    const placedPins = useMemo(
        () =>
            pins.filter(
                (p) => p.position !== null && !hidden.has(pinLayer(p.kind)),
            ),
        [pins, hidden],
    );
    // みんなの写真: 日記の写真のある場所を、いま出ているオブジェクト・ピンの位置に
    const photos = useMemo<PhotoMarker[]>(() => {
        if (hidden.has(PHOTO_LAYER)) {
            return [];
        }
        const out: PhotoMarker[] = [];
        for (const place of props.diaryPlaces) {
            if (!place.photoUrl) {
                continue;
            }
            const [kind, rawId] = place.target.split(":");
            const id = Number(rawId);
            let at: [number, number] | null;
            if (kind === "feature") {
                const f = shown.find((x) => x.id === id);
                at = f ? geometryCenter(f.geometry) : null;
            } else {
                const pin = placedPins.find(
                    (x) => x.kind === kind && x.id === id,
                );
                at = pin?.position
                    ? [pin.position.lat, pin.position.lng]
                    : null;
            }
            if (at) {
                out.push({
                    target: place.target,
                    lat: at[0],
                    lng: at[1],
                    url: place.photoUrl,
                    count: place.count,
                });
            }
        }
        return out;
    }, [props.diaryPlaces, hidden, shown, placedPins]);
    // 付箋: 解決したものは既定で隠す（選んでいるものは出す）。貼る前の付箋はいつも出す
    const noteMarkers = useMemo<NoteMarker[]>(() => {
        const out: NoteMarker[] = hidden.has(NOTE_LAYER)
            ? []
            : notes
                  .filter(
                      (n) =>
                          n.resolvedAt === null ||
                          showResolvedNotes ||
                          n.id === selectedNoteId,
                  )
                  .map((n) => ({
                      id: n.id,
                      lat: n.lat,
                      lng: n.lng,
                      text: n.body,
                      replies: n.replies.length,
                      resolved: n.resolvedAt !== null,
                      draft: false,
                      canMove: n.canManage,
                  }));
        if (noteDraft) {
            out.push({
                id: 0,
                lat: noteDraft.lat,
                lng: noteDraft.lng,
                text: "ここに貼る",
                replies: 0,
                resolved: false,
                draft: true,
                canMove: false,
            });
        }
        return out;
    }, [notes, hidden, showResolvedNotes, selectedNoteId, noteDraft]);
    const unplacedGroups = useMemo(
        () => pins.filter((p) => p.kind === "group" && p.position === null),
        [pins],
    );
    const unplacedMembers = useMemo(
        () => pins.filter((p) => p.kind === "member" && p.position === null),
        [pins],
    );
    const placedCount = (kind: PinKind) =>
        pins.filter((p) => p.kind === kind && p.position !== null).length;
    // 移動モード（地図は動かさず、ピンをどんどんドラッグで動かす）
    const [moveMode, setMoveMode] = useState(false);
    // 移動モードの取り消し（map-arrange-polish）: 操作ごとに、動かす前の位置（未配置は null）を積む。
    // 移動モードを始めるときに捨てる
    const [undoStack, setUndoStack] = useState<
        { target: string; before: Pos }[][]
    >([]);
    // 移動モードで枠で囲んで選んでいる数
    const [pickedCount, setPickedCount] = useState(0);
    // 設定でピンの大きさを変えている途中の見え方
    const [pinPreview, setPinPreview] = useState<PinStyle | null>(null);
    const pinStyle: PinStyle = pinPreview ?? {
        mode: map.pinMode,
        size: map.pinSize,
        zoom: map.pinZoom,
    };
    const canMoveAny =
        features.some((f) => f.geometry.type === "Point" && f.canEdit) ||
        pins.some((p) => p.position !== null && p.canMove) ||
        notes.some((n) => n.canManage);
    const editing = shapeEditId !== null || pinMoveKey !== null || moveMode;

    // ほかの人の変更を、見えている間15秒ごとに取り込む（polish-map-live）。描いている・動かしている・
    // 保存している間は取り込まない（終わってから次の回に取り込む）。
    const live = useRef(props.live);
    const state = { editing, drawing: drawKind !== null, busy, selectedId, selectedPinKey, selectedNoteId, features, pins, notes };
    const now = useRef(state);
    now.current = state;
    useEffect(() => {
        let alive = true;
        const quiet = () => !now.current.editing && !now.current.drawing && !now.current.busy;
        const tick = async () => {
            if (document.hidden || !quiet()) {
                return;
            }
            const asked = now.current;
            try {
                const res = await fetchLive(map.id, live.current.stamp, live.current.lastChangeId);
                const st = now.current;
                // 尋ねている間に手元で変えたら、届いたものはその前の姿かもしれないので使わない（次の回に取り込む）
                const changedHere = st.features !== asked.features || st.pins !== asked.pins || st.notes !== asked.notes;
                if (!alive || !res.changed || !quiet() || changedHere) {
                    return;
                }
                const idKey = (x: { id: number }) => String(x.id);
                const keep = (key: number | string | null) => new Set(key === null ? [] : [String(key)]);
                const pinsNow = [...res.groupPins, ...res.memberPins];
                // 選んでいるものが消されていたら手元に残すので、閉じたあとの回で片付くように、もう一度尋ねさせる
                const gone =
                    (st.selectedId !== null && !hasKey(res.features, idKey, String(st.selectedId))) ||
                    (st.selectedPinKey !== null && !hasKey(pinsNow, pinKey, st.selectedPinKey)) ||
                    (st.selectedNoteId !== null && !hasKey(res.notes, idKey, String(st.selectedNoteId)));
                live.current = { stamp: gone ? "" : res.stamp, lastChangeId: res.lastChangeId };
                setFeatures((local) => mergeLive(res.features, local, idKey, keep(st.selectedId)));
                setPins((local) => mergeLive(pinsNow, local, pinKey, keep(st.selectedPinKey)));
                setNotes((local) => mergeLive(res.notes, local, idKey, keep(st.selectedNoteId)));
                const text = liveToast(res.recent);
                if (text) {
                    setToast(text);
                }
            } catch {
                // 次の回にまた尋ねる
            }
        };
        const timer = window.setInterval(() => void tick(), 15_000);
        const onVisible = () => void tick();
        document.addEventListener("visibilitychange", onVisible);
        return () => {
            alive = false;
            window.clearInterval(timer);
            document.removeEventListener("visibilitychange", onVisible);
        };
    }, [map.id]);
    const categories = useMemo(
        () =>
            [
                ...new Set(features.map((f) => f.category).filter(Boolean)),
            ].sort(),
        [features],
    );

    const fail = useCallback((message: string) => setToast(message), []);
    const confirm = useConfirm();
    useEffect(() => {
        if (toast === null) {
            return;
        }
        const t = window.setTimeout(() => setToast(null), 5000);
        return () => window.clearTimeout(t);
    }, [toast]);

    // Esc で描くのをやめる
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "Escape") {
                setDrawKind(null);
                setPlacingPinKey(null);
                setPlacingNote(false);
                setShapeEditId(null);
                setPinMoveKey(null);
                setMoveMode(false);
            }
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, []);

    const select = useCallback(
        (id: number | null) => {
            if (shapeEditId !== null || pinMoveKey !== null) {
                return;
            }
            setSelectedId(id);
            setSelectedPinKey(null);
            setSelectedNoteId(null);
            setNoteDraft(null);
            setPanel(
                id === null
                    ? (p) =>
                          p?.type === "feature" || p?.type === "group"
                              ? null
                              : p
                    : { type: "feature", startEditing: false },
            );
        },
        [shapeEditId, pinMoveKey],
    );

    const selectPin = useCallback(
        (key: string) => {
            if (shapeEditId !== null || pinMoveKey !== null) {
                return;
            }
            setSelectedId(null);
            setSelectedPinKey(key);
            setSelectedNoteId(null);
            setNoteDraft(null);
            setPanel({ type: "group" });
        },
        [shapeEditId, pinMoveKey],
    );

    // パネルの書きかけ（付箋・返信・情報の編集）。あるうちは、地図や道具を押してもパネルを閉じずに知らせる
    const dirty = useRef(false);
    const setDirty = useCallback((d: boolean) => {
        dirty.current = d;
    }, []);
    const unlessDirty = (go: () => void) => {
        if (dirty.current) {
            setToast(
                "書きかけがあります。保存するか閉じてから、もう一度押してください",
            );
            return;
        }
        go();
    };

    const clearNote = () => {
        setSelectedNoteId(null);
        setNoteDraft(null);
    };

    const showPinLayer = (kind: PinKind) =>
        setHidden((h) => {
            const next = new Set(h);
            next.delete(pinLayer(kind));
            return next;
        });

    const stopDraw = () => {
        setDrawKind(null);
        setPlacingPinKey(null);
        setPlacingNote(false);
    };

    const selectNote = (id: number) => {
        if (shapeEditId !== null || pinMoveKey !== null) {
            return;
        }
        setSelectedId(null);
        setSelectedPinKey(null);
        setNoteDraft(null);
        setSelectedNoteId(id);
        setPanel({ type: "note" });
    };

    // 付箋の一覧（map-note-list）へ。付箋から戻るときは選択を外す
    const openNoteList = () => {
        closeNote();
        setPanel({ type: "noteList" });
    };

    // 一覧から選んだ付箋を開き、そこへ飛ぶ（付箋の層を隠していても出す）
    const pickNote = (n: MapNote) => {
        setHidden((h) => {
            const next = new Set(h);
            next.delete(NOTE_LAYER);
            return next;
        });
        selectNote(n.id);
        setPanel({ type: "note", fromList: true });
        canvas.current?.focusPoint(n.lat, n.lng);
    };

    // 付箋を貼る: 地図を押した所に、書きかけの付箋を出してパネルで書く
    const startPlaceNote = () => {
        setPanel(null);
        setSelectedId(null);
        setSelectedPinKey(null);
        clearNote();
        setPlacingPinKey(null);
        setPlacingNote(true);
        setDrawKind("point");
    };

    const closeNote = () => {
        setPanel(null);
        clearNote();
    };

    const startPlacePin = (key: string) => {
        setPanel(null);
        clearNote();
        setSelectedId(null);
        setPlacingPinKey(key);
        setDrawKind("point");
    };

    const savePin = async (key: string, position: EntityPin["position"]) => {
        const target = pins.find((p) => pinKey(p) === key);
        if (!target) {
            return false;
        }
        setBusy(true);
        try {
            const res = await placePin(
                map.id,
                target.kind,
                target.id,
                position,
            );
            setPins((list) =>
                list.map((p) =>
                    pinKey(p) === key ? { ...p, position: res.position } : p,
                ),
            );
            showPinLayer(target.kind);
            return true;
        } catch (e) {
            fail((e as Error).message);
            return false;
        } finally {
            setBusy(false);
        }
    };

    const replace = (f: MapFeature) =>
        setFeatures((list) => list.map((x) => (x.id === f.id ? f : x)));

    const startDraw = (kind: FeatureKind) => {
        setSelectedId(null);
        setSelectedPinKey(null);
        clearNote();
        setPanel(null);
        setShapeEditId(null);
        setPlacingPinKey(null);
        setDrawKind((k) => (k === kind ? null : kind));
    };

    const onDrawn = async (kind: FeatureKind, geometry: Geometry) => {
        setDrawKind(null);
        if (placingNote && geometry.type === "Point") {
            setPlacingNote(false);
            const [lng, lat] = geometry.coordinates;
            setNoteDraft({ lat, lng });
            setHidden((h) => {
                const next = new Set(h);
                next.delete(NOTE_LAYER);
                return next;
            });
            setPanel({ type: "note" });
            return;
        }
        // 「地図に置く」のグループなら、オブジェクトではなくグループの位置にする
        if (placingPinKey !== null && geometry.type === "Point") {
            const id = placingPinKey;
            setPlacingPinKey(null);
            const [lng, lat] = geometry.coordinates;
            if (await savePin(id, { lat, lng })) {
                setSelectedPinKey(id);
                setPanel({ type: "group" });
            }
            return;
        }
        setBusy(true);
        try {
            const { feature } = await createFeature(map.id, kind, geometry, {
                layerId: drawLayerId,
            });
            setFeatures((list) => [...list, feature]);
            // 置いたレイヤーが隠れていたら出す
            setHidden((h) => {
                const next = new Set(h);
                next.delete(feature.layerId ?? 0);
                return next;
            });
            setSelectedId(feature.id);
            setPanel({ type: "feature", startEditing: true });
        } catch (e) {
            fail((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    const saveShape = async () => {
        const geometry = canvas.current?.editedGeometry();
        if (!geometry || shapeEditId === null) {
            setShapeEditId(null);
            return;
        }
        setBusy(true);
        try {
            const { feature } = await updateFeature(map.id, shapeEditId, {
                geometry,
            });
            replace(feature);
            setShapeEditId(null);
        } catch (e) {
            fail((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    // 未配置のグループ・メンバーのうち置けるものを、いま見ている範囲に格子で並べる
    const arrangePinsOf = async (kind: PinKind) => {
        const label = kind === "member" ? "メンバー" : "グループ";
        const movable = (
            kind === "member" ? unplacedMembers : unplacedGroups
        ).filter((g) => g.canMove);
        if (movable.length === 0 || !canvas.current) {
            return;
        }
        if (
            !(await confirm({
                title: `未配置の${label} ${movable.length} 件を、いまの地図に並べますか`,
                description:
                    "見ている範囲の空いている所に、置いてあるピンと重ならないように並べます。あとで一つずつ動かしたり、未配置に戻したりできます。",
                confirmLabel: "並べる",
            }))
        ) {
            return;
        }
        const arranged = canvas.current?.arrangeSpots(movable.length);
        if (!arranged) {
            return;
        }
        const spots = arranged.spots;
        setBusy(true);
        try {
            const res = await arrangePins(
                map.id,
                kind,
                movable.flatMap((g, i) => {
                    const p = spots[i];
                    return p ? [{ id: g.id, lat: p.lat, lng: p.lng }] : [];
                }),
            );
            const placed = new Map(res.placed.map((p) => [p.id, p]));
            setPins((list) =>
                list.map((g) => {
                    const p = g.kind === kind ? placed.get(g.id) : undefined;
                    return p
                        ? { ...g, position: { lat: p.lat, lng: p.lng } }
                        : g;
                }),
            );
            showPinLayer(kind);
            setToast(
                `${res.placed.length} 件の${label}を並べました${arranged.overflow ? "（空きが足りないので、一部は見えている範囲の外（下）に並べました）" : ""}`,
            );
        } catch (e) {
            fail((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    const startMoveMode = () => {
        setSelectedId(null);
        setSelectedPinKey(null);
        clearNote();
        setPanel(null);
        setDrawKind(null);
        setPlacingPinKey(null);
        setShapeEditId(null);
        setPinMoveKey(null);
        setUndoStack([]);
        setPickedCount(0);
        setMoveMode(true);
    };

    // 移動モードで動かすもの（target は "feature:1"・"group:2"・"member:3"・"note:4"）のいまの位置。
    // 未配置のグループ・メンバーは null、動かせないもの・見つからないものは undefined
    const positionOf = (target: string): Pos | undefined => {
        const [kind, raw] = target.split(":");
        const id = Number(raw);
        if (kind === "feature") {
            const f = features.find((x) => x.id === id);
            if (!f || f.geometry.type !== "Point") {
                return undefined;
            }
            const [lng, lat] = f.geometry.coordinates;
            return { lat, lng };
        }
        if (kind === "note") {
            const n = notes.find((x) => x.id === id);
            return n ? { lat: n.lat, lng: n.lng } : undefined;
        }
        return pins.find((p) => pinKey(p) === target)?.position;
    };

    // 一つを pos へ動かして保存する。すぐ画面に反映し、保存できなければ before に戻す
    const saveAt = async (
        target: string,
        pos: Pos,
        before: Pos,
    ): Promise<boolean> => {
        const [kind, raw] = target.split(":");
        const id = Number(raw);
        try {
            if (kind === "feature") {
                const f = features.find((x) => x.id === id);
                if (!f || !pos) {
                    return false;
                }
                const geometry: Geometry = {
                    type: "Point",
                    coordinates: [
                        Math.round(pos.lng * 1e7) / 1e7,
                        Math.round(pos.lat * 1e7) / 1e7,
                    ],
                };
                replace({ ...f, geometry });
                try {
                    const { feature } = await updateFeature(map.id, id, {
                        geometry,
                    });
                    replace(feature);
                } catch (e) {
                    replace(f);
                    throw e;
                }
                return true;
            }
            if (kind === "note") {
                if (!pos || !before) {
                    return false;
                }
                const setAt = (at: { lat: number; lng: number }) =>
                    setNotes((list) =>
                        list.map((n) => (n.id === id ? { ...n, ...at } : n)),
                    );
                setAt(pos);
                try {
                    const res = await updateNote(map.id, id, pos);
                    setNotes((list) =>
                        list.map((n) => (n.id === id ? res.note : n)),
                    );
                } catch (e) {
                    setAt(before);
                    throw e;
                }
                return true;
            }
            const pin = pins.find((p) => pinKey(p) === target);
            if (!pin) {
                return false;
            }
            const setPos = (position: Pos) =>
                setPins((list) =>
                    list.map((p) =>
                        pinKey(p) === target ? { ...p, position } : p,
                    ),
                );
            setPos(pos);
            try {
                const res = await placePin(map.id, pin.kind, pin.id, pos);
                setPos(res.position);
            } catch (e) {
                setPos(before);
                throw e;
            }
            return true;
        } catch (e) {
            fail((e as Error).message);
            return false;
        }
    };

    // 移動モードの一回の操作（一つ・まとめて・枠から置く）を保存する。record なら取り消しに積む
    const applyMoves = async (
        moves: { target: string; pos: Pos }[],
        record: boolean,
    ) => {
        const todo = moves.flatMap((m) => {
            const before = positionOf(m.target);
            return before === undefined ? [] : [{ ...m, before }];
        });
        if (todo.length === 0) {
            return;
        }
        if (record) {
            setUndoStack((st) => [
                ...st,
                todo.map((t) => ({ target: t.target, before: t.before })),
            ]);
        }
        await Promise.all(todo.map((t) => saveAt(t.target, t.pos, t.before)));
    };

    const onMoved = (moves: MovedItem[]) =>
        void applyMoves(
            moves.map((m) => ({
                target: m.target,
                pos: { lat: m.lat, lng: m.lng },
            })),
            true,
        );

    // 直前の移動を取り消す（枠から置いたものは未配置に戻る）
    const undoMove = async () => {
        const last = undoStack.at(-1);
        if (!last) {
            return;
        }
        setUndoStack((st) => st.slice(0, -1));
        await applyMoves(
            last.map((b) => ({ target: b.target, pos: b.before })),
            false,
        );
        setToast(
            last.length > 1
                ? `${last.length} 件の移動を取り消しました`
                : "移動を取り消しました",
        );
    };
    const undoRef = useRef(undoMove);
    undoRef.current = undoMove;
    // 移動モードの Ctrl+Z（Mac は ⌘Z）。入力欄の中では横取りしない
    useEffect(() => {
        if (!moveMode) {
            return;
        }
        const onKey = (e: KeyboardEvent) => {
            if (
                !(e.ctrlKey || e.metaKey) ||
                e.shiftKey ||
                e.altKey ||
                e.key.toLowerCase() !== "z"
            ) {
                return;
            }
            const t = e.target;
            if (
                t instanceof HTMLElement &&
                (t.isContentEditable ||
                    ["INPUT", "TEXTAREA", "SELECT"].includes(t.tagName))
            ) {
                return;
            }
            e.preventDefault();
            void undoRef.current();
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [moveMode]);

    // 移動モードで、未配置の枠から地図へ落としたグループ・メンバー
    const dropFromTray = (pin: EntityPin, x: number, y: number) => {
        const at = canvas.current?.latLngAt(x, y);
        if (!at || !pin.canMove) {
            return;
        }
        showPinLayer(pin.kind);
        void applyMoves([{ target: pinKey(pin), pos: at }], true);
    };

    // 現在地（polish-map-locate）: 押している間は追う。位置はサーバーに送らず、ほかの人にも見えない
    const [locating, setLocating] = useState(false);
    useEffect(() => {
        const handle = canvas.current;
        if (!locating) {
            handle?.showLocation(null);
            return;
        }
        if (!("geolocation" in navigator)) {
            setToast("この端末では現在地を取れません");
            setLocating(false);
            return;
        }
        let first = true;
        const watch = navigator.geolocation.watchPosition(
            (pos) => {
                const { latitude: lat, longitude: lng, accuracy } = pos.coords;
                handle?.showLocation({ lat, lng, accuracy });
                if (first) {
                    first = false;
                    handle?.focusPoint(lat, lng);
                }
            },
            (err) => {
                setToast(
                    err.code === err.PERMISSION_DENIED
                        ? "現在地の利用が許可されていません。ブラウザの設定で許可してください"
                        : "現在地を取れませんでした",
                );
                setLocating(false);
            },
            { enableHighAccuracy: true, maximumAge: 10_000, timeout: 20_000 },
        );
        return () => {
            navigator.geolocation.clearWatch(watch);
            handle?.showLocation(null);
        };
    }, [locating]);

    // `#map:名前`（/map/go）や直リンクから来たとき、そのピンを選んで地図の中央に出す
    useEffect(() => {
        if (!ready || deepLinked.current) {
            return;
        }
        deepLinked.current = true;
        const q = new URLSearchParams(window.location.search);
        const featureId = Number(q.get("f"));
        const key = q.get("pin");
        const noteId = Number(q.get("note"));
        if (noteId > 0) {
            const n = notes.find((x) => x.id === noteId);
            if (n) {
                selectNote(n.id);
                canvas.current?.focusPoint(n.lat, n.lng);
            }
        } else if (featureId > 0) {
            const f = features.find((x) => x.id === featureId);
            if (f) {
                pick(f);
            }
        } else if (key) {
            const p = pins.find((x) => pinKey(x) === key);
            if (p) {
                selectPin(key);
                if (p.position) {
                    showPinLayer(p.kind);
                    canvas.current?.focusPoint(p.position.lat, p.position.lng);
                }
            }
        }
        // 開いたときに一度だけ
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ready]);

    // 選んだものを URL に映す（polish-map-url）: 貼れば同じものが開き、読み直しても同じものが開く。
    // 履歴には積まない（Inertia は「戻る」でページを作り直すので、地図の表示位置が飛ぶ）
    useEffect(() => {
        if (!ready || !deepLinked.current) {
            return;
        }
        const url = new URL(window.location.href);
        for (const key of ["f", "pin", "note"]) {
            url.searchParams.delete(key);
        }
        if (selectedId !== null) {
            url.searchParams.set("f", String(selectedId));
        } else if (selectedPinKey !== null) {
            url.searchParams.set("pin", selectedPinKey);
        } else if (selectedNoteId !== null) {
            url.searchParams.set("note", String(selectedNoteId));
        }
        if (url.href !== window.location.href) {
            router.replace({ url: url.pathname + url.search + url.hash, preserveState: true, preserveScroll: true });
        }
    }, [ready, selectedId, selectedPinKey, selectedNoteId]);

    const savePinMove = async () => {
        const position = canvas.current?.editedPinPosition();
        const id = pinMoveKey;
        if (!position || id === null) {
            setPinMoveKey(null);
            return;
        }
        if (await savePin(id, position)) {
            setPinMoveKey(null);
        }
    };

    const pick = (f: MapFeature) => {
        setHidden((h) => {
            const next = new Set(h);
            next.delete(f.layerId ?? 0);
            return next;
        });
        setSelectedId(f.id);
        setSelectedPinKey(null);
        clearNote();
        setPanel({ type: "feature", startEditing: false });
        canvas.current?.focus(f);
    };

    const togglePanel = (type: "layers" | "history" | "settings" | "talk") => {
        setPanel((p) =>
            p?.type === type
                ? null
                : type === "history"
                  ? { type, featureId: null }
                  : { type },
        );
        clearNote();
        if (type !== "history") {
            setSelectedId(null);
            setSelectedPinKey(null);
        }
    };

    const panelBody = (() => {
        if (panel === null) {
            return null;
        }
        switch (panel.type) {
            case "feature":
                return selected ? (
                    <FeaturePanel
                        mapId={map.id}
                        imageMode={map.background === "image"}
                        feature={selected}
                        layers={layers}
                        groups={props.groups}
                        categories={categories}
                        startEditing={panel.startEditing}
                        shapeEditing={shapeEditId !== null}
                        onChanged={replace}
                        onDeleted={(id) => {
                            setFeatures((list) =>
                                list.filter((f) => f.id !== id),
                            );
                            setSelectedId(null);
                            setPanel(null);
                        }}
                        onClose={() => select(null)}
                        onFocus={() => canvas.current?.focus(selected)}
                        onStartShape={() => {
                            canvas.current?.focus(selected);
                            setShapeEditId(selected.id);
                        }}
                        onHistory={() =>
                            setPanel({
                                type: "history",
                                featureId: selected.id,
                            })
                        }
                        onError={fail}
                        onDirty={setDirty}
                    />
                ) : null;
            case "group":
                return selectedPin ? (
                    <GroupPanel
                        mapId={map.id}
                        group={selectedPin}
                        flowOn={props.flowOn}
                        busy={busy}
                        onClose={() => {
                            setSelectedPinKey(null);
                            setPanel(null);
                        }}
                        onFocus={() =>
                            selectedPin.position &&
                            canvas.current?.focusPoint(
                                selectedPin.position.lat,
                                selectedPin.position.lng,
                            )
                        }
                        onPlace={() => startPlacePin(pinKey(selectedPin))}
                        onMove={() => {
                            if (selectedPin.position) {
                                canvas.current?.focusPoint(
                                    selectedPin.position.lat,
                                    selectedPin.position.lng,
                                );
                            }
                            setPinMoveKey(pinKey(selectedPin));
                        }}
                        onUnplace={() =>
                            void savePin(pinKey(selectedPin), null)
                        }
                        onHistory={() =>
                            setPanel({
                                type: "history",
                                featureId: null,
                                pin: {
                                    kind: selectedPin.kind,
                                    id: selectedPin.id,
                                },
                            })
                        }
                    />
                ) : null;
            case "layers":
                return (
                    <LayersPanel
                        mapId={map.id}
                        layers={layers}
                        features={features}
                        groupCount={placedCount("group")}
                        memberCount={placedCount("member")}
                        photoCount={
                            props.diaryPlaces.filter((d) => d.photoUrl).length
                        }
                        noteCount={
                            notes.filter((n) => n.resolvedAt === null).length
                        }
                        resolvedNoteCount={
                            notes.filter((n) => n.resolvedAt !== null).length
                        }
                        showResolvedNotes={showResolvedNotes}
                        onShowResolvedNotes={setShowResolvedNotes}
                        onNoteList={props.noteListOn ? openNoteList : undefined}
                        hidden={hidden}
                        canManage={props.canManage}
                        onToggle={(id) =>
                            setHidden((h) => {
                                const next = new Set(h);
                                if (next.has(id)) {
                                    next.delete(id);
                                } else {
                                    next.add(id);
                                }
                                return next;
                            })
                        }
                        onShowAll={(show) =>
                            setHidden(
                                show
                                    ? new Set()
                                    : new Set([
                                          GROUP_LAYER,
                                          MEMBER_LAYER,
                                          PHOTO_LAYER,
                                          NOTE_LAYER,
                                          0,
                                          ...layers.map((l) => l.id),
                                      ]),
                            )
                        }
                        onLayers={setLayers}
                        onLayerDeleted={(id) => {
                            setLayers((list) =>
                                list.filter((l) => l.id !== id),
                            );
                            setFeatures((list) =>
                                list.map((f) =>
                                    f.layerId === id
                                        ? { ...f, layerId: null }
                                        : f,
                                ),
                            );
                            setDrawLayerId((cur) => (cur === id ? null : cur));
                        }}
                        onPick={pick}
                        onClose={() => setPanel(null)}
                        onError={fail}
                    />
                );
            case "history": {
                const target =
                    panel.featureId !== null
                        ? features.find((f) => f.id === panel.featureId)
                        : null;
                return (
                    <HistoryPanel
                        mapId={map.id}
                        featureId={panel.featureId}
                        pin={panel.pin ?? null}
                        featureName={
                            panel.pin
                                ? (pins.find(
                                      (p) =>
                                          panel.pin &&
                                          pinKey(p) === pinKey(panel.pin),
                                  )?.name ?? null)
                                : (target?.name ?? null)
                        }
                        currentName={(id) =>
                            features.find((f) => f.id === id)?.name ?? null
                        }
                        onClose={() =>
                            panel.featureId !== null && target
                                ? setPanel({
                                      type: "feature",
                                      startEditing: false,
                                  })
                                : panel.pin && selectedPin
                                  ? setPanel({ type: "group" })
                                  : setPanel(null)
                        }
                        onPick={(id) => {
                            const f = features.find((x) => x.id === id);
                            if (f) {
                                pick(f);
                            }
                        }}
                    />
                );
            }
            case "note": {
                const note = notes.find((n) => n.id === selectedNoteId) ?? null;
                return note || noteDraft ? (
                    <NotePanel
                        key={note?.id ?? "draft"}
                        mapId={map.id}
                        note={note}
                        draft={noteDraft}
                        onSaved={(saved) => {
                            setNotes((list) =>
                                list.some((n) => n.id === saved.id)
                                    ? list.map((n) =>
                                          n.id === saved.id ? saved : n,
                                      )
                                    : [saved, ...list],
                            );
                            setNoteDraft(null);
                            setSelectedNoteId(saved.id);
                        }}
                        onDeleted={(id) => {
                            setNotes((list) => list.filter((n) => n.id !== id));
                            if (panel.fromList) {
                                openNoteList();
                            } else {
                                closeNote();
                            }
                        }}
                        onClose={closeNote}
                        onBack={panel.fromList ? openNoteList : undefined}
                        onFocus={() => {
                            const at = note ?? noteDraft;
                            if (at) {
                                canvas.current?.focusPoint(at.lat, at.lng);
                            }
                        }}
                        onError={fail}
                        onDirty={setDirty}
                        linkOn={props.noteSocialOn}
                    />
                ) : null;
            }
            case "noteList":
                return (
                    <NoteListPanel
                        notes={notes}
                        onPick={pickNote}
                        onClose={() => setPanel(null)}
                    />
                );
            case "talk":
                return (
                    <TalkPanel
                        mapId={map.id}
                        onClose={() => setPanel(null)}
                    />
                );
            case "settings":
                return (
                    <SettingsPanel
                        map={map}
                        groups={props.groups}
                        defaults={props.defaults}
                        currentView={() => canvas.current?.view() ?? null}
                        preferImage={props.setup}
                        onUpdated={setMap}
                        onPinPreview={setPinPreview}
                        onSaved={(m) => {
                            setMap(m);
                            setPanel(null);
                            setToast("設定を保存しました");
                        }}
                        onClose={() => setPanel(null)}
                    />
                );
        }
    })();

    return (
        <div className="fixed inset-0 flex flex-col overflow-hidden bg-background text-foreground">
            <Head title={map.title || "Map"} />
            <header className="z-[1100] flex h-12 shrink-0 items-center gap-1 border-b border-border bg-card px-2 pt-safe sm:gap-2 sm:px-3">
                <Priv8SnsHome />
                <Link
                    href="/map"
                    aria-label="Map の一覧"
                    className="flex items-center gap-1.5 rounded-md px-2 py-1 text-sm hover:bg-accent"
                >
                    <MapPinned className="size-4 text-primary" aria-hidden />
                    <span className="hidden sm:inline">Map</span>
                </Link>
                <span className="text-muted-foreground" aria-hidden>
                    /
                </span>
                <h1
                    className="min-w-0 flex-1 truncate text-sm"
                    title={map.description || undefined}
                >
                    {map.title}
                </h1>
                <HeaderButton
                    active={panel?.type === "layers"}
                    onClick={() => unlessDirty(() => togglePanel("layers"))}
                    label="レイヤー"
                >
                    <Layers className="size-4" aria-hidden />
                </HeaderButton>
                <HeaderButton
                    active={
                        panel?.type === "history" &&
                        panel.featureId === null &&
                        !panel.pin
                    }
                    onClick={() => unlessDirty(() => togglePanel("history"))}
                    label="履歴"
                >
                    <History className="size-4" aria-hidden />
                </HeaderButton>
                {talkOn && (
                    <HeaderButton
                        active={panel?.type === "talk"}
                        onClick={() => unlessDirty(() => togglePanel("talk"))}
                        label="SNS での会話"
                    >
                        <MessagesSquare className="size-4" aria-hidden />
                    </HeaderButton>
                )}
                {props.canManage && (
                    <HeaderButton
                        active={panel?.type === "settings"}
                        onClick={() => unlessDirty(() => togglePanel("settings"))}
                        label="設定"
                    >
                        <Settings className="size-4" aria-hidden />
                    </HeaderButton>
                )}
            </header>

            <MapsMain>
                <div className="relative min-w-0 flex-1">
                    <MapCanvas
                        // 背景（地図か画像か、どの画像か）が変わったら地図を作り直す
                        key={
                            map.background === "image" && map.image
                                ? map.image.url
                                : "osm"
                        }
                        ref={canvas}
                        onReady={() => setReady(true)}
                        pinStyle={pinStyle}
                        image={map.background === "image" ? map.image : null}
                        tileUrl={map.effectiveTileUrl}
                        attribution={
                            map.background === "image"
                                ? ""
                                : attributionOf(
                                      map,
                                      props.defaults.tileAttribution,
                                  )
                        }
                        maxZoom={props.defaults.maxZoom}
                        center={[map.centerLat, map.centerLng]}
                        zoom={map.zoom}
                        features={shown}
                        layers={layerMap}
                        selectedId={selectedId}
                        shapeEditId={shapeEditId}
                        drawKind={drawKind}
                        onSelect={(id) => unlessDirty(() => select(id))}
                        entityPins={placedPins}
                        selectedPinKey={selectedPinKey}
                        pinMoveKey={pinMoveKey}
                        onSelectPin={(key) => unlessDirty(() => selectPin(key))}
                        photos={photos}
                        notes={noteMarkers}
                        selectedNoteId={selectedNoteId}
                        onSelectNote={(id) => unlessDirty(() => selectNote(id))}
                        onSelectPhoto={(target) =>
                            unlessDirty(() =>
                                target.startsWith("feature:")
                                    ? select(Number(target.slice(8)))
                                    : selectPin(target),
                            )
                        }
                        moveMode={moveMode}
                        onMoved={onMoved}
                        onPickChange={setPickedCount}
                        onDrawn={(kind, geometry) =>
                            void onDrawn(kind, geometry)
                        }
                    />

                    {drawKind === null && (!editing || moveMode) && (
                        // グループとメンバーは別の枠（左下に縦に並べる）。移動モードでは下のバーと重ならないよう左上に
                        // 出し、行を地図へドラッグして置ける（map-arrange-polish）
                        <div
                            className={cn(
                                "absolute left-2 z-[1000] flex max-w-[calc(100%-5rem)] flex-col gap-2",
                                moveMode ? "top-2" : "bottom-8",
                            )}
                        >
                            {(["group", "member"] as const).map((kind) => {
                                const list =
                                    kind === "group"
                                        ? unplacedGroups
                                        : unplacedMembers;
                                return (
                                    <GroupTray
                                        key={kind}
                                        title={
                                            kind === "group"
                                                ? "未配置のグループ"
                                                : "未配置のメンバー"
                                        }
                                        groups={list}
                                        onPick={(p) =>
                                            moveMode
                                                ? setToast(
                                                      p.canMove
                                                          ? `「${p.name}」を地図へドラッグすると、そこに置けます`
                                                          : `「${p.name}」は動かせません`,
                                                  )
                                                : unlessDirty(() =>
                                                      selectPin(pinKey(p)),
                                                  )
                                        }
                                        busy={busy}
                                        onArrange={
                                            !moveMode &&
                                            list.some((g) => g.canMove)
                                                ? () => void arrangePinsOf(kind)
                                                : null
                                        }
                                        onDrop={moveMode ? dropFromTray : null}
                                    />
                                );
                            })}
                        </div>
                    )}

                    {drawKind === null && !editing && (
                        <div className="absolute right-2 top-2 z-[1000] flex flex-col gap-1 rounded-xl border border-border bg-card/95 p-1 shadow-md">
                            {props.canEdit && (
                                <>
                                    <ToolButton
                                        onClick={() => unlessDirty(() => startDraw("point"))}
                                        label="ピン"
                                        disabled={busy}
                                    >
                                        <MapPin
                                            className="size-5"
                                            aria-hidden
                                        />
                                    </ToolButton>
                                    <ToolButton
                                        onClick={() => unlessDirty(() => startDraw("line"))}
                                        label="線"
                                        disabled={busy}
                                    >
                                        <Spline
                                            className="size-5"
                                            aria-hidden
                                        />
                                    </ToolButton>
                                    <ToolButton
                                        onClick={() => unlessDirty(() => startDraw("polygon"))}
                                        label="面"
                                        disabled={busy}
                                    >
                                        <Pentagon
                                            className="size-5"
                                            aria-hidden
                                        />
                                    </ToolButton>
                                </>
                            )}
                            {/* 付箋はマップを見られる人ならだれでも貼れる（map-sticky-notes） */}
                            <ToolButton
                                onClick={() => unlessDirty(startPlaceNote)}
                                label="付箋"
                                title="付箋を貼る（この場所について話す）"
                                disabled={busy}
                            >
                                <StickyNote className="size-5" aria-hidden />
                            </ToolButton>
                            {canMoveAny && (
                                <ToolButton
                                    onClick={() => unlessDirty(startMoveMode)}
                                    label="移動"
                                    title="移動モード（ピンをドラッグでどんどん動かす）"
                                    disabled={busy}
                                >
                                    <Hand className="size-5" aria-hidden />
                                </ToolButton>
                            )}
                        </div>
                    )}

                    {map.background !== "image" && drawKind === null && !editing && (
                        <button
                            type="button"
                            onClick={() => setLocating((v) => !v)}
                            aria-pressed={locating}
                            aria-label={locating ? "現在地を消す" : "現在地を出す"}
                            title={locating ? "現在地を消す" : "現在地を出す（この画面だけ、ほかの人には見えません）"}
                            className={cn(
                                "absolute right-2 bottom-8 z-[1000] flex size-12 items-center justify-center rounded-xl border border-border bg-card/95 shadow-md hover:bg-accent",
                                locating && "text-primary",
                            )}
                        >
                            <LocateFixed className="size-5" aria-hidden />
                        </button>
                    )}

                    {moveMode && (
                        <FloatingBar>
                            <p className="w-full text-sm sm:w-auto sm:flex-1">
                                <span className="text-primary">移動モード</span>
                                {pickedCount > 0
                                    ? `：${pickedCount} 件を選択中。どれか一つをドラッグすると、まとめて動きます`
                                    : "：ピンや付箋をドラッグして放すと、その場で保存します。何もない所を引くと枠で囲んで選べます"}
                            </p>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => void undoMove()}
                                disabled={undoStack.length === 0}
                                title="直前の移動を取り消す（Ctrl+Z）"
                            >
                                <Undo2 className="size-4" aria-hidden />
                                取り消す
                            </Button>
                            <Button
                                size="sm"
                                onClick={() => setMoveMode(false)}
                            >
                                <Check className="size-4" aria-hidden />
                                終わる
                            </Button>
                        </FloatingBar>
                    )}

                    {drawKind !== null && (
                        <FloatingBar>
                            <p className="w-full text-sm sm:w-auto">
                                {placingNote
                                    ? "地図を押して、付箋を貼る場所を決めてください"
                                    : placingPin
                                      ? `地図を押して、「${placingPin.name}」を置く場所を決めてください`
                                      : DRAW_HINT[drawKind]}
                            </p>
                            {!placingPin && !placingNote && (
                                <Select
                                    size="compact"
                                    value={drawLayerId ?? ""}
                                    onChange={(e) =>
                                        setDrawLayerId(
                                            e.target.value === ""
                                                ? null
                                                : Number(e.target.value),
                                        )
                                    }
                                    aria-label="置くレイヤー"
                                    className="w-auto"
                                >
                                    <option value="">レイヤーなし</option>
                                    {layers.map((l) => (
                                        <option key={l.id} value={l.id}>
                                            {l.icon} {l.name}
                                        </option>
                                    ))}
                                </Select>
                            )}
                            {drawKind !== "point" && (
                                <>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            canvas.current?.undoVertex()
                                        }
                                    >
                                        <Undo2 className="size-4" aria-hidden />
                                        1つ戻す
                                    </Button>
                                    <Button
                                        size="sm"
                                        onClick={() =>
                                            canvas.current?.finishDraw()
                                        }
                                    >
                                        <Check className="size-4" aria-hidden />
                                        完了
                                    </Button>
                                </>
                            )}
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={stopDraw}
                            >
                                <X className="size-4" aria-hidden />
                                やめる
                            </Button>
                        </FloatingBar>
                    )}

                    {shapeEditId !== null && (
                        <FloatingBar>
                            <p className="w-full text-sm sm:w-auto">
                                {selected?.kind === "point"
                                    ? "ピンを引っぱって動かします"
                                    : "頂点を引っぱって形を変えます。辺の真ん中の点で頂点を足せます。全体も引っぱれます"}
                            </p>
                            <Button
                                size="sm"
                                onClick={() => void saveShape()}
                                loading={busy}
                            >
                                <Check className="size-4" aria-hidden />
                                保存
                            </Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => setShapeEditId(null)}
                            >
                                やめる
                            </Button>
                        </FloatingBar>
                    )}

                    {pinMoveKey !== null && (
                        <FloatingBar>
                            <p className="w-full text-sm sm:w-auto">
                                {pinMoveKey.startsWith("member") ? "メンバー" : "グループ"}のピンを引っぱって動かします
                            </p>
                            <Button
                                size="sm"
                                onClick={() => void savePinMove()}
                                loading={busy}
                            >
                                <Check className="size-4" aria-hidden />
                                保存
                            </Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => setPinMoveKey(null)}
                            >
                                やめる
                            </Button>
                        </FloatingBar>
                    )}

                    {toast && (
                        <div
                            role="status"
                            className="absolute left-1/2 top-3 z-[1001] max-w-[90%] -translate-x-1/2 rounded-lg bg-foreground px-4 py-2 text-sm text-background shadow-lg"
                        >
                            {toast}
                        </div>
                    )}
                </div>

                {panelBody && !editing && (
                    <aside
                        className={cn(
                            "absolute inset-x-0 bottom-0 z-[1001] max-h-[60%] overflow-y-auto rounded-t-2xl border-t border-border bg-card p-4 pb-safe-4 shadow-2xl",
                            "md:static md:z-auto md:max-h-none md:w-96 md:shrink-0 md:rounded-none md:border-l md:border-t-0 md:shadow-none",
                        )}
                    >
                        {panelBody}
                    </aside>
                )}
            </MapsMain>
            <ConfirmDialogHost />
        </div>
    );
}

// アプリの枠（MemberLayout）を使わず、地図を画面いっぱいに出す（app.tsx）
MapShow.layout = () => Bare;

function Bare({ children }: { children?: ReactNode }) {
    return <>{children}</>;
}

function HeaderButton({
    active,
    onClick,
    label,
    children,
}: {
    active: boolean;
    onClick: () => void;
    label: string;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={active}
            title={label}
            className={cn(
                "flex min-h-9 items-center gap-1.5 rounded-md px-2 text-sm hover:bg-accent",
                active && "bg-accent text-primary",
            )}
        >
            {children}
            <span className="hidden sm:inline">{label}</span>
        </button>
    );
}

function ToolButton({
    onClick,
    label,
    disabled,
    title,
    children,
}: {
    onClick: () => void;
    label: string;
    disabled?: boolean;
    title?: string;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={disabled}
            title={title ?? `${label}を置く`}
            className="flex size-12 flex-col items-center justify-center gap-0.5 rounded-lg text-foreground hover:bg-accent disabled:opacity-50"
        >
            {children}
            <span className="text-3xs leading-none">{label}</span>
        </button>
    );
}

function FloatingBar({ children }: { children: ReactNode }) {
    return (
        <div className="absolute inset-x-2 bottom-3 z-[1000] mx-auto flex max-w-2xl flex-wrap items-center gap-2 rounded-xl border border-border bg-card/95 p-2 pb-safe-2 shadow-lg sm:inset-x-4">
            {children}
        </div>
    );
}
