import {
    ArrowDown,
    ArrowUp,
    Eye,
    EyeOff,
    Pencil,
    Plus,
    Search,
    Trash2,
    X,
} from "lucide-react";
import { useState, type CSSProperties, type ReactNode } from "react";
import { useConfirm } from "@/components/confirm-dialog";
import { Button } from "@/components/ui/button";
import { Heading } from "@/components/ui/heading";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import {
    createLayer,
    deleteLayer,
    orderLayers,
    updateLayer,
    type LayerFields,
} from "./api";
import { featureColor, featureIcon } from "./geometry";
import type { MapFeature, MapLayer } from "./types";
import {
    GROUP_LAYER,
    KIND_LABEL,
    MEMBER_LAYER,
    NOTE_LAYER,
    PHOTO_LAYER,
} from "./types";

interface Props {
    mapId: number;
    layers: MapLayer[];
    features: MapFeature[];
    groupCount: number;
    memberCount: number;
    /** みんなの写真のある場所の数（0 なら行を出さない） */
    photoCount: number;
    /** 解決していない付箋の数・解決した付箋の数（どちらも 0 なら行を出さない） */
    noteCount: number;
    resolvedNoteCount: number;
    showResolvedNotes: boolean;
    onShowResolvedNotes: (show: boolean) => void;
    /** 付箋の一覧を開く。無ければ入口を出さない（設定がオフ） */
    onNoteList?: () => void;
    hidden: ReadonlySet<number>;
    canManage: boolean;
    onToggle: (layerId: number) => void;
    onShowAll: (show: boolean) => void;
    onLayers: (layers: MapLayer[]) => void;
    onLayerDeleted: (layerId: number) => void;
    onPick: (feature: MapFeature) => void;
    onClose: () => void;
    onError: (message: string) => void;
}

