import type { PageProps } from "@/types";

/** priv8: マップ（/map、App\Features\Priv8Maps）の画面に届く形。 */

export interface MemberRef {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

export interface GroupRef {
    id: number;
    name: string;
    /** priv8: グループのアイコンの絵文字。場所のアイコンが無いときに出す */
    emoji?: string | null;
}

export type FeatureKind = "point" | "line" | "polygon";

/** 経度・緯度の順（GeoJSON の決まり） */
export type Position = [number, number];

export type Geometry =
    | { type: "Point"; coordinates: Position }
    | { type: "LineString"; coordinates: Position[] }
    | { type: "Polygon"; coordinates: Position[][] };

export interface MapInfo {
    id: number;
    title: string;
    description: string;
    scope: "members" | "group";
    group: GroupRef | null;
    editScope: "owner" | "viewers" | "group";
    editGroup: GroupRef | null;
    centerLat: number;
    centerLng: number;
    zoom: number;
    background: "osm" | "image";
    pinMode: PinStyle["mode"];
    pinSize: PinSize;
    pinZoom: number | null;
    image: { url: string; width: number; height: number } | null;
    tileUrl: string;
    tileAttribution: string;
    effectiveTileUrl: string;
    effectiveTileAttribution: string;
    owner: MemberRef | null;
    updatedAt: string | null;
}

export interface MapLayer {
    id: number;
    name: string;
    description: string;
    color: string;
    icon: string;
    visible: boolean;
    position: number;
}

export interface FeatureImage {
    name: string;
    url: string;
    width: number | null;
    height: number | null;
}

export interface MapFeature {
    id: number;
    kind: FeatureKind;
    geometry: Geometry;
    name: string;
    category: string;
    description: string;
    color: string;
    icon: string;
    layerId: number | null;
    group: GroupRef | null;
    photos: FeatureImage[];
    createdBy: MemberRef | null;
    updatedBy: MemberRef | null;
    createdAt: string | null;
    updatedAt: string | null;
    canEdit: boolean;
}

export interface MapChange {
    id: number;
    targetType: "map" | "layer" | "feature" | "group" | "member";
    targetId: number | null;
    targetName: string;
    action:
        | "create"
        | "update"
        | "move"
        | "delete"
        | "image_add"
        | "image_delete"
        | "place"
        | "unplace";
    member: MemberRef | null;
    fields: string[];
    createdAt: string | null;
}

export type PinKind = "group" | "member";

/**
 * すべてのグループ・メンバー。position が null なら「未配置」。
 * memberCount はグループのとき、avatarColor・isAi はメンバーのとき。
 */
export interface EntityPin {
    kind: PinKind;
    id: number;
    name: string;
    description: string;
    imageUrl: string | null;
    /** priv8: グループのアイコンの絵文字。画像の無いグループのピンに出す */
    emoji?: string | null;
    memberCount: number | null;
    avatarColor?: string | null;
    isAi?: boolean;
    position: { lat: number; lng: number } | null;
    canMove: boolean;
    /** グループならメンバーであること、メンバーなら本人であること */
    isMember: boolean;
}

/** グループ・メンバーのピンを一意に指すキー（"group:3"・"member:5"） */
export const pinKey = (p: { kind: PinKind; id: number }): string =>
    `${p.kind}:${p.id}`;

/** レイヤーの表示の切り替えで、グループ・メンバーのピンを表す番号 */
export const GROUP_LAYER = -1;
export const MEMBER_LAYER = -2;
/** みんなの写真（日記の写真）の層 */
export const PHOTO_LAYER = -3;
/** 地図の上の付箋の層 */
export const NOTE_LAYER = -4;

interface NoteMember {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

/** 地図の上の付箋（App\Features\Priv8Maps\MapNote::payload） */
export interface MapNote {
    id: number;
    lat: number;
    lng: number;
    body: string;
    author: NoteMember | null;
    createdAt: string | null;
    resolvedAt: string | null;
    resolvedBy: NoteMember | null;
    /** 解決・再開・消すができるか（貼った人とマップを編集できる人） */
    canManage: boolean;
    replies: {
        id: number;
        body: string;
        author: NoteMember | null;
        createdAt: string | null;
        canDelete: boolean;
    }[];
}

/** App\Features\Priv8Maps\MapDiaryLinks::places: 日記のある場所（target は "feature:12"・"group:3"・"member:5"） */
export interface DiaryPlace {
    target: string;
    count: number;
    photoUrl: string | null;
}

/** その場所の「ここでの日記」 */
export interface PlaceDiary {
    id: number;
    title: string;
    href: string;
    author: {
        id: number;
        name: string;
        imageUrl: string | null;
        avatarColor: string | null;
        isAi: boolean;
    };
    createdAt: string | null;
    photos: string[];
}

export const pinLayer = (kind: PinKind): number =>
    kind === "member" ? MEMBER_LAYER : GROUP_LAYER;

export interface MapDefaults {
    centerLat: number;
    centerLng: number;
    zoom: number;
    maxZoom: number;
    tileUrl: string;
    tileAttribution: string;
}

export interface MapShowProps extends PageProps {
    map: MapInfo;
    layers: MapLayer[];
    features: MapFeature[];
    groupPins: EntityPin[];
    memberPins: EntityPin[];
    diaryPlaces: DiaryPlace[];
    notes: MapNote[];
    flowOn: boolean;
    canEdit: boolean;
    canManage: boolean;
    myGroupIds: number[];
    groups: GroupRef[];
    /** 付箋の一覧（map-note-list）。設定 PRIV8_MAP_NOTE_LIST がオンのときだけ true */
    noteListOn: boolean;
    /** 付箋のリンクのコピー（設定 priv8.map_note_social） */
    noteSocialOn: boolean;
    /** 画像のマップとして作った直後（設定のパネルを開いて画像を求める） */
    setup: boolean;
    defaults: MapDefaults;
    /** ほかの人の変更を取り込むための版の印（polish-map-live） */
    live: { stamp: string; lastChangeId: number };
}

export interface MapRow {
    id: number;
    title: string;
    description: string;
    scope: "members" | "group";
    group: GroupRef | null;
    owner: MemberRef | null;
    featureCount: number;
    updatedAt: string | null;
}

export interface MapsIndexProps extends PageProps {
    maps: MapRow[];
    filter: GroupRef | null;
    /** `#map:名前` で探して見つからなかった名前 */
    notFound: string | null;
}

/** 情報の項目（送るときの形）。 */
export interface FeatureFields {
    name: string;
    category: string;
    description: string;
    color: string;
    icon: string;
    layerId: number | null;
    groupId: number | null;
}

export const KIND_LABEL: Record<FeatureKind, string> = {
    point: "ピン",
    line: "線",
    polygon: "面",
};

export const FALLBACK_COLOR = "#475569";

export type PinSize =
    "xxxsmall" | "xxsmall" | "xsmall" | "small" | "medium" | "large" | "xlarge";

/**
 * ピンの大きさ。screen は画面で固定、map は地図・画像に合わせて拡大・縮小（zoom の倍率で size の大きさ。
 * zoom が null なら、画像は開いたときの倍率、地図は初期のズーム）。
 */
export interface PinStyle {
    mode: "screen" | "map";
    size: PinSize;
    zoom: number | null;
}

// 小さい順（設定のボタンもこの順）。小さくする需要が多いので、小より下に 3 段
export const PIN_SIZE_SCALE: Record<PinSize, number> = {
    xxxsmall: 0.25,
    xxsmall: 0.35,
    xsmall: 0.5,
    small: 0.7,
    medium: 1,
    large: 1.4,
    xlarge: 2,
};

export const PIN_SIZE_LABEL: Record<PinSize, string> = {
    xxxsmall: "最小",
    xxsmall: "極小",
    xsmall: "小さめ",
    small: "小",
    medium: "中",
    large: "大",
    xlarge: "特大",
};

/** 地図・画像に合わせるとき、これより小さくなったら名前を隠す */
export const PIN_LABEL_MIN_SCALE = 0.45;

/** 画面で固定のときも、これより小さい大きさなら名前を隠す（ピンより名前の方が大きくなるので） */
export const PIN_LABEL_MIN_FIXED_SCALE = 0.35;

/** いまの倍率でのピンの倍率。小さすぎ・大きすぎにはしない（0.1〜6）。描き直しを減らすため 0.01 単位 */
export function pinScale(
    style: PinStyle,
    zoomNow: number,
    refZoom: number,
): number {
    const base = PIN_SIZE_SCALE[style.size];
    const raw = style.mode === "map" ? base * 2 ** (zoomNow - refZoom) : base;
    return Math.round(Math.min(6, Math.max(0.1, raw)) * 100) / 100;
}
