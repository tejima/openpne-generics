/** priv8: 地図のタイル（スリッピーマップの番号）の計算。グループ・メンバーのページの小さな地図の窓（components/priv8-map-places）で使う。 */

/** 緯度・経度のタイル（左上が 3×3 の真ん中）と、3×3 の左上からの位置（px） */
export function tileOf(
    lat: number,
    lng: number,
    z: number,
): { tx: number; ty: number; px: number; py: number } {
    const n = 2 ** z;
    const rad = (lat * Math.PI) / 180;
    const fx = ((lng + 180) / 360) * n;
    const fy =
        ((1 - Math.log(Math.tan(rad) + 1 / Math.cos(rad)) / Math.PI) / 2) * n;
    const tx = Math.floor(fx);
    const ty = Math.floor(fy);
    return {
        tx,
        ty,
        px: Math.round((fx - tx + 1) * 256),
        py: Math.round((fy - ty + 1) * 256),
    };
}

export function tileUrl(
    template: string,
    z: number,
    x: number,
    y: number,
): string {
    return template
        .replace("{s}", "a")
        .replace("{r}", "")
        .replace("{z}", String(z))
        .replace("{x}", String(x))
        .replace("{y}", String(y));
}