/** レイヤーの表示の切り替えと、管理する人にはレイヤーの追加・編集・並べ替え。下にオブジェクトの一覧（探す）。 */
export function LayersPanel(p: Props) {
    const [editing, setEditing] = useState<MapLayer | "new" | null>(null);
    const [q, setQ] = useState("");
    const confirm = useConfirm();
    const counts = new Map<number, number>();
    for (const f of p.features) {
        counts.set(f.layerId ?? 0, (counts.get(f.layerId ?? 0) ?? 0) + 1);
    }
    const layerMap = new Map(p.layers.map((l) => [l.id, l]));
    const rows: {
        id: number;
        name: string;
        color: string;
        icon: string;
        layer: MapLayer | null;
    }[] = [
        {
            id: GROUP_LAYER,
            name: "グループ",
            color: "#0f766e",
            icon: "👥",
            layer: null,
        },
        {
            id: MEMBER_LAYER,
            name: "メンバー",
            color: "#7c3aed",
            icon: "🙂",
            layer: null,
        },
        ...(p.noteCount + p.resolvedNoteCount > 0
            ? [
                  {
                      id: NOTE_LAYER,
                      name: "付箋",
                      color: "#ca8a04",
                      icon: "🗒",
                      layer: null,
                  },
              ]
            : []),
        ...(p.photoCount > 0
            ? [
                  {
                      id: PHOTO_LAYER,
                      name: "みんなの写真",
                      color: "#be185d",
                      icon: "📷",
                      layer: null,
                  },
              ]
            : []),
        ...p.layers.map((l) => ({
            id: l.id,
            name: l.name,
            color: l.color,
            icon: l.icon,
            layer: l,
        })),
        ...((counts.get(0) ?? 0) > 0
            ? [
                  {
                      id: 0,
                      name: "レイヤーなし",
                      color: "#475569",
                      icon: "",
                      layer: null,
                  },
              ]
            : []),
    ];
    counts.set(GROUP_LAYER, p.groupCount);
    counts.set(MEMBER_LAYER, p.memberCount);
    counts.set(PHOTO_LAYER, p.photoCount);
    counts.set(NOTE_LAYER, p.noteCount);

    const move = async (index: number, to: number) => {
        const ids = p.layers.map((l) => l.id);
        if (to < 0 || to >= ids.length) {
            return;
        }
        ids.splice(to, 0, ...ids.splice(index, 1));
        try {
            p.onLayers((await orderLayers(p.mapId, ids)).layers);
        } catch (e) {
            p.onError((e as Error).message);
        }
    };

    const remove = async (layer: MapLayer) => {
        if (
            !(await confirm({
                title: `レイヤー「${layer.name}」を消しますか`,
                description:
                    "中のオブジェクトは消えず「レイヤーなし」になります。",
                confirmLabel: "消す",
                danger: true,
            }))
        ) {
            return;
        }
        try {
            await deleteLayer(p.mapId, layer.id);
            p.onLayerDeleted(layer.id);
        } catch (e) {
            p.onError((e as Error).message);
        }
    };

    const needle = q.trim().toLowerCase();
    const found =
        needle === ""
            ? []
            : p.features
                  .filter((f) =>
                      `${f.name} ${f.category} ${f.description}`
                          .toLowerCase()
                          .includes(needle),
                  )
                  .slice(0, 50);

    return (
        <div className="space-y-4">
            <div className="flex items-center justify-between">
                <Heading as="h2" variant="section">
                    レイヤー
                </Heading>
                <button
                    type="button"
                    onClick={p.onClose}
                    aria-label="閉じる"
                    className="rounded-full p-1 text-muted-foreground hover:bg-accent"
                >
                    <X className="size-5" />
                </button>
            </div>

            <div className="flex gap-2 text-xs">
                <button
                    type="button"
                    className="text-link hover:underline"
                    onClick={() => p.onShowAll(true)}
                >
                    すべて出す
                </button>
                <button
                    type="button"
                    className="text-link hover:underline"
                    onClick={() => p.onShowAll(false)}
                >
                    すべて隠す
                </button>
            </div>

            <ul className="divide-y divide-border rounded-lg border border-border">
                {rows.map((row) => {
                    const i = p.layers.findIndex((l) => l.id === row.id);
                    const shown = !p.hidden.has(row.id);
                    return (
                        <li
                            key={row.id}
                            className="flex items-center gap-2 px-2 py-1.5"
                        >
                            <button
                                type="button"
                                onClick={() => p.onToggle(row.id)}
                                aria-pressed={shown}
                                className="flex min-h-10 min-w-0 flex-1 items-center gap-2 rounded-md px-1 text-left hover:bg-accent"
                            >
                                {shown ? (
                                    <Eye
                                        className="size-4 shrink-0"
                                        aria-label="表示中"
                                    />
                                ) : (
                                    <EyeOff
                                        className="size-4 shrink-0 text-muted-foreground"
                                        aria-label="非表示"
                                    />
                                )}
                                <span
                                    className="size-3 shrink-0 rounded-full bg-(--swatch)"
                                    style={
                                        {
                                            "--swatch": row.color,
                                        } as CSSProperties
                                    }
                                    aria-hidden
                                />
                                <span
                                    className={`min-w-0 flex-1 truncate text-sm ${shown ? "" : "text-muted-foreground"}`}
                                >
                                    {row.icon} {row.name}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {counts.get(row.id) ?? 0}
                                </span>
                            </button>
                            {p.canManage && row.layer && (
                                <span className="flex shrink-0">
                                    <IconButton
                                        label="上へ"
                                        onClick={() => void move(i, i - 1)}
                                        disabled={i === 0}
                                    >
                                        <ArrowUp className="size-3.5" />
                                    </IconButton>
                                    <IconButton
                                        label="下へ"
                                        onClick={() => void move(i, i + 1)}
                                        disabled={i === p.layers.length - 1}
                                    >
                                        <ArrowDown className="size-3.5" />
                                    </IconButton>
                                    <IconButton
                                        label="編集"
                                        onClick={() => setEditing(row.layer)}
                                    >
                                        <Pencil className="size-3.5" />
                                    </IconButton>
                                    <IconButton
                                        label="消す"
                                        onClick={() =>
                                            row.layer && void remove(row.layer)
                                        }
                                    >
                                        <Trash2 className="size-3.5" />
                                    </IconButton>
                                </span>
                            )}
                        </li>
                    );
                })}
            </ul>
            {p.onNoteList && p.noteCount + p.resolvedNoteCount > 0 && (
                <button
                    type="button"
                    className="text-xs text-link hover:underline"
                    onClick={p.onNoteList}
                >
                    付箋の一覧を開く
                </button>
            )}
            {p.resolvedNoteCount > 0 && (
                <label className="flex items-center gap-2 text-xs text-muted-foreground">
                    <input
                        type="checkbox"
                        checked={p.showResolvedNotes}
                        onChange={(e) =>
                            p.onShowResolvedNotes(e.target.checked)
                        }
                    />
                    解決した付箋も出す（{p.resolvedNoteCount}）
                </label>
            )}

            {p.canManage &&
                (editing ? (
                    <LayerForm
                        key={editing === "new" ? "new" : editing.id}
                        layer={editing === "new" ? null : editing}
                        onCancel={() => setEditing(null)}
                        onSave={async (fields) => {
                            try {
                                if (editing === "new") {
                                    const { layer } = await createLayer(
                                        p.mapId,
                                        fields,
                                    );
                                    p.onLayers([...p.layers, layer]);
                                } else {
                                    const { layer } = await updateLayer(
                                        p.mapId,
                                        editing.id,
                                        fields,
                                    );
                                    p.onLayers(
                                        p.layers.map((l) =>
                                            l.id === layer.id ? layer : l,
                                        ),
                                    );
                                }
                                setEditing(null);
                            } catch (e) {
                                p.onError((e as Error).message);
                            }
                        }}
                    />
                ) : (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setEditing("new")}
                    >
                        <Plus className="size-4" aria-hidden />
                        レイヤーを足す
                    </Button>
                ))}

            <div className="space-y-2 border-t border-border pt-4">
                <Heading as="h3" variant="minor">
                    オブジェクトを探す
                </Heading>
                <div className="flex items-center gap-2">
                    <Search
                        className="size-4 shrink-0 text-muted-foreground"
                        aria-hidden
                    />
                    <Input
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        placeholder="名前・種類・説明"
                        aria-label="オブジェクトを探す"
                    />
                </div>
                {needle !== "" && found.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        見つかりません
                    </p>
                )}
                <ul className="space-y-0.5">
                    {found.map((f) => (
                        <li key={f.id}>
                            <button
                                type="button"
                                onClick={() => p.onPick(f)}
                                className="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm hover:bg-accent"
                            >
                                <span
                                    className="flex size-6 shrink-0 items-center justify-center rounded-full bg-(--swatch) text-xs text-primary-foreground"
                                    style={
                                        {
                                            "--swatch": featureColor(
                                                f,
                                                layerMap,
                                            ),
                                        } as CSSProperties
                                    }
                                    aria-hidden
                                >
                                    {featureIcon(f, layerMap)}
                                </span>
                                <span className="min-w-0 flex-1 truncate">
                                    {f.name || "名前なし"}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {f.category || KIND_LABEL[f.kind]}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    );
}

function IconButton({
    label,
    onClick,
    disabled,
    children,
}: {
    label: string;
    onClick: () => void;
    disabled?: boolean;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            aria-label={label}
            title={label}
            onClick={onClick}
            disabled={disabled}
            className="rounded-md p-1.5 text-muted-foreground hover:bg-accent disabled:opacity-30"
        >
            {children}
        </button>
    );
}

function LayerForm({
    layer,
    onSave,
    onCancel,
}: {
    layer: MapLayer | null;
    onSave: (fields: LayerFields) => Promise<void>;
    onCancel: () => void;
}) {
    const [fields, setFields] = useState<LayerFields>({
        name: layer?.name ?? "",
        description: layer?.description ?? "",
        color: layer?.color ?? "#2563eb",
        icon: layer?.icon ?? "",
        visible: layer?.visible ?? true,
    });
    const [saving, setSaving] = useState(false);
    const set = <K extends keyof LayerFields>(key: K, value: LayerFields[K]) =>
        setFields((s) => ({ ...s, [key]: value }));

    return (
        <form
            className="space-y-3 rounded-lg border border-border p-3"
            onSubmit={(e) => {
                e.preventDefault();
                setSaving(true);
                void onSave(fields).finally(() => setSaving(false));
            }}
        >
            <Heading as="h3" variant="minor">
                {layer ? "レイヤーを編集" : "新しいレイヤー"}
            </Heading>
            <Field label="名前" required>
                <Input
                    value={fields.name}
                    onChange={(e) => set("name", e.target.value)}
                    maxLength={100}
                    autoFocus
                />
            </Field>
            <div className="grid grid-cols-[auto_1fr] gap-3">
                <Field label="色">
                    <input
                        type="color"
                        value={fields.color}
                        onChange={(e) => set("color", e.target.value)}
                        className="h-10 w-12 cursor-pointer rounded border border-input bg-background"
                        aria-label="色"
                    />
                </Field>
                <Field label="アイコン（絵文字）">
                    <Input
                        value={fields.icon}
                        onChange={(e) => set("icon", e.target.value)}
                        maxLength={16}
                    />
                </Field>
            </div>
            <Field label="説明">
                <Textarea
                    value={fields.description}
                    onChange={(e) => set("description", e.target.value)}
                    rows={2}
                    maxLength={2000}
                />
            </Field>
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={fields.visible}
                    onChange={(e) => set("visible", e.target.checked)}
                />
                マップを開いたときに出しておく
            </label>
            <div className="flex gap-2">
                <Button
                    type="submit"
                    size="sm"
                    loading={saving}
                    disabled={fields.name.trim() === ""}
                >
                    保存
                </Button>
                <Button size="sm" variant="ghost" onClick={onCancel}>
                    やめる
                </Button>
            </div>
        </form>
    );
}
