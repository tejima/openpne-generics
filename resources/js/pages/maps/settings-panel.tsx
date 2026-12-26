import { router } from "@inertiajs/react";
import { Crosshair, ImageUp, Trash2, X } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { useConfirm } from "@/components/confirm-dialog";
import { Button } from "@/components/ui/button";
import { Heading } from "@/components/ui/heading";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { saveSettings, uploadBackground, type MapSettings } from "./api";
import type {
    GroupRef,
    MapDefaults,
    MapInfo,
    PinSize,
    PinStyle,
} from "./types";
import { PIN_SIZE_LABEL } from "./types";

interface Props {
    map: MapInfo;
    groups: GroupRef[];
    defaults: MapDefaults;
    currentView: () => { lat: number; lng: number; zoom: number } | null;
    onSaved: (map: MapInfo) => void;
    /** 画像を置いたとき（パネルは閉じない） */
    onUpdated: (map: MapInfo) => void;
    /** 画像のマップとして作った直後（背景を「画像」にして開く） */
    preferImage: boolean;
    /** ピンの大きさを変えている途中の見え方（null で保存済みに戻す） */
    onPinPreview: (style: PinStyle | null) => void;
    onClose: () => void;
}

/** マップの設定（作った人とサイトの管理者）。名前・説明・閲覧と編集の範囲・初期の表示位置・背景の地図。 */
export function SettingsPanel({
    map,
    groups,
    defaults,
    currentView,
    onSaved,
    onUpdated,
    preferImage,
    onPinPreview,
    onClose,
}: Props) {
    const [s, setS] = useState<MapSettings>({
        title: map.title,
        background: preferImage ? "image" : map.background,
        description: map.description,
        scope: map.scope,
        groupId: map.group?.id ?? null,
        editScope: map.editScope,
        editGroupId: map.editGroup?.id ?? null,
        centerLat: map.centerLat,
        centerLng: map.centerLng,
        zoom: map.zoom,
        tileUrl: map.tileUrl,
        tileAttribution: map.tileAttribution,
        pinMode: preferImage ? "map" : map.pinMode,
        pinSize: map.pinSize,
        pinZoom: map.pinZoom,
    });
    // 変えたピンの大きさを、保存する前から地図に出す。パネルを閉じたら保存済みに戻す
    useEffect(() => {
        onPinPreview({ mode: s.pinMode, size: s.pinSize, zoom: s.pinZoom });
    }, [s.pinMode, s.pinSize, s.pinZoom, onPinPreview]);
    useEffect(() => () => onPinPreview(null), [onPinPreview]);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const confirm = useConfirm();
    const set = <K extends keyof MapSettings>(key: K, value: MapSettings[K]) =>
        setS((x) => ({ ...x, [key]: value }));

    const fileInput = useRef<HTMLInputElement>(null);
    const [uploading, setUploading] = useState(false);
    const switching = s.background !== map.background;

    const upload = async (file: File | undefined) => {
        if (!file) {
            return;
        }
        setUploading(true);
        setError(null);
        try {
            const res = await uploadBackground(map.id, file);
            onUpdated(res.map);
            set("background", "image");
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setUploading(false);
            if (fileInput.current) {
                fileInput.current.value = "";
            }
        }
    };

    const save = async () => {
        if (
            switching &&
            !(await confirm({
                title:
                    s.background === "image"
                        ? "背景を画像に切り替えますか"
                        : "背景を OpenStreetMap に切り替えますか",
                description:
                    "置いてあるピン・線・面・グループは同じ座標のまま残るので、切り替えたあとは位置を置き直してください。",
                confirmLabel: "切り替える",
            }))
        ) {
            return;
        }
        setSaving(true);
        setError(null);
        try {
            onSaved((await saveSettings(map.id, s)).map);
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setSaving(false);
        }
    };

    const destroy = async () => {
        if (
            !(await confirm({
                title: `マップ「${map.title}」を消しますか`,
                description:
                    "置いたオブジェクト・写真・履歴もすべて消えます。元に戻せません。",
                confirmLabel: "消す",
                danger: true,
            }))
        ) {
            return;
        }
        router.post(`/map/${map.id}/delete`);
    };

    const groupOptions = (
        <>
            <option value="">選んでください</option>
            {groups.map((g) => (
                <option key={g.id} value={g.id}>
                    {g.name}
                </option>
            ))}
        </>
    );

    return (
        <form
            className="space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                void save();
            }}
        >
            <div className="flex items-center justify-between">
                <Heading as="h2" variant="section">
                    マップの設定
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
            <Field label="マップの名前" required>
                <Input
                    value={s.title}
                    onChange={(e) => set("title", e.target.value)}
                    maxLength={200}
                    placeholder="夏まつりの会場全体"
                />
            </Field>
            <Field label="説明">
                <Textarea
                    value={s.description}
                    onChange={(e) => set("description", e.target.value)}
                    rows={3}
                    maxLength={5000}
                />
            </Field>
            <Field label="見られる人">
                <Select
                    value={s.scope}
                    onChange={(e) =>
                        set("scope", e.target.value as MapSettings["scope"])
                    }
                >
                    <option value="members">メンバー全員</option>
                    <option value="group">グループのメンバー</option>
                </Select>
            </Field>
            {s.scope === "group" && (
                <Field label="見られるグループ">
                    <Select
                        value={s.groupId ?? ""}
                        onChange={(e) =>
                            set(
                                "groupId",
                                e.target.value === ""
                                    ? null
                                    : Number(e.target.value),
                            )
                        }
                    >
                        {groupOptions}
                    </Select>
                </Field>
            )}
            <Field
                label="置く・直せる人"
                help="オブジェクトの管理担当グループのメンバーは、そのオブジェクトをいつでも直せます"
            >
                <Select
                    value={s.editScope}
                    onChange={(e) =>
                        set(
                            "editScope",
                            e.target.value as MapSettings["editScope"],
                        )
                    }
                >
                    <option value="viewers">見られる人全員</option>
                    <option value="group">グループのメンバー</option>
                    <option value="owner">作った人だけ</option>
                </Select>
            </Field>
            {s.editScope === "group" && (
                <Field label="編集のグループ">
                    <Select
                        value={s.editGroupId ?? ""}
                        onChange={(e) =>
                            set(
                                "editGroupId",
                                e.target.value === ""
                                    ? null
                                    : Number(e.target.value),
                            )
                        }
                    >
                        {groupOptions}
                    </Select>
                </Field>
            )}
            <fieldset className="space-y-2">
                <legend className="text-sm">背景</legend>
                <Select
                    value={s.background}
                    onChange={(e) => {
                        const background = e.target
                            .value as MapSettings["background"];
                        // 背景を変えたら、ピンの大きさの決め方もその背景の既定にする（画像は合わせる、地図は固定）
                        setS((x) => ({
                            ...x,
                            background,
                            pinMode: background === "image" ? "map" : "screen",
                            pinZoom: null,
                        }));
                    }}
                    aria-label="背景"
                >
                    <option value="osm">OpenStreetMap（地図）</option>
                    <option value="image">
                        一枚の画像（会場図・組織図など）
                    </option>
                </Select>
                {s.background === "image" && (
                    <div className="space-y-2">
                        {map.image ? (
                            <img
                                src={map.image.url}
                                alt="背景の画像"
                                className="max-h-40 w-full rounded-md border border-border object-contain"
                            />
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                まだ画像がありません。大きな画像を一枚選んでください
                            </p>
                        )}
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => fileInput.current?.click()}
                            loading={uploading}
                        >
                            <ImageUp className="size-4" aria-hidden />
                            {map.image ? "画像を置き換える" : "画像を選ぶ"}
                        </Button>
                        <input
                            ref={fileInput}
                            type="file"
                            accept="image/*"
                            hidden
                            onChange={(e) => void upload(e.target.files?.[0])}
                        />
                    </div>
                )}
                {switching && (
                    <p className="text-xs text-destructive">
                        切り替えても、置いてあるものは同じ座標のまま残ります。保存したあと位置を置き直してください
                    </p>
                )}
            </fieldset>
            <fieldset className="space-y-2">
                <legend className="text-sm">ピンの大きさ</legend>
                <Select
                    value={s.pinMode}
                    onChange={(e) =>
                        setS((x) => ({
                            ...x,
                            pinMode: e.target.value as PinStyle["mode"],
                            pinZoom: null,
                        }))
                    }
                    aria-label="ピンの大きさの決め方"
                >
                    <option value="map">地図・画像に合わせて拡大・縮小</option>
                    <option value="screen">画面で固定</option>
                </Select>
                <div
                    className="flex flex-wrap gap-1"
                    role="radiogroup"
                    aria-label="ピンの大きさ"
                >
                    {(Object.keys(PIN_SIZE_LABEL) as PinSize[]).map((k) => (
                        <Button
                            key={k}
                            size="sm"
                            variant={s.pinSize === k ? "default" : "outline"}
                            role="radio"
                            aria-checked={s.pinSize === k}
                            onClick={() => set("pinSize", k)}
                        >
                            {PIN_SIZE_LABEL[k]}
                        </Button>
                    ))}
                </div>
                {s.pinMode === "map" ? (
                    <>
                        <p className="text-xs text-muted-foreground">
                            {s.pinZoom === null
                                ? s.background === "image"
                                    ? "画像の全体が見える倍率で、この大きさになります。ズームすると画像と一緒に大きく・小さくなります"
                                    : "開いたときの倍率で、この大きさになります。ズームすると地図と一緒に大きく・小さくなります"
                                : "いま基準にした倍率で、この大きさになります。ズームすると地図・画像と一緒に大きく・小さくなります"}
                        </p>
                        <div className="flex flex-wrap gap-2">
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                    const v = currentView();
                                    if (v) {
                                        set("pinZoom", v.zoom);
                                    }
                                }}
                            >
                                <Crosshair className="size-4" aria-hidden />
                                いま見ている倍率を基準にする
                            </Button>
                            {s.pinZoom !== null && (
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    onClick={() => set("pinZoom", null)}
                                >
                                    既定の倍率に戻す
                                </Button>
                            )}
                        </div>
                    </>
                ) : (
                    <p className="text-xs text-muted-foreground">
                        ズームしても、画面の上ではいつも同じ大きさです
                    </p>
                )}
            </fieldset>
            {s.background === "osm" && (
                <>
                    <fieldset className="space-y-2">
                        <legend className="text-sm">開いたときの位置</legend>
                        <div className="grid grid-cols-3 gap-2">
                            <Input
                                type="number"
                                step="any"
                                value={s.centerLat}
                                onChange={(e) =>
                                    set("centerLat", Number(e.target.value))
                                }
                                aria-label="緯度"
                            />
                            <Input
                                type="number"
                                step="any"
                                value={s.centerLng}
                                onChange={(e) =>
                                    set("centerLng", Number(e.target.value))
                                }
                                aria-label="経度"
                            />
                            <Input
                                type="number"
                                min={1}
                                max={20}
                                value={s.zoom}
                                onChange={(e) =>
                                    set("zoom", Number(e.target.value))
                                }
                                aria-label="ズーム"
                            />
                        </div>
                        <p className="text-xs text-muted-foreground">
                            緯度・経度・ズーム
                        </p>
                        <div className="flex flex-wrap gap-2">
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                    const v = currentView();
                                    if (v) {
                                        setS((x) => ({
                                            ...x,
                                            centerLat: v.lat,
                                            centerLng: v.lng,
                                            zoom: v.zoom,
                                        }));
                                    }
                                }}
                            >
                                <Crosshair className="size-4" aria-hidden />
                                いま見ている位置にする
                            </Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() =>
                                    setS((x) => ({
                                        ...x,
                                        centerLat: defaults.centerLat,
                                        centerLng: defaults.centerLng,
                                        zoom: defaults.zoom,
                                    }))
                                }
                            >
                                既定の場所に戻す
                            </Button>
                        </div>
                    </fieldset>
                    <Field
                        label="背景の地図のタイル URL"
                        help={`空なら既定（${defaults.tileUrl}）。{z}・{x}・{y} を入れた https の URL`}
                    >
                        <Input
                            value={s.tileUrl}
                            onChange={(e) => set("tileUrl", e.target.value)}
                            maxLength={500}
                            placeholder={defaults.tileUrl}
                        />
                    </Field>
                    {s.tileUrl.trim() !== "" && (
                        <Field
                            label="背景の地図のクレジット"
                            help="タイルの提供元が求める表記（文字のまま出します）"
                        >
                            <Input
                                value={s.tileAttribution}
                                onChange={(e) =>
                                    set("tileAttribution", e.target.value)
                                }
                                maxLength={500}
                            />
                        </Field>
                    )}
                </>
            )}
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            <div className="flex flex-wrap items-center gap-2">
                <Button
                    type="submit"
                    loading={saving}
                    disabled={s.title.trim() === ""}
                >
                    保存
                </Button>
                <Button variant="ghost" onClick={onClose}>
                    やめる
                </Button>
                <Button
                    variant="destructive"
                    size="sm"
                    onClick={() => void destroy()}
                >
                    <Trash2 className="size-4" aria-hidden />
                    マップを消す
                </Button>
            </div>
        </form>
    );
}
