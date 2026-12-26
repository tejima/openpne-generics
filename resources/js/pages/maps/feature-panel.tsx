import { Link } from "@inertiajs/react";
import {
    History,
    ImagePlus,
    LocateFixed,
    Move,
    Pencil,
    Trash2,
    Users,
    X,
} from "lucide-react";
import { useEffect, useRef, useState, type CSSProperties } from "react";
import { Avatar } from "@/components/avatar";
import { useConfirm } from "@/components/confirm-dialog";
import { Timestamp } from "@/components/timestamp";
import { Button } from "@/components/ui/button";
import { Heading } from "@/components/ui/heading";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import {
    deleteFeature,
    deleteImage,
    updateFeature,
    uploadImage,
} from "./api";
import { featureColor, featureIcon, formatMeasure } from "./geometry";
import { MapTagCopy } from "./map-tag-copy";
import { useDirty } from "./use-dirty";
import { PlaceDiaries } from "./place-diaries";
import type {
    FeatureFields,
    GroupRef,
    MapFeature,
    MapLayer,
    MemberRef,
} from "./types";
import { KIND_LABEL } from "./types";

/** 絵文字のアイコンの候補（自由に打ってもよい） */
const ICONS = [
    "🚻",
    "🚿",
    "⚡",
    "🧯",
    "🛎️",
    "📦",
    "🎨",
    "🏕️",
    "🚗",
    "🚧",
    "⛑️",
    "💧",
    "🔥",
    "🍴",
    "🎵",
    "ℹ️",
];

interface Props {
    mapId: number;
    /** 背景が画像なら、長さ・広さは出さない（実際の距離ではない） */
    imageMode: boolean;
    feature: MapFeature;
    layers: MapLayer[];
    groups: GroupRef[];
    categories: string[];
    startEditing: boolean;
    shapeEditing: boolean;
    onChanged: (feature: MapFeature) => void;
    onDeleted: (id: number) => void;
    onClose: () => void;
    onFocus: () => void;
    onStartShape: () => void;
    onHistory: () => void;
    onError: (message: string) => void;
    /** 保存していない書きかけがあるか */
    onDirty: (dirty: boolean) => void;
}

