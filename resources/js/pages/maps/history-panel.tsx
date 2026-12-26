import { X } from "lucide-react";
import { useEffect, useState } from "react";
import { Avatar } from "@/components/avatar";
import { Heading } from "@/components/ui/heading";
import { Timestamp } from "@/components/timestamp";
import { fetchHistory } from "./api";
import type { MapChange, PinKind } from "./types";

const ACTION: Record<MapChange["action"], string> = {
    create: "作った",
    update: "直した",
    move: "動かした",
    delete: "消した",
    image_add: "写真を足した",
    image_delete: "写真を外した",
    place: "地図に置いた",
    unplace: "未配置に戻した",
};

const TARGET: Record<MapChange["targetType"], string> = {
    map: "マップ",
    layer: "レイヤー",
    feature: "",
    group: "グループ",
    member: "メンバー",
};

const FIELD: Record<string, string> = {
    name: "名前",
    title: "名前",
    category: "種類",
    description: "説明",
    color: "色",
    icon: "アイコン",
    layerId: "レイヤー",
    groupId: "グループ",
    // 元の Stock（ドキュメント）と結び付けていたころの履歴に残る
    docIds: "関連するページ",
    geometry: "位置・形",
    scope: "閲覧の範囲",
    editScope: "編集の範囲",
    editGroupId: "編集のグループ",
    centerLat: "初期の位置",
    centerLng: "初期の位置",
    zoom: "初期のズーム",
    background: "背景",
    image: "背景の画像",
    pinMode: "ピンの大きさ",
    pinSize: "ピンの大きさ",
    pinZoom: "ピンの大きさ",
    tileUrl: "背景の地図",
    tileAttribution: "背景のクレジット",
    visible: "初期の表示",
    // レイヤーでは並び、グループでは位置（どちらも一つの語にまとめる）
    position: "位置・並び",
};

/** 変更の履歴（新しい順）。featureId があれば、そのオブジェクトの分だけ。 */
export function HistoryPanel({
    mapId,
    featureId,
    pin,
    featureName,
    currentName,
    onClose,
    onPick,
}: {
    mapId: number;
    featureId: number | null;
    pin: { kind: PinKind; id: number } | null;
    featureName: string | null;
    currentName: (featureId: number) => string | null;
    onClose: () => void;
    onPick: (featureId: number) => void;
}) {
    const [changes, setChanges] = useState<MapChange[] | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        let stale = false;
        setChanges(null);
        fetchHistory(mapId, featureId ?? undefined, pin ?? undefined)
            .then((body) => !stale && setChanges(body.changes))
            .catch((e: Error) => !stale && setError(e.message));
        return () => {
            stale = true;
        };
        // pin は種類と id で比べる（毎回新しいオブジェクトで来るので）
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [mapId, featureId, pin?.kind, pin?.id]);

    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between">
                <Heading as="h2" variant="section" className="min-w-0 truncate">
                    {featureId || pin
                        ? `「${featureName || "名前なし"}」の履歴`
                        : "変更の履歴"}
                </Heading>
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="閉じる"
                    className="rounded-full p-1 text-muted-foreground hover:bg-accent"
                >
                    <X className="size-5" />
                </button>
            </div>
            {error && <p className="text-sm text-destructive">{error}</p>}
            {changes === null && !error && (
                <p className="text-sm text-muted-foreground">読み込み中…</p>
            )}
            {changes?.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    まだ変更はありません
                </p>
            )}
            <ol className="space-y-3">
                {changes?.map((c) => {
                    const fields = [
                        ...new Set(c.fields.map((k) => FIELD[k] ?? k)),
                    ];
                    // オブジェクトは、いまの名前があればそれで出す（置いたときは名前が無いことが多い）
                    const name =
                        (c.targetType === "feature" && c.targetId !== null
                            ? currentName(c.targetId)
                            : null) || c.targetName;
                    const clickable =
                        c.targetType === "feature" &&
                        c.action !== "delete" &&
                        c.targetId !== null &&
                        // もう消えたものは、押しても開けないのでリンクにしない
                        currentName(c.targetId) !== null &&
                        featureId === null &&
                        pin === null;
                    return (
                        <li key={c.id} className="flex gap-2 text-sm">
                            {c.member ? (
                                <Avatar
                                    id={c.member.id}
                                    name={c.member.name}
                                    src={c.member.imageUrl}
                                    color={c.member.avatarColor}
                                    isAi={c.member.isAi}
                                    size="xs"
                                    decorative
                                />
                            ) : (
                                <span className="size-6 shrink-0 rounded-full bg-accent" />
                            )}
                            <div className="min-w-0 flex-1">
                                <p className="break-words">
                                    <span>
                                        {c.member?.name ?? "退会したメンバー"}
                                    </span>{" "}
                                    が {TARGET[c.targetType]}
                                    {clickable ? (
                                        <button
                                            type="button"
                                            className="text-link hover:underline"
                                            onClick={() =>
                                                c.targetId && onPick(c.targetId)
                                            }
                                        >
                                            「{name || "名前なし"}」
                                        </button>
                                    ) : (
                                        <span>「{name || "名前なし"}」</span>
                                    )}
                                    を{ACTION[c.action]}
                                </p>
                                {c.action === "update" && fields.length > 0 && (
                                    <p className="text-xs text-muted-foreground">
                                        {fields.join("・")}
                                    </p>
                                )}
                                {c.createdAt && (
                                    <Timestamp
                                        at={c.createdAt}
                                        preset="listStamp"
                                        className="text-xs text-muted-foreground"
                                    />
                                )}
                            </div>
                        </li>
                    );
                })}
            </ol>
        </div>
    );
}
