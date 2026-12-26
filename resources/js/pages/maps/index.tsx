import { Head, Link, router, usePage } from "@inertiajs/react";
import { MapPinned, Network, Plus, Users, X } from "lucide-react";
import { useState } from "react";
import { Avatar } from "@/components/avatar";
import { MapsShell } from "@/components/priv8-maps-shell";
import { Timestamp } from "@/components/timestamp";
import { Button } from "@/components/ui/button";
import { Heading } from "@/components/ui/heading";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import type { MapsIndexProps } from "./types";

/** priv8: マップの一覧（/map）。見られるマップと、新しく作る口。 */
export default function MapsIndex() {
    const { maps, filter, notFound } = usePage<MapsIndexProps>().props;
    const [title, setTitle] = useState("");
    const [creating, setCreating] = useState(false);
    const [background, setBackground] = useState<"osm" | "image">("osm");

    const [sampling, setSampling] = useState(false);
    const createSample = () => {
        setSampling(true);
        router.post(
            "/map/samples/org-chart",
            {},
            { onFinish: () => setSampling(false) },
        );
    };

    const create = () => {
        setCreating(true);
        router.post(
            "/map/create",
            { title, groupId: filter?.id ?? null, background },
            { onFinish: () => setCreating(false) },
        );
    };

    return (
        <>
            <Head title="Map" />
            <div className="mb-6">
                <Heading variant="display">Map</Heading>
                <p className="text-sm text-muted-foreground">
                    会場の施設・設備・区画を地図に置いて、担当のグループや Stock
                    のページと結んで残す
                </p>
            </div>

            <form
                className="mb-6 flex flex-wrap gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    create();
                }}
            >
                <Input
                    value={title}
                    onChange={(e) => setTitle(e.target.value)}
                    maxLength={200}
                    placeholder="新しいマップの名前（例: 夏まつりの会場全体）"
                    className="min-w-0 basis-full sm:basis-0 sm:flex-1"
                    aria-label="新しいマップの名前"
                />
                <Select
                    value={background}
                    onChange={(e) =>
                        setBackground(e.target.value as "osm" | "image")
                    }
                    aria-label="背景"
                    className="w-auto"
                >
                    <option value="osm">地図（OpenStreetMap）</option>
                    <option value="image">
                        一枚の画像（会場図・組織図など）
                    </option>
                </Select>
                <Button type="submit" loading={creating} shape="pill">
                    <Plus className="size-4" aria-hidden />
                    マップを作る
                </Button>
            </form>

            <div className="mb-6 flex flex-wrap items-center gap-3 rounded-xl border border-dashed border-border px-4 py-3">
                <Network className="size-5 shrink-0 text-primary" aria-hidden />
                <p className="min-w-0 basis-[calc(100%-2rem)] text-sm text-muted-foreground sm:flex-1 sm:basis-0">
                    サンプル: この SNS
                    のグループから組織図の下書きを描き、グループとメンバーを置いたマップを作ります
                </p>
                <Button
                    size="sm"
                    variant="outline"
                    onClick={createSample}
                    loading={sampling}
                >
                    組織図のサンプルを作る
                </Button>
            </div>

            {notFound && (
                <p
                    role="status"
                    className="mb-4 rounded-lg bg-accent px-4 py-3 text-sm"
                >
                    「#map:{notFound}
                    」の場所は、見られるマップに見つかりませんでした。マップの上の名前を確かめてください
                </p>
            )}

            {filter && (
                <p className="mb-4 flex items-center gap-2 text-sm">
                    <span className="inline-flex items-center gap-1 rounded-full bg-accent px-3 py-1">
                        <Users className="size-3.5" aria-hidden />
                        {filter.name} のマップ
                        <Link
                            href="/map"
                            aria-label="絞り込みを外す"
                            className="ml-1 rounded-full hover:bg-background"
                        >
                            <X className="size-3.5" aria-hidden />
                        </Link>
                    </span>
                </p>
            )}

            {maps.length === 0 ? (
                <p className="rounded-xl border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                    まだマップはありません。名前を入れて「マップを作る」から始められます
                </p>
            ) : (
                <ul className="divide-y divide-border overflow-hidden rounded-xl border border-border bg-card">
                    {maps.map((m) => (
                        <li key={m.id}>
                            <Link
                                href={`/map/${m.id}`}
                                className="flex min-h-14 items-center gap-3 px-4 py-3 hover:bg-accent/60"
                            >
                                <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-accent text-primary">
                                    <MapPinned className="size-5" aria-hidden />
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate">
                                        {m.title}
                                    </span>
                                    {m.description && (
                                        <span className="block truncate text-xs text-muted-foreground">
                                            {m.description}
                                        </span>
                                    )}
                                    <span className="flex flex-wrap items-center gap-x-1.5 text-xs text-muted-foreground">
                                        <span>
                                            {m.scope === "group"
                                                ? (m.group?.name ?? "グループ")
                                                : "メンバー全員"}
                                        </span>
                                        <span>・ {m.featureCount} 件</span>
                                        {m.updatedAt && (
                                            <span>
                                                ・{" "}
                                                <Timestamp
                                                    at={m.updatedAt}
                                                    preset="relative"
                                                />
                                            </span>
                                        )}
                                    </span>
                                </span>
                                {m.owner && (
                                    <Avatar
                                        id={m.owner.id}
                                        name={m.owner.name}
                                        src={m.owner.imageUrl}
                                        color={m.owner.avatarColor}
                                        isAi={m.owner.isAi}
                                        size="sm"
                                        decorative
                                    />
                                )}
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}

// アプリの枠（MemberLayout）の代わりに、マップの専用の枠を使う（app.tsx）
MapsIndex.layout = () => MapsShell;