export function FeaturePanel(p: Props) {
    const [editing, setEditing] = useState(p.startEditing);
    const f = p.feature;
    const layerMap = new Map(p.layers.map((l) => [l.id, l]));
    const layer = f.layerId !== null ? layerMap.get(f.layerId) : undefined;
    const color = featureColor(f, layerMap);
    const icon = featureIcon(f, layerMap);
    const measure = p.imageMode ? null : formatMeasure(f.geometry);
    const confirm = useConfirm();
    const fileInput = useRef<HTMLInputElement>(null);
    const [uploading, setUploading] = useState(false);

    useEffect(() => setEditing(p.startEditing), [f.id, p.startEditing]);

    const remove = async () => {
        if (
            !(await confirm({
                title: `「${f.name || KIND_LABEL[f.kind]}」を消しますか`,
                description: "写真も消えます。変更の履歴には残ります。",
                confirmLabel: "消す",
                danger: true,
            }))
        ) {
            return;
        }
        try {
            await deleteFeature(p.mapId, f.id);
            p.onDeleted(f.id);
        } catch (e) {
            p.onError((e as Error).message);
        }
    };

    const addImages = async (files: FileList | null) => {
        if (!files || files.length === 0) {
            return;
        }
        setUploading(true);
        try {
            // 途中の一枚が断られても、それまでに入った写真は出す
            for (const file of Array.from(files)) {
                p.onChanged((await uploadImage(p.mapId, f.id, file)).feature);
            }
        } catch (e) {
            p.onError((e as Error).message);
        } finally {
            setUploading(false);
            if (fileInput.current) {
                fileInput.current.value = "";
            }
        }
    };

    const removeImage = async (name: string) => {
        if (
            !(await confirm({
                title: "この写真を外しますか",
                confirmLabel: "外す",
                danger: true,
            }))
        ) {
            return;
        }
        try {
            p.onChanged((await deleteImage(p.mapId, f.id, name)).feature);
        } catch (e) {
            p.onError((e as Error).message);
        }
    };

    if (editing && f.canEdit) {
        return (
            <FeatureForm
                {...p}
                onDone={(saved) => {
                    if (saved) {
                        p.onChanged(saved);
                    }
                    setEditing(false);
                }}
            />
        );
    }

    return (
        <div className="space-y-4">
            <div className="flex items-start gap-3">
                <span
                    className="flex size-10 shrink-0 items-center justify-center rounded-full bg-(--swatch) text-lg text-primary-foreground"
                    style={{ "--swatch": color } as CSSProperties}
                    aria-hidden
                >
                    {icon || KIND_LABEL[f.kind].slice(0, 1)}
                </span>
                <div className="min-w-0 flex-1">
                    <Heading as="h2" variant="group" className="break-words">
                        {f.name || (
                            <span className="text-muted-foreground">
                                名前なし
                            </span>
                        )}
                    </Heading>
                    <p className="mt-0.5 flex flex-wrap gap-x-2 text-xs text-muted-foreground">
                        <span>{KIND_LABEL[f.kind]}</span>
                        {f.category && <span>・{f.category}</span>}
                        {layer && (
                            <span>
                                ・{layer.icon} {layer.name}
                            </span>
                        )}
                        {measure && <span>・{measure}</span>}
                    </p>
                </div>
                <button
                    type="button"
                    onClick={p.onClose}
                    aria-label="閉じる"
                    className="rounded-full p-1 text-muted-foreground hover:bg-accent"
                >
                    <X className="size-5" />
                </button>
            </div>
            <MapTagCopy name={f.name} query={`f=${f.id}`} />

            {f.photos.length > 0 && (
                <div className="grid grid-cols-3 gap-1.5">
                    {f.photos.map((img) => (
                        <div
                            key={img.name}
                            className="group relative aspect-square overflow-hidden rounded-md bg-accent"
                        >
                            <a href={img.url}>
                                <img
                                    src={img.url}
                                    alt=""
                                    loading="lazy"
                                    className="size-full object-cover"
                                />
                            </a>
                            {f.canEdit && (
                                <button
                                    type="button"
                                    onClick={() => void removeImage(img.name)}
                                    aria-label="写真を外す"
                                    className="absolute right-1 top-1 rounded-full bg-foreground/60 p-1 text-primary-foreground opacity-80 hover:opacity-100"
                                >
                                    <X className="size-3.5" />
                                </button>
                            )}
                        </div>
                    ))}
                </div>
            )}

            {f.description && (
                <p className="whitespace-pre-wrap break-words text-sm leading-relaxed">
                    {f.description}
                </p>
            )}

            <dl className="space-y-3 text-sm">
                <div>
                    <dt className="mb-1 text-xs text-muted-foreground">
                        管理担当
                    </dt>
                    <dd>
                        {f.group ? (
                            <Link
                                href={`/g${f.group.id}`}
                                className="inline-flex items-center gap-1.5 rounded-full bg-accent px-3 py-1 hover:underline"
                            >
                                <Users className="size-3.5" aria-hidden />
                                {f.group.name}
                            </Link>
                        ) : (
                            <span className="text-muted-foreground">なし</span>
                        )}
                    </dd>
                </div>
                <div className="grid grid-cols-2 gap-3 text-xs text-muted-foreground">
                    <Who label="作成" member={f.createdBy} at={f.createdAt} />
                    <Who label="更新" member={f.updatedBy} at={f.updatedAt} />
                </div>
            </dl>

            <div className="flex flex-wrap gap-2 border-t border-border pt-3">
                <Button size="sm" variant="outline" onClick={p.onFocus}>
                    <LocateFixed className="size-4" aria-hidden />
                    地図で見る
                </Button>
                {f.canEdit && (
                    <>
                        <Button size="sm" onClick={() => setEditing(true)}>
                            <Pencil className="size-4" aria-hidden />
                            情報を編集
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={p.onStartShape}
                            disabled={p.shapeEditing}
                        >
                            <Move className="size-4" aria-hidden />
                            {f.kind === "point" ? "位置を動かす" : "形を変える"}
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => fileInput.current?.click()}
                            loading={uploading}
                        >
                            <ImagePlus className="size-4" aria-hidden />
                            写真
                        </Button>
                        <input
                            ref={fileInput}
                            type="file"
                            accept="image/*"
                            multiple
                            hidden
                            onChange={(e) => void addImages(e.target.files)}
                        />
                    </>
                )}
                <Button size="sm" variant="ghost" onClick={p.onHistory}>
                    <History className="size-4" aria-hidden />
                    履歴
                </Button>
                {f.canEdit && (
                    <Button
                        size="sm"
                        variant="destructive"
                        onClick={() => void remove()}
                    >
                        <Trash2 className="size-4" aria-hidden />
                        消す
                    </Button>
                )}
            </div>

            <PlaceDiaries
                mapId={p.mapId}
                target={`feature:${f.id}`}
                query={`f=${f.id}`}
            />
        </div>
    );
}

function Who({
    label,
    member,
    at,
}: {
    label: string;
    member: MemberRef | null;
    at: string | null;
}) {
    return (
        <div className="min-w-0">
            <div>{label}</div>
            <div className="mt-1 flex items-center gap-1.5 text-foreground">
                {member && (
                    <Avatar
                        id={member.id}
                        name={member.name}
                        src={member.imageUrl}
                        color={member.avatarColor}
                        isAi={member.isAi}
                        size="xs"
                        decorative
                    />
                )}
                <span className="truncate">{member?.name ?? "—"}</span>
            </div>
            {at && (
                <Timestamp
                    at={at}
                    preset="listStamp"
                    className="mt-0.5 block"
                />
            )}
        </div>
    );
}

