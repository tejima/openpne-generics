import { Link } from "@inertiajs/react";
import { MapPinned } from "lucide-react";
import type { CSSProperties, ReactNode } from "react";
import { tileOf, tileUrl } from "@/lib/priv8-map-tiles";

/** App\Features\Priv8Maps\MapWindow: 一点のまわりの小さな窓 */
export interface MapWindowData {
    lat: number;
    lng: number;
    image?: { url: string; x: number; y: number; aspect: number };
    tiles?: { url: string; attribution: string };
}

/** App\Features\Priv8Maps\MapPlaces */
export interface MapPlace extends MapWindowData {
    mapId: number;
    title: string;
    href: string;
}

export interface MapPlaces {
    places: MapPlace[];
    more: number;
    placeHref: string | null;
}

/** 地図の窓のズーム（タイル 3×3 枚で、まわりの数百 m が見える） */
const TILE_ZOOM = 17;

/** 「マップの上の場所」の見出しの右に出す「ほか n 件」 */
export function mapPlacesMore(
    data: MapPlaces,
): { href: string; label: string } | undefined {
    return data.more > 0
        ? { href: "/map", label: `ほか ${data.more} 件` }
        : undefined;
}

/**
 * priv8: グループ・メンバーのページの「マップの上の場所」の中身（map-sns-where-card）。見出しの枠はページの Section。
 * 置かれているマップごとに小さな地図の窓、押すとマップでそのピンが選ばれて開く。置かれていなければ、置ける人には置きに行く口。
 */
export function MapPlacesBody({
    data,
    who,
    image,
}: {
    data: MapPlaces;
    who: string;
    /** 窓のまん中に出す顔（グループの画像・メンバーのアバター）。マップのピンと同じ */
    image: string;
}) {
    if (data.places.length === 0) {
        return (
            <p className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                <MapPinned className="size-4" aria-hidden />
                {who}は、まだどのマップにも置かれていません。
                {data.placeHref && (
                    <Link href={data.placeHref} className="text-link underline">
                        マップに置く
                    </Link>
                )}
            </p>
        );
    }
    return (
        <ul className="grid gap-3 sm:grid-cols-2">
            {data.places.map((p) => (
                <li
                    key={p.mapId}
                    className="overflow-hidden rounded-xl border border-border"
                >
                    <Link href={p.href} className="block hover:bg-accent">
                        <MapWindowView
                            window={p}
                            marker={<FaceMarker src={image} />}
                        />
                        <span className="flex items-center gap-1.5 px-3 py-2 text-sm">
                            <MapPinned
                                className="size-4 shrink-0 text-primary"
                                aria-hidden
                            />
                            <span className="min-w-0 truncate">{p.title}</span>
                        </span>
                    </Link>
                    {p.tiles && (
                        <p className="truncate px-3 pb-2 text-3xs text-muted-foreground">
                            {p.tiles.attribution}
                        </p>
                    )}
                </li>
            ))}
        </ul>
    );
}

/** 窓: その場所がまん中に来るように、背景の画像の切り抜きか、まわりのタイル。まん中に印（marker） */
export function MapWindowView({
    window: w,
    marker,
    className = "h-36",
}: {
    window: MapWindowData;
    marker: ReactNode;
    className?: string;
}) {
    return (
        <span
            className={`relative block overflow-hidden bg-muted ${className}`}
        >
            {w.image ? (
                <ImageCrop image={w.image} />
            ) : w.tiles ? (
                <TileCrop lat={w.lat} lng={w.lng} url={w.tiles.url} />
            ) : null}
            <span className="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                {marker}
            </span>
        </span>
    );
}

/** その場所の印。マップのピンと同じ顔（グループの画像・アバター） */
export function FaceMarker({
    src,
    className = "size-10",
}: {
    src: string;
    className?: string;
}) {
    return (
        <img
            src={src}
            alt=""
            className={`block rounded-full border-3 border-background object-cover shadow-md ${className}`}
        />
    );
}

/** 背景の画像を 2.5 倍にして、その場所が窓のまん中に来るように置く */
function ImageCrop({ image }: { image: NonNullable<MapWindowData["image"]> }) {
    return (
        <img
            src={image.url}
            alt=""
            loading="lazy"
            className="absolute top-1/2 left-1/2 w-[250%] max-w-none -translate-x-(--x) -translate-y-(--y)"
            style={
                { "--x": `${image.x}%`, "--y": `${image.y}%` } as CSSProperties
            }
        />
    );
}

/** その場所のまわりのタイル 3×3 枚（768px 四方）を、その場所が窓のまん中に来るように置く */
function TileCrop({
    lat,
    lng,
    url,
}: {
    lat: number;
    lng: number;
    url: string;
}) {
    const { tx, ty, px, py } = tileOf(lat, lng, TILE_ZOOM);
    const tiles = [];
    for (let dy = -1; dy <= 1; dy++) {
        for (let dx = -1; dx <= 1; dx++) {
            tiles.push({ x: tx + dx, y: ty + dy, key: `${dx},${dy}` });
        }
    }
    return (
        <span
            className="absolute top-1/2 left-1/2 grid size-[768px] -translate-x-(--px) -translate-y-(--py) grid-cols-3"
            style={{ "--px": `${px}px`, "--py": `${py}px` } as CSSProperties}
        >
            {tiles.map((t) => (
                <img
                    key={t.key}
                    src={tileUrl(url, TILE_ZOOM, t.x, t.y)}
                    alt=""
                    loading="lazy"
                    className="size-64 max-w-none"
                />
            ))}
        </span>
    );
}