/** 情報の編集。保存すると詳細に戻る。 */
function FeatureForm(
    p: Props & { onDone: (saved: MapFeature | null) => void },
) {
    const f = p.feature;
    const [fields, setFields] = useState<FeatureFields>({
        name: f.name,
        category: f.category,
        description: f.description,
        color: f.color,
        icon: f.icon,
        layerId: f.layerId,
        groupId: f.group?.id ?? null,
    });
    const written = JSON.stringify(fields);
    const [opened] = useState(written);
    useDirty(written !== opened, p.onDirty);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const set = <K extends keyof FeatureFields>(
        key: K,
        value: FeatureFields[K],
    ) => setFields((s) => ({ ...s, [key]: value }));
    const layerColor =
        p.layers.find((l) => l.id === fields.layerId)?.color ?? "#475569";

    const save = async () => {
        setSaving(true);
        setError(null);
        try {
            const { feature } = await updateFeature(p.mapId, f.id, fields);
            p.onDone(feature);
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setSaving(false);
        }
    };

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
                    {KIND_LABEL[f.kind]}の情報
                </Heading>
                <button
                    type="button"
                    onClick={() => p.onDone(null)}
                    aria-label="編集をやめる"
                    className="rounded-full p-1 text-muted-foreground hover:bg-accent"
                >
                    <X className="size-5" />
                </button>
            </div>
            <Field label="名前">
                <Input
                    value={fields.name}
                    onChange={(e) => set("name", e.target.value)}
                    maxLength={200}
                    placeholder="発電機A"
                    autoFocus
                />
            </Field>
            <div className="grid grid-cols-2 gap-3">
                <Field label="種類">
                    <Input
                        value={fields.category}
                        onChange={(e) => set("category", e.target.value)}
                        maxLength={100}
                        placeholder="設備"
                        list="priv8-map-categories"
                    />
                </Field>
                <Field label="レイヤー">
                    <Select
                        value={fields.layerId ?? ""}
                        onChange={(e) =>
                            set(
                                "layerId",
                                e.target.value === ""
                                    ? null
                                    : Number(e.target.value),
                            )
                        }
                    >
                        <option value="">なし</option>
                        {p.layers.map((l) => (
                            <option key={l.id} value={l.id}>
                                {l.icon} {l.name}
                            </option>
                        ))}
                    </Select>
                </Field>
            </div>
            <datalist id="priv8-map-categories">
                {p.categories.map((c) => (
                    <option key={c} value={c} />
                ))}
            </datalist>
            <div className="grid grid-cols-[auto_1fr] items-end gap-3">
                <Field label="色">
                    <div className="flex items-center gap-2">
                        <input
                            type="color"
                            value={fields.color || layerColor}
                            onChange={(e) => set("color", e.target.value)}
                            className="h-10 w-12 cursor-pointer rounded border border-input bg-background"
                            aria-label="色"
                        />
                        {fields.color && (
                            <button
                                type="button"
                                className="text-xs text-link hover:underline"
                                onClick={() => set("color", "")}
                            >
                                レイヤーの色
                            </button>
                        )}
                    </div>
                </Field>
                <Field label="アイコン（絵文字）">
                    <Input
                        value={fields.icon}
                        onChange={(e) => set("icon", e.target.value)}
                        maxLength={16}
                        placeholder="空ならレイヤーのアイコン"
                    />
                </Field>
            </div>
            <div className="flex flex-wrap gap-1">
                {ICONS.map((i) => (
                    <button
                        key={i}
                        type="button"
                        onClick={() => set("icon", fields.icon === i ? "" : i)}
                        className={`rounded-md px-1.5 py-1 text-lg hover:bg-accent ${fields.icon === i ? "bg-accent ring-1 ring-ring" : ""}`}
                        aria-label={`アイコン ${i}`}
                    >
                        {i}
                    </button>
                ))}
            </div>
            <Field label="説明">
                <Textarea
                    value={fields.description}
                    onChange={(e) => set("description", e.target.value)}
                    rows={4}
                    maxLength={10000}
                />
            </Field>
            <Field
                label="管理担当のグループ"
                help="そのグループのメンバーも、このオブジェクトを編集できます"
            >
                <Select
                    value={fields.groupId ?? ""}
                    onChange={(e) =>
                        set(
                            "groupId",
                            e.target.value === ""
                                ? null
                                : Number(e.target.value),
                        )
                    }
                >
                    <option value="">なし</option>
                    {p.groups.map((g) => (
                        <option key={g.id} value={g.id}>
                            {g.name}
                        </option>
                    ))}
                </Select>
            </Field>
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            <div className="flex gap-2">
                <Button type="submit" loading={saving}>
                    保存
                </Button>
                <Button variant="ghost" onClick={() => p.onDone(null)}>
                    やめる
                </Button>
            </div>
        </form>
    );
}
